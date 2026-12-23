#!/bin/sh
# Maakt .env voor een Docker-installatie van HorecaPOS, met willekeurige geheimen die alleen op deze
# server bestaan. Toont geen geheimen op het scherm. Overschrijft nooit een bestaande .env.
#
#   docker/init-env.sh prod pos.voorbeeld.be
#   docker/init-env.sh test test.pos.voorbeeld.be
#
# Optioneel: NPM_NETWORK=naam docker/init-env.sh ...   (anders zoekt het script het NPM-netwerk zelf)
set -eu

cd "$(dirname "$0")/.."
KIND=${1:-}
DOMAIN=${2:-}
case "$KIND" in
    prod) APP_ENV=production ;;
    test) APP_ENV=staging ;;
    *) echo "Gebruik: docker/init-env.sh prod|test DOMEIN" >&2; exit 2 ;;
esac
if [ -z "$DOMAIN" ] || ! printf '%s' "$DOMAIN" | grep -Eq '^[A-Za-z0-9.-]+$'; then
    echo "Geef een geldige domeinnaam, bv. pos.voorbeeld.be" >&2
    exit 2
fi
if [ -e .env ]; then
    echo ".env bestaat al; er is niets gewijzigd. (Verwijder het eerst zelf als je echt opnieuw wilt beginnen.)" >&2
    exit 1
fi
command -v openssl >/dev/null || { echo "openssl ontbreekt (apt install openssl)." >&2; exit 1; }

hex() { openssl rand -hex "$1"; }
APP_KEY="base64:$(openssl rand -base64 32)"

NET=${NPM_NETWORK:-}
if [ -z "$NET" ] && command -v docker >/dev/null; then
    # Het netwerk waarin een container met "nginx-proxy-manager" of "npm" in de image zit.
    for c in $(docker ps --format '{{.ID}} {{.Image}}' 2>/dev/null | awk 'tolower($2) ~ /nginx-proxy-manager|jc21\/nginx/ {print $1}'); do
        NET=$(docker inspect -f '{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}' "$c" | awk '{print $1}')
        [ -n "$NET" ] && break
    done
fi
TRUSTED=""
if [ -n "$NET" ] && command -v docker >/dev/null; then
    TRUSTED=$(docker network inspect -f '{{range .IPAM.Config}}{{.Subnet}},{{end}}' "$NET" 2>/dev/null | sed 's/,$//')
fi
if [ -z "$NET" ]; then
    NET=npm_default
    echo "Let op: geen Nginx Proxy Manager gevonden. NPM_NETWORK staat op 'npm_default'; pas aan in .env." >&2
fi
if [ -z "$TRUSTED" ]; then
    TRUSTED="172.16.0.0/12"
    echo "Let op: subnet van het NPM-netwerk onbekend; APP_TRUSTED_PROXIES staat op 172.16.0.0/12. Controleer in .env." >&2
fi

umask 077
sed -e "s|@PROJECT@|horecapos-$KIND|" \
    -e "s|@NPM_NETWORK@|$NET|" \
    -e "s|@APP_ENV@|$APP_ENV|" \
    -e "s|@DOMAIN@|$DOMAIN|" \
    -e "s|@APP_KEY@|$APP_KEY|" \
    -e "s|@TRUSTED@|$TRUSTED|" \
    -e "s|@SETUP_TOKEN@|$(hex 32)|" \
    -e "s|@PLATFORM_TOKEN@|$(hex 32)|" \
    -e "s|@DB_PASSWORD@|$(hex 24)|" \
    -e "s|@DB_ROOT_PASSWORD@|$(hex 24)|" \
    .env.docker.example > .env
if [ "$KIND" = test ]; then
    sed -i -e 's|^MAIL_ALLOWLIST=.*|MAIL_ALLOWLIST=|' .env
fi
chmod 600 .env
mkdir -p backups && chmod 700 backups

echo ".env gemaakt voor $KIND ($APP_ENV) op https://$DOMAIN"
echo "  project: horecapos-$KIND, NPM-netwerk: $NET, vertrouwde proxy: $TRUSTED"
echo "Vul nog zelf in (nano .env): MAIL_FROM_ADDRESS, MAIL_SMTP_HOST/PORT/USERNAME/PASSWORD$( [ "$KIND" = test ] && echo ', MAIL_ALLOWLIST')."
echo "Bewaar APP_KEY ook in je wachtwoordmanager: grep ^APP_KEY= .env"
