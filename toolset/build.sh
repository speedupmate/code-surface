#!/bin/sh
# Builds code-surface from a pinned source (unpacked src.tar.gz in $SRC, default /w/src) into $OUT (default
# /w/out): bin/, src/, config/, production vendor/, composer.json, composer.lock, docs/, skills/, README.md, LICENSE.
# Runs on the host as a confirmed host step, in a PHP 8.4 CLI image with composer, git and unzip.
set -eu
SRC=${SRC:-/w/src}
OUT=${OUT:-/w/out}
cd "$SRC"
chmod -R go-w .                    # git archive writes group-writable files; rule packs others can write are refused
php -r 'exit(version_compare(PHP_VERSION, "8.4.1", ">=") ? 0 : 1);' || { echo "PHP >= 8.4.1 required" >&2; exit 1; }
composer install --no-interaction --no-progress --prefer-dist --quiet
vendor/bin/phpunit --testsuite unit --no-progress            # unit suite only: integration tests need an instance
composer install --no-interaction --no-progress --prefer-dist --quiet --no-dev --classmap-authoritative
rm -rf "$OUT" && mkdir -p "$OUT"
cp -r bin src config vendor docs skills composer.json composer.lock README.md LICENSE "$OUT/"
php "$OUT/bin/code-surface" list >/dev/null              # the built tree starts
echo "built into $OUT"
