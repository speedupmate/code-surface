#!/bin/sh
# Builds or updates the shared repos on the host: the surfaces repos magento-surfaces.git and
# hyva-surfaces-private.git, and (with a clones folder) the Hyvä and Magewire branches of the sources repos.
# Runs as a confirmed host step in a throwaway PHP 8.4 CLI container (e.g. php:8.4-cli-alpine) with a built toolset.
# Idempotent: commits are reproducible, so a branch moves only when its bytes change; unchanged branches are named
# "unchanged". At the end each repo it wrote has no hooks and is gc'd; the public ones are world-readable, the private
# ones only for their owner and group.
#
# usage: build-shared-repos.sh <toolset dir> <sources root> <surfaces root> [<clones dir> | -] [jobs]
#   <sources root>   holds magento-sources.git and magento-sources-private.git (read-only is enough without clones)
#   <surfaces root>  magento-surfaces.git and hyva-surfaces-private.git are created or updated in it
#   <clones dir>     read-only copies of the Hyvä clones, one folder per package (magento2-theme-module,
#                    magento2-default-theme, ..., magewire, those of PACK_PACKAGES). With it, `sources add` first
#                    writes one branch per stable tag into the sources repos (then <sources root> must be writable). A
#                    public package without a clone there comes from https://github.com/<package>.
#   jobs             parallel builds (default 8)
# environment: RELEASES (default 2.4.7-p10,2.4.8-p2,2.4.8-p3,2.4.8-p4,2.4.8-p5,2.4.9)
#              MAGEOS   (default all: every mageos-* branch of the sources repo)
#              SETS     (default: hyva-theme-module hyva-default-theme hyva-compat-module-fallback hyva-base-layout-reset hyva-email-module hyva-order-cancellation-webapi hyva-mollie-theme-bundle magewire)
#              PACK_PACKAGES  private packages of a rule pack, as <package>:<clone folder>:<set>, separated by spaces;
#                             name the pack's folder in CODE_SURFACE_PACKS
#
#   e.g. build-shared-repos.sh /w/out /srv/toolsets/magento-sources /srv/toolsets/magento-surfaces /w/clones 8
set -eu
TOOL=$1; SRC=$2; OUT=$3; CLONES=${4:--}; JOBS=${5:-8}
RELEASES=${RELEASES:-2.4.7-p10,2.4.8-p2,2.4.8-p3,2.4.8-p4,2.4.8-p5,2.4.9}
MAGEOS=${MAGEOS:-all}
SETS=${SETS:-hyva-theme-module hyva-default-theme hyva-compat-module-fallback hyva-base-layout-reset hyva-email-module hyva-order-cancellation-webapi hyva-mollie-theme-bundle magewire}
PACK_PACKAGES=${PACK_PACKAGES:-}
for p in $PACK_PACKAGES; do SETS="$SETS ${p##*:}"; done
command -v git >/dev/null 2>&1 || apk add --no-cache git >/dev/null
MS="php -d memory_limit=4G $TOOL/bin/code-surface"
export CODE_SURFACE_CORE_REPO="$SRC/magento-sources.git"
export CODE_SURFACE_CORE_REPO_PRIVATE="$SRC/magento-sources-private.git"
export CODE_SURFACE_CORE_STORE=/nonexistent          # never a shared core store folder: builds come from the sources repos
$MS core-store check-memory                              # fails early: build workers inherit this limit
mkdir -p "$OUT"
FAILED=0
START=$(date +%s)

private() { case " $PACK_PACKAGES " in *":$1 "*) echo -private ;; *) echo '' ;; esac; }

# 1. Sources branches of the Hyvä and Magewire packages, from the clones (read in place: tag, archive)
if [ "$CLONES" != "-" ]; then
    for pair in hyva-themes/magento2-theme-module:magento2-theme-module hyva-themes/magento2-default-theme:magento2-default-theme \
        hyva-themes/magento2-compat-module-fallback:magento2-compat-module-fallback \
        hyva-themes/magento2-base-layout-reset:magento2-base-layout-reset hyva-themes/magento2-email-module:magento2-email-module \
        hyva-themes/magento2-order-cancellation-webapi:magento2-order-cancellation-webapi \
        hyva-themes/magento2-mollie-theme-bundle:magento2-mollie-theme-bundle magewirephp/magewire:magewire $PACK_PACKAGES; do
        pkg=${pair%%:*}; dir=${pair#*:}; dir=$CLONES/${dir%%:*}
        case " $PACK_PACKAGES " in *" $pkg:"*) repo=$SRC/magento-sources-private.git ;; *) repo=$SRC/magento-sources.git ;; esac
        if [ -d "$dir" ]; then from=$dir
        elif [ "$repo" = "$SRC/magento-sources.git" ]; then from=https://github.com/$pkg
        else echo "sources: no clone of $pkg in $CLONES: skipped"; continue; fi
        $MS sources add --package="$pkg" --from="$from" --repo="$repo" || FAILED=1
    done
fi

# 2. Surfaces branches: Magento releases (snapshots and core diffs), then the package sets (snapshots only)
$MS surfaces build --set=magento --versions="$RELEASES" --repo="$OUT/magento-surfaces.git" --jobs="$JOBS" || FAILED=1
# Mage-OS releases: after Magento, so each branch also gets the diff from its Magento base where that has a branch
$MS surfaces build --set=mageos --versions="$MAGEOS" --repo="$OUT/magento-surfaces.git" --jobs="$JOBS" || FAILED=1
for set in $SETS; do
    suffix=$(private "$set")
    if ! git -c safe.directory='*' --git-dir="$SRC/magento-sources$suffix.git" for-each-ref --format=x "refs/heads/$set-*" 2>/dev/null | grep -q x; then
        echo "surfaces $set: no $set-* branches in $SRC/magento-sources$suffix.git: skipped (run with a clones dir first)"
        continue
    fi
    case $suffix in '') name=magento-surfaces ;; *) name=hyva-surfaces-private ;; esac
    $MS surfaces build --set="$set" --versions=all --repo="$OUT/$name.git" --jobs="$JOBS" || FAILED=1
done

# 3. Read-only friendly: no hooks, packed, world-readable; a summary per repo
for repo in "$OUT/magento-surfaces.git" "$OUT/hyva-surfaces-private.git" "$SRC/magento-sources.git" "$SRC/magento-sources-private.git"; do
    [ -d "$repo" ] || continue
    if [ -w "$repo" ]; then
        rm -rf "$repo/hooks" && mkdir "$repo/hooks"
        git -c safe.directory='*' --git-dir="$repo" gc --quiet --prune=now
        # the private repos hold commercial packages: only the owner and the repo's group may read them
        case $repo in *-private.git) chmod -R u+rwX,g+rX,g-w,o-rwx "$repo" ;; *) chmod -R a+rX "$repo" ;; esac
    fi
    echo "$repo: $(git -c safe.directory='*' --git-dir="$repo" for-each-ref refs/heads | wc -l) branches, $(git -c safe.directory='*' --git-dir="$repo" count-objects -vH | sed -n 's/^size-pack: //p') packed$([ -w "$repo" ] || echo ' (read-only here: not repacked)')"
done
echo "done in $(( $(date +%s) - START )) s$([ $FAILED = 0 ] || echo '; SOME STEPS FAILED (see above)')"
exit $FAILED
