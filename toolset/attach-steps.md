# Attach steps: shared repos into an instance

The host step (`build-shared-repos.sh`) keeps four bare repos on the host, root-owned and read-only to instances:

| Repo | On the host | Copy in the instance (tool setting, default) |
|---|---|---|
| `magento-sources` | `/srv/toolsets/magento-sources/magento-sources.git` | `/opt/toolsets/magento-sources/magento-sources.git` (`core_repo`) |
| `magento-sources-private` | `/srv/toolsets/magento-sources/magento-sources-private.git` | `/opt/toolsets/magento-sources/magento-sources-private.git` (`core_repo_private`) |
| `magento-surfaces` | `/srv/toolsets/magento-surfaces/magento-surfaces.git` | `/opt/toolsets/magento-surfaces/magento-surfaces.git` (`surfaces_repo`) |
| `hyva-surfaces-private` | `/srv/toolsets/magento-surfaces/hyva-surfaces-private.git` | `/opt/toolsets/magento-surfaces/hyva-surfaces-private.git` (`surfaces_repo_private`) |

`/srv/toolsets` and `/opt/toolsets` are examples. The tool finds copies that lie next to its own toolset folder; there is nothing to configure then. Settings
(`config.php` or `CODE_SURFACE_*` env) only for other paths. `shared_repos` is
only used to print fetch commands in `doctor`. The private repos hold commercial packages: give them only to instances licensed for those.

Below, `$COPY_ROOT` is the instance's `/opt/toolsets` as seen from the host (where the attach step copies
toolsets), `$HOST=/srv/toolsets`, `$MS` the tool in the instance
(`php /opt/toolsets/code-surface/current/bin/code-surface`), run as the application user (magento).

## 1. Sources repos: full copies (as today)

The tool reads the branch list of the sources repos to resolve ranges (newest release of a line, tags of a package
without a clone), so they stay complete copies. Fetch every branch; `--prune` drops branches gone on the host.

```sh
for r in magento-sources magento-sources-private; do
  c=$COPY_ROOT/magento-sources/$r.git
  [ -d "$c" ] || git init --quiet --bare "$c"
  git --git-dir="$c" fetch --quiet --no-tags --prune "$HOST/magento-sources/$r.git" '+refs/heads/*:refs/heads/*'
done
```

The `magento-sources` lines of `repos wanted` are then already present (they are the minimum the instance needs;
`doctor` warns if one is missing).

## 2. `repos wanted` (in the instance, after step 1)

```sh
W=$(mktemp -d)                    # private folder for the lists of steps 2 and 3
$MS repos wanted > "$W/wanted"      # "<repo> <branch>" per line, nothing else; exit 0, also when empty
```

It needs the installed release (`vendor/composer/installed.json`) and step 1's copies (tags of packages without a
clone come from the sources branches). It never uses the network.

## 3. Surfaces repos: the wanted branches only

Per surfaces repo: fetch the wanted branches that the host has (a missing one is fine: the instance builds it), remove
branches no longer wanted, pack.

```sh
for r in magento-surfaces hyva-surfaces-private; do
  c=$COPY_ROOT/magento-surfaces/$r.git; h=$HOST/magento-surfaces/$r.git
  [ -d "$c" ] || git init --quiet --bare "$c"
  grep "^$r " "$W/wanted" | cut -d' ' -f2 | sort > "$W/want.$r"
  git --git-dir="$h" for-each-ref --format='%(refname:short)' refs/heads | sort > "$W/have.$r"
  comm -12 "$W/want.$r" "$W/have.$r" | sed 's|.*|+refs/heads/&:refs/heads/&|' \
    | git --git-dir="$c" fetch --quiet --no-tags --stdin "$h"            # one fetch for all lines (git >= 2.29)
  git --git-dir="$c" for-each-ref --format='%(refname:short)' refs/heads | sort \
    | comm -23 - "$W/want.$r" | sed 's|^|delete refs/heads/|' | git --git-dir="$c" update-ref --stdin
  git --git-dir="$c" gc --quiet --prune=now
done
```

Without `--stdin` (older git): one `git fetch "$h" "+refs/heads/$b:refs/heads/$b"` per line, as `doctor -v` prints.

## 4. Ownership and mode (all four copies)

```sh
for c in $COPY_ROOT/magento-sources/*.git $COPY_ROOT/magento-surfaces/*.git; do
  rm -rf "$c/hooks" && mkdir "$c/hooks"      # no hooks
  chown -R "root:$APP_GID" "$c" && chmod -R u+rwX,go+rX,go-w "$c"
  case $c in *-private.git) chmod -R o-rwx "$c" ;; esac      # commercial packages: not for every user
done
```

`$APP_GID` is the id of a group of the instance that magento and ai are both in.

Root-owned and read-only for magento and ai is right: the tool only reads and trusts exactly the repo it reads
(through a git folder of its own, `--upload-pack` for local transport), so the different owner is fine.

## 5. Clean the read cache (in the instance)

Files read from the surfaces repos are cached in `<data folder>/surfaces-cache/b<N>/<commit12>/`. After a fetch:

```sh
$MS repos clean-cache      # removes folders of other generations and of commits no branch points at, old index files
```

## 6. Check

`$MS doctor` has no `wanted …` warnings, and `installed core` shows the installed release from
`surfaces repo magento-surfaces surface/magento-<release>`. A `surfaces differ` warning means the host has a branch from
an older differ: rerun `build-shared-repos.sh` with the current toolset, then attach again.

