#!/bin/sh
# Kopieert de database van PRODUCTIE naar de TESTOMGEVING, om een update eerst op echte gegevens
# te proberen. Uitvoeren vanuit de map van de testomgeving:
#
#   docker/copy-prod-to-test.sh /opt/horecapos/prod
#
# Productie wordt alleen gelezen (een dump). De testdatabase wordt volledig vervangen.
# Daarna in test: betaalsleutels van aanbieders gewist en uitgeschakeld. Test heeft een eigen APP_KEY,
# dus PIN's en tweestapsverificatie van productie werken daar niet (zie docs/DOCKER.md).
set -eu

cd "$(dirname "$0")/.."
PROD=${1:-}
[ -n "$PROD" ] && [ -f "$PROD/compose.yaml" ] && [ -f "$PROD/.env" ] || {
    echo "Gebruik: docker/copy-prod-to-test.sh MAP-VAN-PRODUCTIE" >&2; exit 2; }
PROD=$(cd "$PROD" && pwd)
[ "$PROD" != "$(pwd)" ] || { echo "Dit is de productiemap zelf." >&2; exit 1; }
grep -q '^APP_ENV=staging$' .env || { echo "Deze map is geen testomgeving (APP_ENV=staging ontbreekt in .env)." >&2; exit 1; }
grep -q '^APP_ENV=production$' "$PROD/.env" || { echo "$PROD is geen productie (APP_ENV=production)." >&2; exit 1; }

echo "De TESTdatabase in $(pwd) wordt vervangen door een kopie van PRODUCTIE ($PROD)."
printf 'Typ KOPIEER om verder te gaan: '
read -r answer
[ "$answer" = "KOPIEER" ] || { echo "Gestopt, niets gewijzigd."; exit 1; }

DUMP=$(mktemp ./backups/.prod-naar-test-XXXXXX.sql)
trap 'rm -f "$DUMP"' EXIT
echo "1/4 Dump van productie maken (alleen lezen)..."
docker compose --project-directory "$PROD" exec -T db sh -c \
    'MYSQL_PWD="$MARIADB_PASSWORD" exec mariadb-dump -u"$MARIADB_USER" --single-transaction --quick --routines --triggers --hex-blob --default-character-set=utf8mb4 "$MARIADB_DATABASE"' > "$DUMP"

echo "2/4 Test stilleggen..."
docker compose stop app cron

echo "3/4 Testdatabase vervangen..."
docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" exec mariadb -uroot -e "DROP DATABASE IF EXISTS \`$MARIADB_DATABASE\`; CREATE DATABASE \`$MARIADB_DATABASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"'
docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" exec mariadb -u"$MARIADB_USER" "$MARIADB_DATABASE"' < "$DUMP"
docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" exec mariadb -u"$MARIADB_USER" "$MARIADB_DATABASE" -e "UPDATE POS_payment_providers SET api_key_encrypted = NULL, affiliate_key_encrypted = NULL, is_active = 0 WHERE provider <> '"'"'simulator'"'"';"'

echo "4/4 Test opnieuw starten (migraties van de testversie lopen automatisch)..."
docker compose up -d
echo "Klaar. Met een eigen APP_KEY in test werken PIN's, tweestapsverificatie en QR-codes van productie daar niet;"
echo "zet dezelfde APP_KEY als productie in test/.env als je dat wel wilt testen (betaalsleutels zijn gewist)."
