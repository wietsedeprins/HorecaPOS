# Browsertests (Playwright)

Alleen lokaal, tegen een aparte testdatabase `horecapos_e2e`. Nooit tegen productie.

1. `.env` met (zet dit bestand weer weg vóór PHPUnit: de API-tests mogen geen lokale `.env` zien) `DB_DATABASE=horecapos_e2e`, `APP_ENV=local`, `SESSION_SECURE=false`, `MAIL_DRIVER=log`.
2. `export E2E_PASSWORD=...` (zelf kiezen, minstens 12 tekens; wordt alleen lokaal gehasht).
3. `sh tests/e2e/reset.sh && php scripts/publish-assets.php`
4. `php -S 127.0.0.1:8080 -t public tests/e2e/router.php`
5. `node tests/e2e/s23-e2e.js`, daarna `s24-e2e.js` en `s25-e2e.js` (kiosk) (screenshots in `$E2E_SHOTS`, standaard `/tmp/horecapos-e2e-shots`).
