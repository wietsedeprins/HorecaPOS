# ADR 0001 — Modulaire PHP-monoliet zonder full-stack framework (Sprint 0)

- Status: aanvaard; **herbevestigd bij de start van Sprint 1** (2026-11-11) na vaststelling van het
  hostingprofiel (ADR 0002): 4 PHP-processen, 128 MB, geen SSH/CLI op de server. Een full-stack
  framework levert daar vooral overhead en aannames (queues, CLI, cache) op die niet passen.
- Datum: 2026-11-11

## Context

Productie op one.com-gedeelde hosting (PHP + MariaDB, phpMyAdmin). Geen permanente processen,
geen Node.js-runtime, geen eigen WebSocket-server. Clients: tablets, kassa's, smartphones, KDS.

## Beslissing

- Eén PHP-applicatie (modulaire monoliet) met eigen, kleine kern: router, container, config,
  PDO-wrapper, foutafhandeling, logging, sessies, migrator.
- Composer voor autoloading en dev-tools; **geen runtime-afhankelijkheden**.
- Migraties als `.sql`-bestanden, uitvoerbaar via CLI én phpMyAdmin.
- Realtime via polling; printen via lokale bridge.

## Gevolgen

- + Kleine footprint, geen verborgen vereisten (queue, cache, CLI) op gedeelde hosting.
- + Volledig begrip van de beveiligingskritische kern.
- − Meer eigen code om te onderhouden (validatie, ORM-achtige hulpmiddelen ontbreken).
- Herzien als de eisen (bv. queues, uitgebreide validatie, i18n) zwaarder wegen dan de
  hostingbeperkingen, of als er naar een VPS gemigreerd wordt. Overstap naar Slim/Symfony-
  componenten blijft mogelijk omdat modules los staan van de kern.
