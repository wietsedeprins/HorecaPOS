#!/usr/bin/env bash
# HorecaPOS kiosk op een Raspberry Pi 5 (Sprint 25).
#
# De Pi start na het opstarten meteen schermvullend de kioskpagina, zonder bureaublad, zonder
# adresbalk en zonder dat iemand kan aanmelden. Ontwerp: Raspberry Pi OS Lite (Bookworm, 64-bit),
# 27" aanraakscherm (USB-touch) staand, 1080 × 1920. Getest is dit script NIET op echte hardware:
# volg de controlelijst in docs/KIOSK.md.
#
# Gebruik (op de Pi, als gewone beheerder met sudo):
#   sudo bash kiosk-pi-setup.sh https://pos.example.be [draaiing]
#     draaiing: 0 (liggend scherm), 90 (standaard: staand, rechtsom), 180 of 270
# Daarna opnieuw opstarten; op het scherm verschijnt "Deze kiosk is niet gekoppeld" → Koppelen →
# de code uit Beheer → Toestellen (type Kiosk). De koppeling blijft bewaard op de Pi.
#
# Wat dit script doet (en niets meer):
#   1. cage (een minimale Wayland-omgeving voor één app), Chromium en wlr-randr installeren;
#   2. een eigen gebruiker "kiosk" zonder wachtwoord (kan niet via het netwerk aanmelden);
#   3. automatisch aanmelden van "kiosk" op het scherm (tty1) en daar Chromium in kioskmodus starten;
#   4. elke nacht om 05:00 opnieuw opstarten (geheugen vrij, updates van de pagina).
# Het vraagt of bewaart geen wachtwoorden of sleutels.
set -euo pipefail

if [ "$(id -u)" -ne 0 ]; then
    echo "Start dit script met sudo: sudo bash kiosk-pi-setup.sh https://pos.example.be" >&2
    exit 1
fi
URL="${1:-}"
ROTATE="${2:-90}"
if ! printf '%s' "$URL" | grep -Eq '^https://[A-Za-z0-9.-]+(:[0-9]+)?(/[A-Za-z0-9._/-]*)?$'; then
    echo "Geef het adres van HorecaPOS (https://…), bv.: sudo bash kiosk-pi-setup.sh https://pos.example.be" >&2
    exit 1
fi
case "$ROTATE" in 0) TRANSFORM=normal ;; 90|180|270) TRANSFORM="$ROTATE" ;; *) echo "Draaiing: 0, 90, 180 of 270." >&2; exit 1 ;; esac
KIOSK_URL="${URL%/}/kiosk"

echo "1/4 cage, Chromium en wlr-randr installeren"
apt-get update -qq
BROWSER_PKG=chromium-browser
apt-cache show chromium-browser >/dev/null 2>&1 || BROWSER_PKG=chromium
DEBIAN_FRONTEND=noninteractive apt-get install -y -qq cage "$BROWSER_PKG" wlr-randr fonts-noto-color-emoji ca-certificates >/dev/null
BROWSER="$(command -v chromium-browser || command -v chromium)"

echo "2/4 Gebruiker kiosk"
if ! id kiosk >/dev/null 2>&1; then
    useradd --create-home --shell /bin/bash kiosk
    passwd --lock kiosk >/dev/null
fi
usermod -aG video,input,render kiosk

echo "3/4 Automatisch starten op het scherm"
install -d -m 0755 /etc/systemd/system/getty@tty1.service.d
cat > /etc/systemd/system/getty@tty1.service.d/autologin.conf <<'UNIT'
[Service]
ExecStart=
ExecStart=-/sbin/agetty --autologin kiosk --noclear %I $TERM
UNIT
cat > /home/kiosk/kiosk-start.sh <<SH
#!/bin/sh
# Gestart door cage. Scherm draaien en Chromium schermvullend; na een crash opnieuw.
OUT=\$(wlr-randr | awk '/^[A-Z]/{print \$1; exit}')
[ -n "\$OUT" ] && wlr-randr --output "\$OUT" --transform $TRANSFORM || true
while true; do
    "$BROWSER" --kiosk --noerrdialogs --disable-infobars --disable-session-crashed-bubble --no-first-run \\
        --overscroll-history-navigation=0 --disable-pinch --disable-features=Translate,TouchpadOverscrollHistoryNavigation \\
        --check-for-update-interval=31536000 --password-store=basic --ozone-platform=wayland \\
        --user-data-dir=/home/kiosk/.config/horecapos-kiosk "$KIOSK_URL"
    sleep 3
done
SH
cat > /home/kiosk/.bash_profile <<'SH'
# Alleen op het scherm (tty1), niet via ssh.
if [ "$(tty)" = "/dev/tty1" ]; then
    exec cage -d -- /home/kiosk/kiosk-start.sh
fi
SH
chown kiosk:kiosk /home/kiosk/kiosk-start.sh /home/kiosk/.bash_profile
chmod 0755 /home/kiosk/kiosk-start.sh

echo "4/4 Elke nacht om 05:00 opnieuw opstarten"
cat > /etc/cron.d/horecapos-kiosk <<'CRON'
0 5 * * * root /sbin/shutdown -r now
CRON
systemctl daemon-reload

echo
echo "Klaar. Start de Pi opnieuw op:  sudo reboot"
echo "Op het scherm: Koppelen → code uit Beheer → Toestellen (type Kiosk)."
echo "Scherm verkeerd gedraaid? Opnieuw met een andere draaiing, bv.: sudo bash kiosk-pi-setup.sh $URL 270"
