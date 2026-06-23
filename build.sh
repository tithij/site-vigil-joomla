#!/usr/bin/env bash
# Build the Joomla-installable ZIP for the Site Vigil system plugin.
# Run from the site-vigil-joomla directory:
#   ./build.sh

set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SOURCE="$SCRIPT_DIR/plg_system_sitevigil"
DIST="$SCRIPT_DIR/dist"
DEST="$DIST/plg_system_sitevigil.zip"

mkdir -p "$DIST"
rm -f "$DEST"

cd "$SOURCE"
zip -r "$DEST" . --exclude "*.DS_Store" --exclude "__MACOSX/*"

echo "Package created: $DEST"
