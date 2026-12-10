-- Sprint 21A: kassa zonder internet.
-- POS_tickets: een ticket dat zonder internet werd afgerekend en later doorgestuurd:
--   offline_ref    het voorlopige nummer dat het toestel afdrukte (bv. T2-0007);
--   sold_at        wanneer het echt gebeurde (issued_at = wanneer de server het boekte);
--   offline_flags  markeringen (bv. price_changed,no_drawer) die een manager moet nakijken.
-- POS_offline_issues: één rij per doorgestuurde handeling met een markering ("flagged") of die niet
-- geboekt kon worden ("rejected", met het pakket zodat niets verloren gaat). Een manager zet ze op
-- "nagekeken" in Beheer → Cijfers → Offline verkopen.

ALTER TABLE POS_tickets
    ADD COLUMN offline_ref   VARCHAR(20)  NULL COMMENT 'Voorlopig nummer van het toestel (offline verkocht)',
    ADD COLUMN sold_at       DATETIME(3)  NULL COMMENT 'Echt tijdstip van een offline verkoop',
    ADD COLUMN offline_flags VARCHAR(255) NULL COMMENT 'Markeringen van de offline verkoop, komma-gescheiden',
    ADD KEY ix_pos_tickets_offline (organization_id, offline_ref);

CREATE TABLE POS_offline_issues (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id     BIGINT UNSIGNED NOT NULL,
    location_id         BIGINT UNSIGNED NOT NULL,
    device_id           BIGINT UNSIGNED NULL,
    op_uuid             BINARY(16)      NOT NULL COMMENT 'batch_uuid of ticket_uuid van de handeling',
    op_type             VARCHAR(8)      NOT NULL COMMENT 'send of pay',
    status              VARCHAR(8)      NOT NULL COMMENT 'flagged (geboekt) of rejected (niet geboekt)',
    flags               VARCHAR(255)    NOT NULL,
    details             LONGTEXT        NULL COMMENT 'JSON: wat er precies anders was',
    payload             LONGTEXT        NULL COMMENT 'JSON: het pakket van het toestel (alleen bij rejected)',
    offline_ref         VARCHAR(20)     NULL,
    ticket_id           BIGINT UNSIGNED NULL,
    order_id            BIGINT UNSIGNED NULL,
    user_id             BIGINT UNSIGNED NULL COMMENT 'Wie het op het toestel deed',
    amount_cents        BIGINT          NULL COMMENT 'Betaald bedrag (bij afrekenen)',
    occurred_at         DATETIME(3)     NOT NULL,
    created_at          DATETIME(3)     NOT NULL,
    resolved_at         DATETIME(3)     NULL,
    resolved_by_user_id BIGINT UNSIGNED NULL,
    resolution_note     VARCHAR(200)    NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_offline_issues_op (op_uuid),
    KEY ix_pos_offline_issues_open (organization_id, location_id, resolved_at, created_at),
    CONSTRAINT fk_pos_offline_issues_location FOREIGN KEY (organization_id, location_id) REFERENCES POS_locations (organization_id, id),
    CONSTRAINT chk_pos_offline_issues_type CHECK (op_type IN ('send', 'pay')),
    CONSTRAINT chk_pos_offline_issues_status CHECK (status IN ('flagged', 'rejected'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
