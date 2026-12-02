#!/usr/bin/env bash
# HorecaPOS print-bridge op een Raspberry Pi (Sprint 16).
#
# Voor bonprinters zonder "Server Direct Print": de Pi haalt de bonnen op bij HorecaPOS en stuurt
# ze naar de printer in het lokale netwerk. Getest ontwerp: Raspberry Pi OS Lite (Bookworm, 64-bit).
#
# Gebruik (op de Pi, in de map met dit script en print-bridge.php):
#   sudo bash pi-setup.sh
# Daarna eenmalig koppelen (code uit Beheer → Toestellen → toestel van type Print-bridge):
#   sudo -u horecapos php /opt/horecapos-bridge/print-bridge.php koppel https://pos.example.be ABCD-EFGH
#   sudo systemctl restart horecapos-bridge
#
# Wat dit script doet (en niets meer):
#   1. PHP (alleen de opdrachtregel) installeren met apt;
#   2. een eigen gebruiker "horecapos" zonder wachtwoord en zonder aanmelden;
#   3. print-bridge.php naar /opt/horecapos-bridge kopiëren (alleen leesbaar voor die gebruiker);
#   4. een systemd-dienst die bij het opstarten start en na een fout herstart.
# Het vraagt of bewaart geen wachtwoorden of sleutels: de koppeling gebeurt pas bij "koppel".
set -euo pipefail

if [ "$(id -u)" -ne 0 ]; then
    echo "Start dit script met sudo: sudo bash pi-setup.sh" >&2
    exit 1
fi
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
if [ ! -f "$HERE/print-bridge.php" ]; then
    echo "print-bridge.php niet gevonden naast dit script ($HERE)." >&2
    exit 1
fi

echo "1/4 PHP installeren"
apt-get update -qq
DEBIAN_FRONTEND=noninteractive apt-get install -y -qq php-cli ca-certificates >/dev/null
php -r 'exit(extension_loaded("openssl") ? 0 : 1);' || { echo "PHP zonder openssl: HTTPS werkt niet." >&2; exit 1; }

echo "2/4 Gebruiker horecapos"
if ! id horecapos >/dev/null 2>&1; then
    useradd --system --home-dir /opt/horecapos-bridge --shell /usr/sbin/nologin horecapos
fi

echo "3/4 Print-bridge naar /opt/horecapos-bridge"
install -d -o horecapos -g horecapos -m 0750 /opt/horecapos-bridge
install -o horecapos -g horecapos -m 0640 "$HERE/print-bridge.php" /opt/horecapos-bridge/print-bridge.php

echo "4/4 Dienst horecapos-bridge"
cat > /etc/systemd/system/horecapos-bridge.service <<'UNIT'
[Unit]
Description=HorecaPOS print-bridge
Wants=network-online.target
After=network-online.target

[Service]
Type=simple
User=horecapos
Group=horecapos
WorkingDirectory=/opt/horecapos-bridge
ExecStart=/usr/bin/php /opt/horecapos-bridge/print-bridge.php start
Restart=always
RestartSec=5
# Afscherming: alleen de eigen map is schrijfbaar.
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
ReadWritePaths=/opt/horecapos-bridge

[Install]
WantedBy=multi-user.target
UNIT
systemctl daemon-reload
systemctl enable horecapos-bridge >/dev/null

echo
echo "Klaar. Nog twee stappen:"
echo "  1. Koppelen (code uit Beheer → Toestellen → Print-bridge):"
echo "     sudo -u horecapos php /opt/horecapos-bridge/print-bridge.php koppel https://JOUW-ADRES ABCD-EFGH"
echo "  2. Starten:  sudo systemctl restart horecapos-bridge"
echo "Testen zonder server:  sudo -u horecapos php /opt/horecapos-bridge/print-bridge.php test 192.168.1.50"
echo "Logboek:               journalctl -u horecapos-bridge -f   (en /opt/horecapos-bridge/print-bridge.log)"
