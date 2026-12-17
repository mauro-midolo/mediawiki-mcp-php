#!/usr/bin/env bash
# Starts a disposable MediaWiki in Docker for the optional live test suite.
# Usage: tests/Live/setup-mediawiki.sh [version] [port]
# Binds to 127.0.0.1 only. Uses synthetic credentials; never reuse them elsewhere.
set -euo pipefail

VERSION="${1:-1.43}"
PORT="${2:-8089}"
NAME="mcp-mw-${VERSION//./-}"
BOT_PASSWORD="0123456789abcdefghijklmnopqrstuv" # Bot passwords are 32 chars in [0-9a-v].
export MSYS_NO_PATHCONV=1

docker rm -f "$NAME" >/dev/null 2>&1 || true
docker run -d --name "$NAME" -p "127.0.0.1:${PORT}:80" "mediawiki:${VERSION}" >/dev/null
for _ in $(seq 1 30); do
  docker exec "$NAME" test -f /var/www/html/index.php 2>/dev/null && break
  sleep 1
done

docker exec "$NAME" bash -c "
  set -e
  # maintenance/run.php exists since MediaWiki 1.40; older versions call the scripts directly.
  mw() { if [ -f maintenance/run.php ]; then php maintenance/run.php \"\$@\"; else s=\$1; shift; php maintenance/\$s.php \"\$@\"; fi; }
  mkdir -p /var/www/data && chown -R www-data:www-data /var/www/data /var/www/html/images
  mw install --dbtype=sqlite --dbpath=/var/www/data --server=http://127.0.0.1:${PORT} \
      --scriptpath= --lang=it --pass=LocalAdminPass2026 'Wiki Test' Admin >/tmp/install.log
  cat >> LocalSettings.php <<'EOF'
\$wgEnableUploads = true;
\$wgFileExtensions[] = 'pdf';
EOF
  mw createBotPassword --appid MCP \
      --grants basic,highvolume,editpage,createeditmovepage,uploadfile,delete Admin ${BOT_PASSWORD} >/dev/null
  chown -R www-data:www-data /var/www/data
  apachectl -k graceful >/dev/null 2>&1 || true
"

for _ in $(seq 1 30); do
  curl -fs "http://127.0.0.1:${PORT}/api.php?action=query&meta=siteinfo&format=json" >/dev/null && break
  sleep 1
done
GENERATOR=$(curl -fs "http://127.0.0.1:${PORT}/api.php?action=query&meta=siteinfo&format=json&formatversion=2" | sed -E 's/.*"generator":"([^"]+)".*/\1/')
echo "Started ${GENERATOR} as ${NAME}. Run:"
echo "  MEDIAWIKI_MCP_LIVE_API=http://127.0.0.1:${PORT}/api.php MEDIAWIKI_MCP_LIVE_BOT_USER=Admin@MCP \\"
echo "  MEDIAWIKI_MCP_LIVE_BOT_PASSWORD=${BOT_PASSWORD} vendor/bin/phpunit --testsuite live"
