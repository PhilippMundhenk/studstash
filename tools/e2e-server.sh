#!/bin/sh
# Serves public/ on lighttpd + php-cgi, as in the container, for the browser tests:
#   tools/e2e-server.sh PORT RUN_DIR
# The data folder is RUN_DIR/data (served as /downloads/), the log RUN_DIR/studstash.log.
# STUDSTASH_LEGO_BASE_URL points the downloads (lego.com, archive.org, brickinstructions.com) at
# tools/source-sim, and so does the LDraw parts library of the 3D models (#42).
set -eu
port=$1
run=$(realpath -m "$2")
root=$(realpath "$(dirname "$0")/..")
phpcgi=$(command -v php-cgi)
mkdir -p "$run/data" "$run/upload"
cat > "$run/lighttpd.conf" <<CONF
server.document-root = "$root/public"
server.upload-dirs = ( "$run/upload" )
server.errorlog = "$run/error.log"
server.port = $port
server.bind = "127.0.0.1"
server.modules = ( "mod_indexfile", "mod_access", "mod_alias", "mod_fastcgi", "mod_staticfile" )
index-file.names = ( "index.php" )
alias.url = ( "/downloads/" => "$run/data/" )
\$HTTP["url"] =~ "^/downloads/(config\\.json|locks/)" { url.access-deny = ( "" ) }
mimetype.assign = ( ".css" => "text/css", ".js" => "text/javascript", ".svg" => "image/svg+xml",
  ".png" => "image/png", ".jpg" => "image/jpeg", ".pdf" => "application/pdf", ".txt" => "text/plain",
  ".json" => "application/json", ".webmanifest" => "application/manifest+json", ".html" => "text/html",
  ".mjs" => "text/javascript", ".wasm" => "application/wasm" )
fastcgi.server = ( ".php" => ((
  "bin-path" => "$phpcgi",
  "socket" => "$run/php.sock",
  "max-procs" => 1,
  "bin-environment" => (
    "PHP_FCGI_CHILDREN" => "4",
    "STUDSTASH_DATA_DIR" => "$run/data",
    "STUDSTASH_LOG_FILE" => "$run/studstash.log",
    "STUDSTASH_LEGO_BASE_URL" => "${STUDSTASH_LEGO_BASE_URL:-http://127.0.0.1:8865}",
    "STUDSTASH_HTTP_TIMEOUT" => "5",
    "STUDSTASH_HTTP_DELAY_MS" => "0",
    "STUDSTASH_BACKFILL_DELAY_MS" => "0",
    "STUDSTASH_SOURCES_ARCHIVE_ORG_BASE_URL" => "${STUDSTASH_LEGO_BASE_URL:-http://127.0.0.1:8865}",
    "STUDSTASH_SOURCES_BRICKINSTRUCTIONS_BASE_URL" => "${STUDSTASH_LEGO_BASE_URL:-http://127.0.0.1:8865}",
    "STUDSTASH_LDRAW_LIBRARY_URL" => "${STUDSTASH_LEGO_BASE_URL:-http://127.0.0.1:8865}/library/updates/complete.zip",
    "STUDSTASH_SOURCES_COBI_BASE_URL" => "${STUDSTASH_LEGO_BASE_URL:-http://127.0.0.1:8865}",
    "STUDSTASH_SOURCES_COBI_MANUALS_BASE_URL" => "${STUDSTASH_LEGO_BASE_URL:-http://127.0.0.1:8865}",
    "STUDSTASH_SOURCES_COBI_SHOP_URL" => "${STUDSTASH_LEGO_BASE_URL:-http://127.0.0.1:8865}",
    "STUDSTASH_CATALOG_PICTURES_BASE_URL" => "${STUDSTASH_LEGO_BASE_URL:-http://127.0.0.1:8865}/fallback-sets",
  ),
)) )
# part pictures have php-cgi workers of their own, as in docker/lighttpd.conf (#122)
\$HTTP["url"] == "/part-image.php" {
  fastcgi.server = ( ".php" => ((
    "bin-path" => "$phpcgi",
    "socket" => "$run/php-images.sock",
    "max-procs" => 1,
    "bin-environment" => (
      "PHP_FCGI_CHILDREN" => "4",
      "STUDSTASH_DATA_DIR" => "$run/data",
      "STUDSTASH_LOG_FILE" => "$run/studstash.log",
      "STUDSTASH_HTTP_TIMEOUT" => "5",
    ),
  )) )
}
# the health check has a php-cgi of its own, as in docker/lighttpd.conf (#118)
\$HTTP["url"] == "/api.php" {
  \$HTTP["querystring"] =~ "(^|&)action=health(&|\$)" {
    fastcgi.server = ( ".php" => ((
      "bin-path" => "$phpcgi",
      "socket" => "$run/php-health.sock",
      "max-procs" => 1,
      "bin-environment" => (
        "PHP_FCGI_CHILDREN" => "1",
        "STUDSTASH_DATA_DIR" => "$run/data",
        "STUDSTASH_LOG_FILE" => "$run/studstash.log",
      ),
    )) )
  }
}
CONF
# lighttpd starts php-cgi in its own session, so the workers outlive a kill of this process
# group. With Playwright's pipes as their stdout/stderr they keep the pipes open and Playwright's
# webServer teardown waits forever; give them a file instead (the log is in the CI artifacts).
exec lighttpd -D -f "$run/lighttpd.conf" >>"$run/lighttpd.out" 2>&1 </dev/null
