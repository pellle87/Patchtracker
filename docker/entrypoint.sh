#!/bin/bash
# PatchTracker container start. Persistent data (encryption key, cache, backups) lives in /data.
set -e

APP=/var/www/patchtracker

: "${PATCHTRACKER_DB_HOST:=db}"
: "${PATCHTRACKER_DB_PORT:=3306}"
: "${PATCHTRACKER_DB_NAME:=patchtracker}"
: "${PATCHTRACKER_DB_USER:=patchtracker}"
export PATCHTRACKER_DB_HOST PATCHTRACKER_DB_PORT PATCHTRACKER_DB_NAME PATCHTRACKER_DB_USER PATCHTRACKER_DB_PASS

log() {
    echo "patchtracker: $*" >&2
}

if [ -z "${PATCHTRACKER_DB_PASS:-}" ]; then
    log "PATCHTRACKER_DB_PASS is not set"
    exit 1
fi

mkdir -p /data
chown -R www-data:www-data /data
chmod 750 /data

# Wait for the database, then create or migrate the schema.
for i in $(seq 1 120); do
    if runuser -u www-data -- php "$APP/src/cli/migrate.php" 2>/tmp/migrate.err; then
        break
    fi
    if [ "$i" = 120 ]; then
        log "database not reachable or migration failed:"
        cat /tmp/migrate.err >&2
        exit 1
    fi
    sleep 1
done
log "database ready (v$(cat "$APP/VERSION"))"

php-fpm -F &
FPM=$!
nginx -g 'daemon off;' &
NGX=$!
trap 'kill $FPM $NGX 2>/dev/null' TERM INT
wait -n
kill $FPM $NGX 2>/dev/null
exit 1
