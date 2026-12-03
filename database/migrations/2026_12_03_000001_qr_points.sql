-- Sprint 15 (T1–T5): QR-bestellen zonder tafel ("QR-punten": toog, feesttent, evenement).

CREATE TABLE POS_qr_points (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id    BIGINT UNSIGNED NOT NULL,
    location_id        BIGINT UNSIGNED NOT NULL,
    name               VARCHAR(40)     NOT NULL,
    event_id           BIGINT UNSIGNED NULL COMMENT 'Alleen tijdens dit evenement',
    qr_token_hash      CHAR(64)        NULL COMMENT 'SHA-256 van de QR-code',
    qr_token_encrypted VARCHAR(255)    NULL COMMENT 'QR-code, versleuteld met de app-sleutel',
    is_active          TINYINT(1)      NOT NULL DEFAULT 1,
    created_at         DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_qr_points_org_id (organization_id, id),
    UNIQUE KEY uq_pos_qr_points_token (qr_token_hash),
    UNIQUE KEY uq_pos_qr_points_name (location_id, name),
    CONSTRAINT fk_pos_qr_points_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_qr_points_event FOREIGN KEY (organization_id, event_id)
        REFERENCES POS_events (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Een QR-bestelling hoort bij een tafel óf bij een QR-punt.
ALTER TABLE POS_guest_orders
    MODIFY table_id BIGINT UNSIGNED NULL,
    ADD COLUMN point_id   BIGINT UNSIGNED NULL AFTER table_id,
    ADD COLUMN guest_name VARCHAR(30)     NULL COMMENT 'Voornaam om af te roepen (QR-punt); na 30 dagen gewist' AFTER point_id,
    ADD KEY ix_pos_guest_orders_point (organization_id, point_id, created_at),
    ADD CONSTRAINT fk_pos_guest_orders_point FOREIGN KEY (organization_id, point_id)
        REFERENCES POS_qr_points (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT chk_pos_guest_orders_target CHECK ((table_id IS NULL) <> (point_id IS NULL));

-- Sprint 15 (deel B): demovereniging voor de startpagina ("Scan mij"). Geen gebruikers, geen
-- echte bestellingen: QR-bestellingen worden meteen bevestigd en daarna "klaar"; elke nacht gewist.
ALTER TABLE POS_organizations
    ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = demovereniging van de startpagina';
