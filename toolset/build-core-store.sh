#!/bin/sh
# Builds the shared read-only Magento core store with a built toolset and the magento-sources
# repo, verifies it, and moves it to <out-root>/<id>, where <id> = b<generation>-<first 12 of the manifest's sha256>.
# Runs on the host as a confirmed host step, after build-sources.sh, in the same PHP 8.4 CLI image as build.sh.
# It never switches `current`: the attach step does, after the store has been copied where instances mount it.
#
# usage: build-core-store.sh <toolset dir> <magento-sources.git> <out root> <releases, comma-separated> [jobs]
#   e.g. build-core-store.sh /w/out /opt/toolsets/magento-sources/magento-sources.git /w/core 2.4.9,2.4.8-p2,2.4.8-p3,2.4.8-p4,2.4.8-p5,2.4.7-p10 8
set -eu
TOOL=$1; REPO=$2; ROOT=$3; RELEASES=$4; JOBS=${5:-8}
php -d memory_limit=4G "$TOOL/bin/code-surface" core-store check-memory   # fails early: build workers inherit this limit
mkdir -p "$ROOT"
TMP="$ROOT/.build-$$"
rm -rf "$TMP"
CODE_SURFACE_CORE_REPO="$REPO" php -d memory_limit=4G "$TOOL/bin/code-surface" core-store build --releases="$RELEASES" --out="$TMP" --jobs="$JOBS"
php "$TOOL/bin/code-surface" core-store verify --out="$TMP"
GEN=$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["builder_version"];' "$TMP/manifest.json")
ID="b$GEN-$(sha256sum "$TMP/manifest.json" | cut -c1-12)"
if [ -e "$ROOT/$ID" ]; then rm -rf "$TMP"; echo "already built: $ROOT/$ID"; exit 0; fi
mv "$TMP" "$ROOT/$ID"
chmod -R a-w "$ROOT/$ID"
echo "built $ROOT/$ID ($(du -sh "$ROOT/$ID" | cut -f1)); point current at it when attaching"
