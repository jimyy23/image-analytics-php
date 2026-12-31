#!/bin/sh
set -eu

cd "$(dirname "$0")/.."
test -f vendor/autoload.php || {
    echo 'Run composer install --no-dev --prefer-dist --classmap-authoritative first.' >&2
    exit 1
}

root=$(pwd)
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
mkdir -p "$stage/public_html" "$stage/image-analytics-private" dist
cp public/.htaccess public/index.php "$stage/public_html/"
cp -R app vendor composer.json composer.lock schema.sql migrations "$stage/image-analytics-private/"
# Always package the committed configuration template so local edits stay private.
git show HEAD:config.php > "$stage/image-analytics-private/config.php"
cp DEPLOYMENT.md "$stage/"
(
    cd "$stage"
    zip -q -r image-analytics-directadmin.zip public_html image-analytics-private DEPLOYMENT.md \
        -x '*/.git/*' '*/.git'
)
mv "$stage/image-analytics-directadmin.zip" "$root/dist/"
