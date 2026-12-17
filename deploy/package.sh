#!/usr/bin/env bash
# Build the two release files of the WhatsApp Gateway (developed by Slyker Tech Web Services, https://slykertech.net):
#
#   dist/wagw-central-<version>.tar.gz     the central dashboard with production dependencies and install.sh
#   dist/wagw-whmcs-addon-<version>.zip    the WHMCS addon (unzip into the WHMCS root folder)
#   dist/SHA256SUMS                        checksums of both
#
# Run it on a build machine with PHP 8.3+ and Composer (not on the server). Your working copy is not changed:
# dependencies are installed into a staging copy.
#
#   deploy/package.sh
#
# Environment overrides:
#   PHP_BIN        PHP used for the zip step (default: php). Needs the zip extension.
#   COMPOSER_CMD   how to run Composer (default: composer)
set -euo pipefail

HERE="$(cd "$(dirname "$0")/.." && pwd)"
PHP_BIN="${PHP_BIN:-php}"
COMPOSER_CMD="${COMPOSER_CMD:-composer}"
VERSION="$(sed -n "s/.*ADDON_VERSION = '\([^']*\)'.*/\1/p" "$HERE/whmcs-addon/modules/addons/wagw/lib/Config.php")"
[ -n "$VERSION" ] || { echo "package: cannot read the version from Config::ADDON_VERSION" >&2; exit 1; }

DIST="$HERE/dist"
STAGE="$DIST/stage"
CENTRAL_NAME="wagw-central-$VERSION"
ADDON_NAME="wagw-whmcs-addon-$VERSION"
rm -rf "$STAGE"
mkdir -p "$STAGE/$CENTRAL_NAME/central" "$STAGE/$ADDON_NAME"

echo "==> central $VERSION: staging"
# Copy the app without local state, dev caches or tests.
tar -C "$HERE/central" -cf - \
    --exclude='./vendor' --exclude='./node_modules' --exclude='./.env' --exclude='./storage' --exclude='./tests' \
    --exclude='./database/*.sqlite' --exclude='./bootstrap/cache/*.php' --exclude='./.phpunit*' --exclude='./phpunit.xml' . \
  | tar -C "$STAGE/$CENTRAL_NAME/central" -xf -
mkdir -p "$STAGE/$CENTRAL_NAME/central/bootstrap/cache"

echo "==> central: production dependencies"
(cd "$STAGE/$CENTRAL_NAME/central" && $COMPOSER_CMD install --no-dev --optimize-autoloader --classmap-authoritative \
    --no-interaction --no-progress --prefer-dist --quiet)
rm -f "$STAGE/$CENTRAL_NAME/central"/bootstrap/cache/*.php

cp "$HERE/deploy/install.sh" "$HERE/deploy/bootstrap.sh" "$HERE/deploy/envwrite.php" "$HERE/deploy/cron.txt" "$STAGE/$CENTRAL_NAME/"
cp "$HERE/tools/hostcheck/hostcheck.php" "$STAGE/$CENTRAL_NAME/"
cp "$HERE/docs/install/INSTALL.md" "$HERE/docs/install/WHMCS_SETUP.md" "$STAGE/$CENTRAL_NAME/"
cp "$HERE/docs/templates/WHATSAPP_TEMPLATES.md" "$STAGE/$CENTRAL_NAME/"
echo "$VERSION" > "$STAGE/$CENTRAL_NAME/VERSION"
chmod +x "$STAGE/$CENTRAL_NAME/install.sh"
tar -C "$STAGE" -czf "$DIST/$CENTRAL_NAME.tar.gz" "$CENTRAL_NAME"

echo "==> WHMCS addon $VERSION"
mkdir -p "$STAGE/$ADDON_NAME/modules/addons"
cp -R "$HERE/whmcs-addon/modules/addons/wagw" "$STAGE/$ADDON_NAME/modules/addons/"
cp "$HERE/docs/install/WHMCS_SETUP.md" "$STAGE/$ADDON_NAME/"
rm -f "$DIST/$ADDON_NAME.zip"
$PHP_BIN -r '
    [$self, $src, $zipPath] = $argv;
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { fwrite(STDERR, "cannot create $zipPath\n"); exit(1); }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $rel = str_replace("\\", "/", substr($file->getPathname(), strlen($src) + 1));
        $zip->addFile($file->getPathname(), $rel);
    }
    $zip->close();' "$STAGE/$ADDON_NAME" "$DIST/$ADDON_NAME.zip"

cp "$HERE/deploy/bootstrap.sh" "$HERE/deploy/wagw-setup.php" "$HERE/deploy/wagw-addon-setup.php" "$DIST/"
(cd "$DIST" && sha256sum "$CENTRAL_NAME.tar.gz" "$ADDON_NAME.zip" bootstrap.sh wagw-setup.php wagw-addon-setup.php > SHA256SUMS)
rm -rf "$STAGE"

echo
echo "Built:"
ls -lh "$DIST/$CENTRAL_NAME.tar.gz" "$DIST/$ADDON_NAME.zip" | awk '{print "  " $5 "  " $9}'
echo "  checksums: $DIST/SHA256SUMS"
