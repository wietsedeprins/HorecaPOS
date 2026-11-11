# ADR 0002 — Hostingprofiel one.com Beginner

- Status: aanvaard
- Datum: 2026-11-11

## Context

Het productiepakket is vastgesteld: one.com **Beginner**, PHP 8.5, MariaDB 10.11.19 met
**één** database, **geen SSH**, **geen cron**, document root instelbaar, `.htaccess` volledig,
**4 gelijktijdige PHP-processen** (enige website in het pakket), `memory_limit` 128 MB,
`max_execution_time` 30 s, uitgaande verbindingen toegestaan, 25 GB opslag, HTTPS,
dagelijkse back-ups met 7 dagen bewaring, datacenter EU.
Domein: `pos.omewiet.be`.

## Beslissingen

1. Minimum PHP 8.3 (Composer-platform 8.3); testen op 8.3 en 8.5.
2. Document root `pos.omewiet.be` → `public/` (opstelling A); root-`.htaccess` blijft als tweede linie.
3. Releases worden lokaal gebouwd inclusief `vendor/` en via SFTP geüpload.
4. Productiemigraties uitsluitend via phpMyAdmin met het gegenereerde script; geen
   webgebaseerde migratierunner.
5. De one.com-database is alleen productie; alle tests en proefmigraties lokaal.
6. Realtime uitsluitend via korte polling; **long polling en SSE zijn uitgesloten**.
7. API-requests < 100 ms; sessies direct sluiten na lezen; clients herproberen met backoff.
8. Periodieke taken opportunistisch (met lock) of als gebruikersactie; logopruiming als eerste
   voorbeeld geïmplementeerd.
9. Rapporten en exports worden gestreamd of gepagineerd (128 MB, 30 s).
10. Eigen back-ups en archivering buiten one.com, omdat hun back-ups maar 7 dagen bewaard
    worden en de fiscale bewaarplicht jaren beslaat.

## Gevolgen

- + Geen extra kosten; eenvoudige deployment.
- − Beperkte gelijktijdigheid: het aantal toestellen en de drukte moeten vóór ingebruikname
  getest worden. Upgradepad: groter one.com-pakket of VPS; de code bevat geen
  hostingspecifieke afhankelijkheden.
- − Geen staging op de hosting; geen SSH voor diagnose (logs via SFTP).
