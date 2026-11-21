#!/usr/bin/env bash
# Bouwt een uploadklare map in build/release/ (zonder dev-afhankelijkheden, tests en .git).
# Gebruik: bash scripts/build-release.sh
# Deze script voert GEEN deployment uit; uploaden gebeurt handmatig (SFTP) volgens DEPLOYMENT.md.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="$ROOT/build/release"

rm -rf "$OUT"
mkdir -p "$OUT"

# Alleen getrackte bestanden exporteren (geen lokale .env, logs of caches).
git -C "$ROOT" archive --format=tar HEAD | tar -x -C "$OUT"

rm -rf "$OUT/tests" "$OUT/phpunit.xml.dist" "$OUT/.gitignore" "$OUT/.gitattributes" "$OUT/.github"

( cd "$OUT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress --classmap-authoritative )

# Niet-runtime-bestanden uit vendor/ (git-historiek bij installatie uit broncode, tests, voorbeelden,
# documentatie): kleiner uploadpakket. De autoloader gebruikt alleen de klassenkaart (src/).
find "$OUT/vendor" -mindepth 3 -maxdepth 3 -type d \( -name .git -o -name .github -o -name .phan -o -name tests -o -name examples -o -name docs \) -prune -exec rm -rf {} +
( cd "$OUT" && php scripts/publish-assets.php )

mkdir -p "$OUT/storage/logs" "$OUT/storage/cache" "$OUT/storage/sessions"

echo "Release klaar in: $OUT"
echo "Vergeet niet: .env aanmaken op de server (NIET uploaden vanaf je computer met lokale waarden)."
