#!/usr/bin/env bash
# Builds the installation archive: build/mediawiki-mcp-php-<version>.zip
#   mediawiki-mcp-php/mcp/      -> upload to the web server (contents of src/)
#   mediawiki-mcp-php/config/   -> private configuration directory (outside the web root if possible)
#   documentation, examples, LICENSE
set -euo pipefail

VERSION="${1:?usage: package.sh <version>}"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
OUT="$ROOT/build"
STAGE="$OUT/stage/mediawiki-mcp-php"

rm -rf "$OUT/stage"
mkdir -p "$STAGE/mcp" "$STAGE/config"
cp -R "$ROOT/src/." "$STAGE/mcp/"
cp "$ROOT/config/config.example.php" "$ROOT/config/.htaccess" "$STAGE/config/"
cp -R "$ROOT/docs" "$ROOT/examples" "$STAGE/"
cp "$ROOT/README.md" "$ROOT/LICENSE" "$ROOT/CHANGELOG.md" "$ROOT/SECURITY.md" "$STAGE/"

# Never ship private files, even if present in a working copy.
find "$STAGE" \( -name 'config.php' -o -name 'proxy-key.php' -o -name '*.pem' -o -name '*.key' -o -name '.env*' \) -delete

(cd "$OUT/stage" && zip -qr -X "$OUT/mediawiki-mcp-php-$VERSION.zip" mediawiki-mcp-php)
(cd "$OUT" && sha256sum "mediawiki-mcp-php-$VERSION.zip" > "mediawiki-mcp-php-$VERSION.zip.sha256")
rm -rf "$OUT/stage"
echo "Built $OUT/mediawiki-mcp-php-$VERSION.zip"
