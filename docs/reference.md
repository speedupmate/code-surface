# Reference

Installation and first steps are in the [README](../README.md). Paths in braces, such as `{code-surface-path}`, are placeholders for your own folders. The [README](../README.md#paths-used-in-this-document)
explains them.

## Commands

```sh
bin/code-surface doctor                                                # resolved paths, clones, notes; checks
bin/code-surface notes sync                                            # upgrade notes into the notes path
bin/code-surface clones list                                           # newest tag per clone, newer tags on the remote (ls-remote)
bin/code-surface warm {extension-path}                      # build what a default check needs, Magento core included (MCP never builds core)
bin/code-surface clones fetch-tags --package=hyva-themes/magento2-theme-module   # opt-in: tags only, nothing else moves
bin/code-surface versions hyva-themes/magento2-theme-module           # tags of the local clone
bin/code-surface build hyva-themes/magento2-theme-module 1.5.7        # one snapshot (surface.json + surface.md)
bin/code-surface diff hyva-themes/magento2-theme-module 1.4.12 1.5.7  # diff, builds missing endpoints; docs links
bin/code-surface diff-chain magewirephp/magewire 3.8                   # one release line (or a pre-release series, or `pairs`)
bin/code-surface diff-chain hyva-themes/magento2-default-theme pairs  # Hyvä Theme (themes are read per Vendor_Module folder)
bin/code-surface diff hyva-themes/magento2-theme-module 1.5.5 1.5.7 --shared-notes   # Markdown incl. notes shared with the other Theme package
bin/code-surface check {extension-path}                     # extension check report
bin/code-surface check {theme-path}            # the same for a theme, with the templates it overrides
bin/code-surface audit var/store/b14/*/*/*/surface.json                 # licence boundary check
bin/code-surface codebase index {codebase-repository}                  # index of a whole codebase, on the branch surface/<codebase>
bin/code-surface codebase find <words>                                 # codebases that use or declare something
bin/code-surface codebase list                                         # indexed codebases with commit and packages
bin/code-surface mcp                                                   # MCP server over stdio
```

A theme needs no `composer.json`; its name is read from `registration.php`. Its parent is read from `theme.xml`; for a child of `Hyva/default` the check compares the
installed version of the default theme with the newest (on the newest: the line before with the installed one). It reports each
overridden template (`template-override`) whose original changed or was removed; the original is the parent theme's template, else
the module's. A copy that already equals the new original is left out. `--package`, `--from` and `--to` choose other versions.

Old versions are read with `git archive` from the local clones into temp folders outside the codebase (removed afterwards); Magewire comes from its public GitHub repository.

## MCP server

Tools: `list_versions`, `get_surface` (one version of a package; without `package` all packages of a Magento or Mage-OS release; several versions with commas, or `all` with a package, give each item once with the versions that have it), `search_codebases` (see [Indexes of codebases](#indexes-of-codebases)), `diff`, `check_extension`, `list_checks` (this instance's check reports, for the Compatibility panel), `search_changes` (filtered and paged), `compare_releases` (two Magento or Mage-OS releases: which core packages differ, the changes that fit `query`, `kind` or `change` in one or all packages, or which of an extension's core touchpoints differ; CLI: `compare <from> <to> [--package=…] [--extension=…] [--map] [--json]`; a Mage-OS release names the Magento release it is based on, from `extra.magento_version` of `mage-os/product-community-edition`). `check_extension` checks the Hyvä and Magewire packages the extension requires; by default it also checks the Magento core modules and framework parts it uses (`core: false` / `--no-core` to skip; the answer's `core.ran` and `core.reason` say whether it did) (core range from the installed release, `core_from`/`core_to` to choose), including those a call chain or an inherited member needs.
Packages the extension uses without requiring them are checked too, when a checked package or the installation tells their versions; else the answer names them under `skipped`, and `ranges` (`--range=<package>:<from>..<to>`) gives the versions. A range never starts at the oldest release because a constraint is `*`. To use it from Claude Code, run the command in the README, or add to `mcpServers` in `~/.claude.json` of the user that runs the sessions:

```json
"code-surface": {
  "type": "stdio",
  "command": "php",
  "args": ["{code-surface-path}/bin/code-surface", "mcp"]
}
```

## Package sources

The data covers the releases that `doctor` lists; Magento core is checked for those only. Packages with a proprietary
licence (Page Builder, AWS S3) are not in it and are skipped. A package you have as a Git clone with its
tags needs no data repo. Clones are searched in `{codebase-path}/local-packages/`; name other folders with the setting `clones`
or `CODE_SURFACE_CLONES` (separated by colons).

With `magento-sources` (and `magento-sources-private`), bare repos of package code per release in
`{code-surface-path}/var/shared/magento-sources/<repo>.git`, the tool also builds what the data lacks: other releases
and the proprietary packages. These repos are not published. They are also needed to add releases to the data repos
(`sources add`, `surfaces build`).

## Indexes of codebases

`codebase index {codebase-repository}` reads one commit of a Git repository (`--ref`, default `HEAD`; committed files only) and writes the branch `surface/<codebase>` of the repository with the indexes (`--repo`, default: setting `surfaces_repo_private`). The name is the folder name unless `--name` gives another. `codebase find`, `codebase list` and the MCP tool read that repository and every other one in its folder whose name ends in `private.git`, so indexes with different readers can be kept apart; if two have a codebase of the same name, `surfaces_repo_private` comes first, then the order of their names. The codebase itself is not changed. The same commit and the same data give the same branch, so the command can run after every push.

Each branch has four files. The `.tsv` files have one fact per line with four columns: what it is, name, details, `file:line`.

| File | Contents |
| --- | --- |
| `uses.tsv` | What the code uses, with classes resolved: calls (also later calls of a chain), extended and implemented classes, plugins, preferences, observers, layout, templates, settings, tables, browser events, required packages |
| `offers.tsv` | What it declares: packages, modules, classes with their parents, method signatures, events, `di.xml`, layout, templates, database schema, settings, routes, REST endpoints, GraphQL, cron jobs, permissions, message queues |
| `check.tsv` | Breaking and possibly breaking findings of `check`, with the version range |
| `manifest.json` | Commit, date, packages, checked ranges, files that could not be parsed |

`check.tsv` uses the ranges of a normal `check`; `--range`, `--core-from` and `--core-to` choose others, `--no-check` leaves it out. A codebase without a `composer.json` in its root is not checked.

`codebase find <words>` prints every codebase with a line that contains all words, in any case. `--in=uses,offers,check` chooses the files, `--codebase` limits the codebases by name, `--limit` the lines shown per codebase. Words that say what a line is (`plugin`, `preference`, `observer`, `extends`, `implements`, `requires`, `cron`, `webapi`, `graphql`, `acl`, `queue`) count only at its start, unless nothing is found that way: `find cron` lists all cron jobs. The MCP tool `search_codebases` gives the same answer.

Not in an index: what a method does inside, CSS, tests, committed `vendor/` and `generated/` folders, and names that are built at run time. A call on an object whose class is unknown is listed as `untyped-call` with the method name.

To share the indexes, push the branches to a private repository and fetch them as described in the README under *Install a pack created by others*, step 2.

## Paths

Paths are resolved per instance (`bin/code-surface doctor` shows them and where each came from):

- From a Git clone, as in the README: snapshots and diffs in the git-ignored `var/store/b<N>/`, check reports in `var/checks/`, upgrade notes in `.knowledge/hyva-docs`.
- From an installed toolset (e.g. `/opt/toolsets/code-surface/current`, read-only): everything in `{codebase-path}/var/code-surface/` (`store/`, `checks/`, `hyva-docs/`). Packaging and install: [toolset/README.md](../toolset/README.md).
- `bin/code-surface notes sync` clones or pulls Hyvä's upgrade notes, if you have access to their Git repo. Set its address first: `notes_url` in `{codebase-path}/var/code-surface/config.php` or `CODE_SURFACE_NOTES_URL` (an existing clone is updated from its own address). Without them, coverage says `unknown` instead of `covered`.
- Shared repos with ready-made data (`magento-surfaces`) and package sources (`magento-sources`): looked up next to an installed toolset, else in `<data folder>/shared/<name>/<name>.git`; `CODE_SURFACE_SURFACES_REPO`, `CODE_SURFACE_CORE_REPO` (and `…_PRIVATE`) or `config.php` name another place. See [toolset/attach-steps.md](../toolset/attach-steps.md).

Formats: [check-report-format.md](check-report-format.md) (check.json) and [diff-rules.md](diff-rules.md) (severity rules).

## Static analysis

Keep phpstan at exit 0; regenerate the baseline (`--generate-baseline`) only to accept findings, never to hide new
ones. It checks `src/` at level 5. The PHPUnit suites leave out separate rule packs, which have their own tests. The toolset
build (`toolset/build.sh`) installs production dependencies only.
