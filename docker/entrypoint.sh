#!/bin/bash
# Roller: web | worker. Beständig data (config.php, bilagor, backuper) ligger i volymen /data.
set -e

ROLE="${1:-web}"
APP=/var/www/helpdesk
DATA=/data

: "${HELPDESK_DB_HOST:=db}"
: "${HELPDESK_DB_PORT:=3306}"
: "${HELPDESK_DB_NAME:=helpdesk}"
: "${HELPDESK_DB_USER:=helpdesk}"
: "${HELPDESK_BASE_URL:=http://localhost:8080}"
export HELPDESK_DB_HOST HELPDESK_DB_PORT HELPDESK_DB_NAME HELPDESK_DB_USER HELPDESK_DB_PASS HELPDESK_BASE_URL

echo "$ROLE" > /tmp/helpdesk-role

log() {
    echo "helpdesk[$ROLE]: $*" >&2
}

if [ -z "${HELPDESK_DB_PASS:-}" ]; then
    log "HELPDESK_DB_PASS är inte satt"
    exit 1
fi

MY=(mariadb --skip-ssl -h"$HELPDESK_DB_HOST" -P"$HELPDESK_DB_PORT" -u"$HELPDESK_DB_USER" -p"$HELPDESK_DB_PASS" "$HELPDESK_DB_NAME")

# ---- Beständig data: config.php och storage/ flyttas till /data
mkdir -p "$DATA/storage/attachments" "$DATA/storage/backups"

if [ ! -f "$DATA/config.php" ]; then
    log "skapar $DATA/config.php från config.sample.php (redigera den för M365, SAML, mail m.m.)"
    cp "$APP/config.sample.php" "$DATA/config.php"
fi

ln -sf "$DATA/config.php" "$APP/config.php"

if [ ! -L "$APP/storage" ]; then
    cp -an "$APP/storage/." "$DATA/storage/" 2>/dev/null || true
    rm -rf "$APP/storage"
    ln -s "$DATA/storage" "$APP/storage"
fi

chown -R www-data:www-data "$DATA"

# ---- Vänta på databasen
for i in $(seq 1 120); do
    if "${MY[@]}" -e 'SELECT 1' >/dev/null 2>&1; then
        break
    fi
    if [ "$i" = 120 ]; then
        log "databasen svarar inte"
        exit 1
    fi
    sleep 1
done

CUR=$(grep -o "APP_VERSION', '[0-9.]*" "$APP/src/bootstrap.php" | grep -o "[0-9.]*$")

# Sant om $1 är en högre version än $2
newer() {
    [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | tail -1)" = "$1" ]
}

set_version() {
    "${MY[@]}" -e "INSERT INTO settings (k, v) VALUES ('schema_version', '$1') ON DUPLICATE KEY UPDATE v = VALUES(v)"
}

get_version() {
    "${MY[@]}" -N -e "SELECT v FROM settings WHERE k = 'schema_version'" 2>/dev/null || true
}

# ---- Databasschema och migreringar (bara web-rollen, worker väntar)
if [ "$ROLE" = web ]; then
    if [ -z "$("${MY[@]}" -N -e "SHOW TABLES LIKE 'users'")" ]; then
        log "tom databas - läser in schemat ($CUR)"
        "${MY[@]}" < "$APP/install/schema.sql"
        set_version "$CUR"
    else
        REC=$(get_version)
        REC="${REC:-0.01}"

        for f in $(ls "$APP"/install/upgrade_*.sql 2>/dev/null | sort -V); do
            v=$(basename "$f" .sql)
            v="${v#upgrade_}"

            if newer "$v" "$REC" && ! newer "$v" "$CUR"; then
                log "migrering install/upgrade_$v.sql"
                "${MY[@]}" --force < "$f" || log "VARNING: upgrade_$v.sql gav fel (upprepade satser är väntade)"
            fi
        done

        set_version "$CUR"
    fi
else
    for i in $(seq 1 180); do
        if [ "$(get_version)" = "$CUR" ]; then
            break
        fi
        sleep 1
    done
fi

case "$ROLE" in
    web)
        php-fpm -F &
        FPM=$!
        nginx -g 'daemon off;' &
        NGX=$!
        trap 'kill $FPM $NGX 2>/dev/null' TERM INT
        wait -n
        kill $FPM $NGX 2>/dev/null
        exit 1
        ;;
    worker)
        log "startar (mailhämtning, mailkö och versionskontroll var 60:e sekund)"
        while true; do
            runuser -u www-data -- php "$APP/cron/run.php" || log "körningen misslyckades"
            date +%s > /tmp/helpdesk-worker-beat
            sleep 60
        done
        ;;
    *)
        log "okänd roll '$ROLE' (web | worker)"
        exit 2
        ;;
esac
