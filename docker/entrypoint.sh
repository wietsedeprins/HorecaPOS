#!/bin/sh
# HorecaPOS-container: wacht op de database, voert openstaande migraties uit (alleen de app-container)
# en start dan Apache of het opgegeven commando (de cron-container).
set -eu

if [ -z "${APP_KEY:-}" ] || [ -z "${DB_DATABASE:-}" ]; then
    echo "HorecaPOS: APP_KEY of DB_DATABASE ontbreekt. Maak .env aan met docker/init-env.sh (zie docs/DOCKER.md)." >&2
    exit 1
fi

# Wachten tot de database antwoordt (max. ongeveer 2 minuten).
tries=0
until php -r '
    require "/app/vendor/autoload.php";
    $h = (string) App\Core\Env::get("DB_HOST", "db"); $p = (int) App\Core\Env::get("DB_PORT", "3306");
    try {
        new PDO("mysql:host=$h;port=$p;dbname=" . App\Core\Env::get("DB_DATABASE"), (string) App\Core\Env::get("DB_USERNAME"), (string) App\Core\Env::get("DB_PASSWORD"), [PDO::ATTR_TIMEOUT => 3]);
    } catch (Throwable) { exit(1); }
' 2>/dev/null; do
    tries=$((tries + 1))
    if [ "$tries" -ge 60 ]; then
        echo "HorecaPOS: de database antwoordt niet." >&2
        exit 1
    fi
    sleep 2
done

if [ "${HORECAPOS_MIGRATE:-0}" = "1" ]; then
    php /app/scripts/migrate.php up --force
fi

exec "$@"
