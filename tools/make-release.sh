#!/usr/bin/env bash
# Builds PatchTracker_<version>.zip (the folder inside the zip is named patchtracker).
# The version is read from VERSION.
set -euo pipefail
cd "$(dirname "$0")/.."

VERSION=$(tr -d '[:space:]' < VERSION)
ZIP="PatchTracker_${VERSION}.zip"
STAGE=$(mktemp -d)

mkdir -p "$STAGE/patchtracker"
cp -r VERSION index.php README.md CHANGELOG.md public src sql lang config data "$STAGE/patchtracker/"
[ -f LICENSE ] && cp LICENSE "$STAGE/patchtracker/"

# Never ship local config, keys for encryption or runtime files
rm -f "$STAGE/patchtracker/config/config.php"
find "$STAGE/patchtracker/data" -mindepth 1 ! -name '.htaccess' ! -name '.gitkeep' -exec rm -rf {} +

rm -f "$ZIP"
(cd "$STAGE" && zip -qr "$OLDPWD/$ZIP" patchtracker -x '*.log' '*/.DS_Store')
rm -rf "$STAGE"
echo "$ZIP"
