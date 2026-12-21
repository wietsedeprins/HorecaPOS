#!/bin/sh
# Update van één installatie (uitvoeren in haar map): back-up, nieuwe code, opnieuw bouwen, starten.
# Migraties lopen bij de start van de app-container. Eerst in test, dan in productie.
#
#   docker/update.sh            de huidige branch bijwerken (git pull --ff-only)
#   docker/update.sh v1.24.0    een bepaalde tag of commit
set -eu
cd "$(dirname "$0")/.."
[ -f .env ] || { echo ".env ontbreekt." >&2; exit 1; }

echo "1/4 Back-up van de database..."
if docker compose ps --status running --services 2>/dev/null | grep -qx db; then
    docker compose run --rm --no-deps backup now
else
    echo "   (database draait niet, geen back-up gemaakt)"
fi

echo "2/4 Nieuwe code ophalen..."
if [ -n "${1:-}" ]; then
    git fetch --tags origin
    git checkout --detach "$1"
else
    git pull --ff-only
fi
git log -1 --format='   versie: %h %s'

echo "3/4 Bouwen en starten..."
docker compose up -d --build --remove-orphans

echo "4/4 Wachten op de gezondheidscontrole..."
i=0
until [ "$(docker inspect -f '{{.State.Health.Status}}' "$(docker compose ps -q app)")" = healthy ]; do
    i=$((i + 1))
    if [ "$i" -ge 60 ]; then
        echo "De app werd niet gezond. Kijk in: docker compose logs app" >&2
        exit 1
    fi
    sleep 3
done
docker compose exec -T app php scripts/migrate.php status | tail -3
echo "Klaar."
