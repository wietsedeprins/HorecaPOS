#!/bin/sh
# Update van één installatie (uitvoeren in haar map): back-up, nieuwe code, opnieuw bouwen, starten.
# Migraties lopen bij de start van de app-container. Eerst in test, dan in productie.
#
#   docker/update.sh                          de huidige branch bijwerken (git pull --ff-only)
#   docker/update.sh v1.24.0                  een bepaalde tag of commit
#   docker/update.sh horecapos-….tar.gz       zonder git/GitHub: een bronarchief uitpakken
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
case "${1:-}" in
    *.tar.gz)
        [ -f "$1" ] || { echo "Archief niet gevonden: $1" >&2; exit 1; }
        tar -tzf "$1" | grep -q '^horecapos/docker/Dockerfile$' || { echo "Dit is geen HorecaPOS-bronarchief." >&2; exit 1; }
        # Over de bestaande code heen; .env en backups/ zitten niet in het archief en blijven staan.
        tar -xzf "$1" --strip-components=1 -C .
        ;;
    "")
        [ -d .git ] || { echo "Geen git-map: geef het bronarchief mee (docker/update.sh horecapos-….tar.gz)." >&2; exit 1; }
        git pull --ff-only
        ;;
    *)
        git fetch --tags origin
        git checkout --detach "$1"
        ;;
esac
if [ -f VERSION ]; then
    echo "   versie: $(cat VERSION)"
elif [ -d .git ]; then
    git log -1 --format='   versie: %h %s'
fi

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
