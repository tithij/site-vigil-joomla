#!/usr/bin/env bash
# Build the Joomla-installable ZIP for the Site Vigil system plugin.
# Run from the site-vigil-joomla directory:
#   ./build.sh

set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SOURCE="$SCRIPT_DIR/plg_system_sitevigil"
DIST="$SCRIPT_DIR/dist"

VERSION="$(grep -m1 -oE '<version>[^<]+</version>' "$SOURCE/sitevigil.xml" | sed -E 's/<\/?version>//g')"
if [ -z "$VERSION" ]; then
    echo "Could not read <version> from sitevigil.xml" >&2
    exit 1
fi

DEST="$DIST/site-vigil-joomla-$VERSION.zip"

mkdir -p "$DIST"
rm -f "$DEST"

# Zip the plugin folder's *contents*, not the folder itself — Joomla's
# installer expects the manifest at the zip root.
cd "$SOURCE"
zip -r "$DEST" . --exclude "*.DS_Store" --exclude "__MACOSX/*"

# Runs JED Checker (https://github.com/joomla-extensions/jed-checker) if it's
# installed locally/in CI — free, catches encoding issues, missing update
# servers, deprecated framework calls. Not required to build; skipped quietly
# if unavailable.
if command -v jed-checker >/dev/null 2>&1; then
    jed-checker "$DEST"
else
    echo "jed-checker not found on PATH — skipping lint (see CONTRIBUTING notes)."
fi

echo "Package created: $DEST"
