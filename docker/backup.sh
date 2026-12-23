#!/bin/sh
# Back-upcontainer (image mariadb): elke nacht een volledige dump naar ./backups op de server,
# gecomprimeerd, met datum in de naam. Dumps ouder dan BACKUP_KEEP_DAYS worden verwijderd.
#   backup.sh loop   (standaard) wacht tot BACKUP_HOUR en maakt dan de dump van die dag
#   backup.sh now    meteen een dump maken (bv. voor een update)
# Het wachtwoord gaat via de omgeving (MYSQL_PWD), nooit op de opdrachtregel.
set -eu

DIR=/backups
KEEP=${BACKUP_KEEP_DAYS:-14}
HOUR=${BACKUP_HOUR:-3}
export MYSQL_PWD="${DB_PASSWORD:?DB_PASSWORD ontbreekt}"

dump() {
    stamp=$(date +%Y-%m-%d_%H%M%S)
    tmp="$DIR/.horecapos-$stamp.sql.gz.part"
    out="$DIR/${BACKUP_PREFIX:-horecapos}-$stamp.sql.gz"
    if mariadb-dump --host="${DB_HOST:-db}" --user="$DB_USERNAME" --single-transaction --quick \
        --routines --triggers --hex-blob --default-character-set=utf8mb4 "$DB_DATABASE" | gzip -6 > "$tmp"; then
        mv "$tmp" "$out"
        # Eigenaar = eigenaar van de map op de server, zodat rclone en restore.sh (als gewone
        # gebruiker) de dump kunnen lezen. Anders hoort ze bij root.
        chown "$(stat -c %u:%g "$DIR")" "$out" 2>/dev/null || true
        chmod 0640 "$out"
        echo "$(date -Iseconds) back-up gemaakt: $(basename "$out") ($(du -h "$out" | cut -f1))"
    else
        rm -f "$tmp"
        echo "$(date -Iseconds) BACK-UP MISLUKT" >&2
        return 1
    fi
    find "$DIR" -maxdepth 1 -name "${BACKUP_PREFIX:-horecapos}-*.sql.gz" -mtime +"$KEEP" -print -delete
}

case "${1:-loop}" in
    now)
        dump
        ;;
    loop)
        echo "Back-up elke nacht om ${HOUR}u, ${KEEP} dagen bewaard, in ./backups."
        last=""
        while true; do
            today=$(date +%Y-%m-%d)
            if [ "$last" != "$today" ] && ls "$DIR/${BACKUP_PREFIX:-horecapos}-${today}_"*.sql.gz >/dev/null 2>&1; then
                last=$today   # na een herstart: vandaag al gedaan
            fi
            hour=$(date +%H | sed 's/^0//')
            if [ "${hour:-0}" -ge "$HOUR" ] && [ "$last" != "$today" ]; then
                dump || true
                last=$today
            fi
            sleep 300
        done
        ;;
    *)
        echo "Gebruik: backup.sh [loop|now]" >&2
        exit 2
        ;;
esac
