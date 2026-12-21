#!/bin/sh
# Cron-container: elke minuut de periodieke taken (e-mailwachtrij, herinneringen, opruimen,
# automatische back-up in de app). TaskRunner zet zelf een slot in de database, dus dubbel werk
# met de taken die na gewone aanvragen lopen is niet mogelijk.
set -u
echo "HorecaPOS cron gestart (elke ${CRON_INTERVAL:-60} s)."
while true; do
    php /app/scripts/cron.php | grep -v '^Niets aan de beurt.$' || true
    sleep "${CRON_INTERVAL:-60}"
done
