#!/bin/sh
# Container entry point. Started as root it matches the data folder's owner (UID and GID from the
# environment, default 1000:1000) and runs the rest as that user; started as a normal user
# (docker run --user N:N) it runs as that user right away. lighttpd and php-cgi never run as root.
set -eu

# resolved once, the web server and the PHP scripts read the same values
if [ -n "${STUDSTASH_DATA_DIR:-}" ]; then
    DATA_DIR=$STUDSTASH_DATA_DIR
elif [ -n "${DOWNLOADS_DIR:-}" ]; then
    DATA_DIR=$DOWNLOADS_DIR
elif grep -q ' /downloads ' /proc/mounts 2>/dev/null || [ -n "$(ls -A /downloads 2>/dev/null || true)" ]; then
    DATA_DIR=/downloads   # a volume of an earlier version
else
    DATA_DIR=/data
fi
DATA_DIR=${DATA_DIR%/}
LOG_FILE=${STUDSTASH_LOG_FILE:-${LEGO_LOG_FILE:-/var/log/studstash/studstash.log}}
export STUDSTASH_DATA_DIR=$DATA_DIR STUDSTASH_LOG_FILE=$LOG_FILE

if [ "${STUDSTASH_DEPRECATED_IMAGE:-0}" = 1 ] && [ "${1:-}" != "--as-user" ]; then
    echo "[start] NOTICE: this image name (ghcr.io/philippmundhenk/legoinstructionsdownloader) is deprecated; switch to ghcr.io/philippmundhenk/studstash (same image, data and settings stay). See the README."
fi

if [ "$(id -u)" = 0 ] && [ "${1:-}" != "--as-user" ]; then
    USER_UID="$(printenv UID 2>/dev/null || true)"
    USER_GID="$(printenv GID 2>/dev/null || true)"
    USER_UID="${USER_UID:-1000}"
    USER_GID="${USER_GID:-1000}"
    if [ "$USER_UID" = 0 ] || [ "$USER_GID" = 0 ]; then
        echo "[start] WARNING: UID/GID 0 (root) is not allowed, using 1000:1000"
        USER_UID=1000
        USER_GID=1000
    fi
    mkdir -p "$DATA_DIR"
    # the top folder only (a recursive chown of a big collection would take minutes); when it is
    # not writable for the user, open it as the old image did
    if ! su-exec "$USER_UID:$USER_GID" test -w "$DATA_DIR"; then
        chmod 777 "$DATA_DIR" 2>/dev/null || echo "[start] WARNING: cannot change the permissions of $DATA_DIR"
    fi
    mkdir -p /var/log/studstash
    chown -R "$USER_UID:$USER_GID" /var/log/studstash
    echo "[start] running as uid=${USER_UID} gid=${USER_GID}"
    exec su-exec "$USER_UID:$USER_GID" "$0" --as-user
fi

mkdir -p "$DATA_DIR" "$(dirname "$LOG_FILE")" 2>/dev/null || true
touch "$LOG_FILE" /var/log/studstash/error.log /var/log/studstash/access.log 2>/dev/null \
    || echo "[start] WARNING: cannot write the log files (is $(dirname "$LOG_FILE") writable for uid $(id -u)?)"

# Mount diagnostics: invaluable for SMB/NFS mounts where uid/perms surprise you.
if [ -d "$DATA_DIR" ]; then
    echo "[start] $DATA_DIR exists: $(stat -c '%A %u:%g' "$DATA_DIR" 2>/dev/null || echo '?')"
    echo "[start] $DATA_DIR contains $(find "$DATA_DIR" -mindepth 1 -maxdepth 1 -not -name '@eaDir' 2>/dev/null | wc -l) entries"
    # Probe a few children so the log shows what the folder holds.
    find "$DATA_DIR" -mindepth 1 -maxdepth 1 -type d -not -name '@eaDir' 2>/dev/null | head -3 | while read -r child; do
        echo "[start]   $(basename "$child"): $(ls "$child" 2>/dev/null | tr '\n' ' ' | head -c 200)"
    done
    if ! { test -r "$DATA_DIR" && test -w "$DATA_DIR"; }; then
        echo "[start] WARNING: uid=$(id -u) cannot read and write $DATA_DIR: list and downloads will fail"
    fi
else
    echo "[start] WARNING: $DATA_DIR does not exist: volume not mounted?"
fi

# Move set folders of earlier versions to sets/lego/<number>/ with a set.txt (bin/migrate.php,
# docs/adr/0001-storage.md). Idempotent; a folder that cannot be moved is read in place. We tee
# to stdout so the [migrate] lines land directly in `docker logs`: the tail below starts with -n 0
# and would skip them.
echo "[start] running migration"
{ php /var/www/bin/migrate.php "$DATA_DIR" 2>&1 || true; } | tee -a "$LOG_FILE"

# Forward log files to docker stdout so `docker logs` shows fetch progress + errors.
tail -n 0 -F "$LOG_FILE" /var/log/studstash/error.log /var/log/studstash/access.log &

# Fill in what sets of earlier versions are missing (src/Backfill.php): details, pictures,
# instructions. In the background, slow on purpose and resumable; backfill.enabled in config.json
# switches it off. Its lines go to the log file above.
echo "[start] starting the backfill in the background"
php /var/www/bin/backfill.php --auto "$DATA_DIR" >/dev/null 2>&1 &

# Download queue (#32, bin/queue.php): jobs that were running when the container stopped are put
# back in line and downloaded one at a time. The worker ends when nothing is waiting; the app starts
# it again when a job is added.
echo "[start] starting the download queue worker"
php /var/www/bin/queue.php "$DATA_DIR" >/dev/null 2>&1 &

# Local catalog (#18, bin/catalog.php): fill sets from the catalog once after start, and every
# hour refresh it when catalog.refresh_days in config.json says so and fill new sets. Its lines
# go to the log, which the tail above forwards. Sets without instructions are queued to be asked
# for again when their back-off says so (#212, bin/recheck.php, recheck.enabled in config.json).
(
    while true; do
        php /var/www/bin/catalog.php scheduled >>"$LOG_FILE" 2>&1 || true
        php /var/www/bin/recheck.php "$DATA_DIR" >/dev/null 2>&1 || true
        # COBI's manuals: one light look a month whether they are back (#207); never switches them on
        php /var/www/bin/cobi-probe.php "$DATA_DIR" >/dev/null 2>&1 || true
        php /var/www/bin/queue.php "$DATA_DIR" >/dev/null 2>&1 || true
        sleep 3600
    done
) &

echo "[start] launching lighttpd; logs follow"
exec lighttpd -D -f /etc/lighttpd/lighttpd.conf
