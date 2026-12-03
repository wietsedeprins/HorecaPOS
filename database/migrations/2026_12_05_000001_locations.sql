-- Sprint 17: meerdere vestigingen per organisatie, met een toeslag per extra vestiging.
-- De eerste vestiging zit in het abonnement; elke extra actieve vestiging kost een toeslag per
-- maand (vanaf de volgende betaling, zonder pro rata). De QR-module wordt per vestiging met
-- QR-bestellen aangerekend.

ALTER TABLE POS_subscriptions
    ADD COLUMN location_price_cents    INT UNSIGNED      NOT NULL DEFAULT 1000 COMMENT 'Toeslag per extra actieve vestiging per maand, incl. btw',
    ADD COLUMN locations_complimentary TINYINT(1)        NOT NULL DEFAULT 0 COMMENT '1 = extra vestigingen gratis (platformbeheer)',
    ADD COLUMN max_locations           SMALLINT UNSIGNED NULL COMMENT 'Hoogstens zoveel actieve vestigingen; NULL = standaard (MAX_LOCATIONS, 10)';

ALTER TABLE POS_locations
    ADD COLUMN closed_at DATETIME(3) NULL COMMENT 'Gesloten: alleen nog lezen (rapporten, journaal); niet meer aangerekend' AFTER status;
