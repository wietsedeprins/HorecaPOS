#!/bin/sh
# Zet een back-up terug in de database van DEZE installatie (uitvoeren in haar map).
#
#   docker/restore.sh backups/horecapos-prod-2026-12-21_030000.sql.gz
#
# Maakt eerst nog een veiligheidsback-up van de huidige toestand. Vervangt daarna de hele database.
set -eu
cd "$(dirname "$0")/.."
FILE=${1:-}
[ -n "$FILE" ] && [ -f "$FILE" ] || { echo "Gebruik: docker/restore.sh BESTAND.sql.gz" >&2; exit 2; }
case "$FILE" in *.sql.gz) CAT="gzip -dc" ;; *.sql) CAT="cat" ;; *) echo "Alleen .sql of .sql.gz" >&2; exit 2 ;; esac
$CAT "$FILE" | head -c 4096 | grep -q "POS_\|MariaDB dump\|MySQL dump\|phpMyAdmin" || { echo "Dit lijkt geen HorecaPOS-dump." >&2; exit 1; }

PROJECT=$(grep '^COMPOSE_PROJECT_NAME=' .env | cut -d= -f2)
echo "De database van '$PROJECT' wordt VERVANGEN door: $FILE"
printf 'Typ HERSTEL om verder te gaan: '
read -r answer
[ "$answer" = "HERSTEL" ] || { echo "Gestopt, niets gewijzigd."; exit 1; }

echo "1/4 Veiligheidsback-up van de huidige toestand..."
docker compose run --rm --no-deps backup now
echo "2/4 App en cron stilleggen..."
docker compose stop app cron
echo "3/4 Database vervangen..."
docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" exec mariadb -uroot -e "DROP DATABASE IF EXISTS \`$MARIADB_DATABASE\`; CREATE DATABASE \`$MARIADB_DATABASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"'
$CAT "$FILE" | docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" exec mariadb -u"$MARIADB_USER" "$MARIADB_DATABASE"'
echo "   Schema nakijken (een export uit phpMyAdmin laat de CHECK-regels weg)..."
docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" exec mariadb -uroot -e "DROP DATABASE IF EXISTS horecapos_ref; CREATE DATABASE horecapos_ref CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL ON horecapos_ref.* TO \`$MARIADB_USER\`@\`%\`;"'
set +e
docker compose run --rm --no-deps -T -e HORECAPOS_MIGRATE=0 app php scripts/schema-check.php --reference=horecapos_ref --repair
rc=$?
set -e
docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" exec mariadb -uroot -e "DROP DATABASE IF EXISTS horecapos_ref;"'
if [ "$rc" -ne 0 ]; then
    echo "Het schema wijkt af (zie hierboven). App en cron blijven uit; stuur de lijst door." >&2
    exit 1
fi
echo "4/4 Opnieuw starten..."
docker compose up -d
echo "Klaar. Controleer: docker compose exec app php scripts/migrate.php status"
