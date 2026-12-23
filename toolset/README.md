# code-surface toolset

How the tool gets from this repository into `/opt/toolsets/code-surface/<sha12>/`. Steps 2–4 run
on the host. `/opt/toolsets` is an example path.

## 1. Release source

```sh
bin/dev/release-source            # HEAD; refuses a dirty tree. Or: bin/dev/release-source <commit>
# -> $TMPDIR/code-surface-release-<sha12>.<random>/ (printed), and the sha256 of src.tar.gz, with src.tar.gz, src.sha256, SOURCE, build.sh
```

`SOURCE` names the commit. The same commit always gives the same `src.tar.gz` (sha256).

## 2. Copy and verify (host)

Copy the folder to the host, then compare `sha256sum src.tar.gz` with the value step 1 printed.

## 3. Build (host, container)

Use a PHP 8.4 CLI image with composer, git and unzip (PHP ≥ 8.4.1).
Unpack `src.tar.gz` into `/w/src`, run `build.sh` (`SRC=/w/src OUT=/w/out` by default). It runs the unit suite,
installs production dependencies only and checks the built tree starts.

## 4. Install (host)

```text
/opt/toolsets/code-surface/<sha12>/   <- /w/out, plus SOURCE, src.sha256, build.sh beside it; root-owned, 0755, read-only
/opt/toolsets/code-surface/current -> <sha12>
```

Toolsets are copied into instances, not mounted.

## 5. First run in an instance

```sh
php /opt/toolsets/code-surface/current/bin/code-surface doctor       # paths, clones, notes; exit 1 on a failed check
php /opt/toolsets/code-surface/current/bin/code-surface notes sync   # optional: upgrade notes into var/code-surface/hyva-docs (needs notes_url and the instance's own git access)
```

- Data folder: `<app-root>/var/code-surface/` (`store/`, `checks/`, `hyva-docs/`), created with the application root's group (`www-data`), setgid and group-writable, so `magento` and `ai` can both build. `doctor` checks both can write (`writers`, `group` settings).
- Application root: the one the tool lies in, else found from the current folder upwards, else set `CODE_SURFACE_APP_ROOT` (or pass `--app-root`). An application with a `config.php` must be named that way: one found through the current folder is not used.
- `config.php` (read as data: plain values, and variables that hold them) names the rule packs, which are PHP that the tool runs. Both must belong to you, root, or the owner of the application or the tool, and nobody else may write them (`chmod go-w`): the web server often shares the group of the data folder.
- Clones: `<app-root>/local-packages/` by default; other folders with `CODE_SURFACE_CLONES=/a:/b`, one package with `clone_paths` in `<app-root>/var/code-surface/config.php`:
  ```php
  <?php return ['clone_paths' => ['hyva-themes/magento2-theme-module' => '/path/to/clone']];
  ```
  Other keys: `packs` (folders of separate rule packs, see `docs/rule-packs.md`; as an env var separated by colons), `data_dir`, `store`, `checks`, `docs`, `clones`, `notes_url`, `temp`, `group`, `writers`, `core_repo`, `core_mirror_fallback`, `core_mirror`, `chain_rounds` (3), `chain_packages` (10), `core_store` (default `/opt/toolsets/code-surface-core/current` when it exists: a shared read-only core store of the same generation, read after the instance store for Magento core packages, never written), `core_store_jobs` (8: parallel builds of `core-store build`), `build_jobs` (4: child processes that build missing Magento core diffs at once in `check`/`warm`; 1 = in-process), `store_lock_timeout` (120 s: how long a build waits for another process building the same snapshot or diff; past it the check skips that package as busy and says so). Each has an env var `CODE_SURFACE_<KEY>` (precedence: option, env, config file, default; `doctor` shows where each value came from).
- Stale clones limit ranges: range starts and ends are the newest tags of major.minor lines (e.g. the newest 1.4.x). `doctor` and `clones list` compare a clone's stable release tags with its origin's (`git ls-remote --tags`, nothing fetched; pre-releases ignored). They report the tags it lacks and the lines whose newest tag is behind, so a clone with 1.5.7 but without 1.4.12 is flagged. The remote answer is cached in `<data>/remote-tags.json`, and check reports use it to put each range line's newest local tag next to the remote's (`source.lines`). `--offline` skips the remotes. `clones fetch-tags [--package=…]` is opt-in. It fetches tags only, with the instance's own git access: no checkout, no branch or remote-tracking ref, no FETCH_HEAD, existing tags kept. Every check report names the newest tag its source had (`source.newest_tag`).
- Magento core (checked by default; `check --no-core`, MCP `core: false` to skip; the CLI prints and the MCP answer's `core.ran`/`core.reason` say whether it ran) comes from the magento-sources repo: `/opt/toolsets/magento-sources/magento-sources.git` (bare, read-only, one orphan branch per release with composer.lock and vendor/; `CODE_SURFACE_CORE_REPO`). It is read offline with git. Releases the repo lacks are downloaded from the Mage-OS mirror only when `CODE_SURFACE_CORE_MIRROR_FALLBACK=1` (off by default). `doctor` shows the repo's releases and whether the installed release is in it. The default core range runs forward (installed → newest of its line) when the line has newer releases, else backward (newest release of the previous line → installed; 2.4.8-p5 → 2.4.9); `core.direction` says which. MCP calls never build core: a check whose core packages are not in the store answers the Hyvä part with `core.ran: false` and the command to run, `bin/code-surface warm <extension> [--core-from/--core-to]` (CLI only; run it after each rollout, as magento, for every extension that is checked). The CLI `check` builds on demand. A core check also adds the core packages a call chain or an inherited member needs (e.g. the framework's `Model` part for `Quote::getId()`), at most `chain_rounds` rounds and `chain_packages` packages; reports list them as `added_for_chains`.
- Old store generations: a new release with a new builder version writes a new `store/b<N>` and nothing reads older ones. `store prune` lists every generation with its size (dry run, nothing deleted). Deleting needs `--apply --confirm=<instance>`, where the instance is the hostname (e.g. `shop-paypal`; override with `CODE_SURFACE_INSTANCE`), so a command copied from another instance deletes nothing. `--generation=N` (repeatable) picks generations; only generations older than the current one can go, never the current one or a newer one. Each deletion is logged in `<data>/prune.log`. Before deleting, it checks that the current user can delete every folder of the chosen generations; if not, it deletes nothing and lists the paths with owner, mode and who can write them. `doctor` (`writers data tree`) flags folders and files below the data folder that a writer cannot write, so such leftovers show up before a prune.
- Without notes: diffs have no doc links and coverage says `unknown` (`coverage.docs-missing`) instead of `covered`.
- Claude's MCP entry: `/usr/local/bin/php /opt/toolsets/code-surface/current/bin/code-surface mcp` (with `CODE_SURFACE_APP_ROOT` in `env`: needed when the application has a `config.php`, or the client starts outside it).

A dev clone (a git checkout in any folder) keeps its own `var/store` and `.knowledge/hyva-docs`,
so unreleased extractor changes never write into the toolset's store.

## Shared repos

`build-shared-repos.sh` (in the release folder) builds or updates `magento-surfaces.git` and
`hyva-surfaces-private.git`, and, given a folder of Hyvä clones, adds the Hyvä and Magewire branches to the sources
repos. See its header for arguments; packages of a separate rule pack are named in `PACK_PACKAGES`. `attach-steps.md` (also in the release folder) is what the attach step does per
instance: full copies of the sources repos, the `repos wanted` branches of the surfaces repos, mode, cache cleanup.

