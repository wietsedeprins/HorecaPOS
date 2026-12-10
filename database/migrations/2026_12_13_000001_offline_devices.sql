-- Sprint 21B: wat een toestel nog niet kon doorsturen.
-- Elke aanvraag van de kassa vermeldt hoeveel offline verkopen nog op het toestel wachten
-- (kop X-Offline-Pending). De dagafsluiting waarschuwt zolang een toestel er nog heeft.
--   offline_pending        aantal handelingen in de wachtrij van het toestel (0 = niets);
--   offline_pending_since  tijdstip van de oudste wachtende handeling (volgens het toestel).

ALTER TABLE POS_devices
    ADD COLUMN offline_pending       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Offline handelingen die nog op het toestel wachten',
    ADD COLUMN offline_pending_since DATETIME(3)  NULL COMMENT 'Oudste wachtende offline handeling';
