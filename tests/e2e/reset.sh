#!/bin/sh
# Lokale browsertests: maakt de database horecapos_e2e opnieuw (NOOIT tegen productie gebruiken).
# Vereist: .env met DB_DATABASE=horecapos_e2e, mariadb-root via socket, E2E_PASSWORD gezet.
set -e
cd "$(dirname "$0")/../.."
grep -q '^DB_DATABASE=horecapos_e2e$' .env || { echo ".env wijst niet naar horecapos_e2e: gestopt."; exit 1; }
mariadb -uroot -e "DROP DATABASE IF EXISTS horecapos_e2e; CREATE DATABASE horecapos_e2e CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
echo ja | php scripts/migrate.php up >/dev/null
php tests/e2e/seed.php | mariadb -uroot horecapos_e2e
