-- Sprint 14: tafels splitsen en een naam per rekening (S8–S10), bestellen via QR (S1–S7).

-- S8/S9: een tafel in delen (A–D), elk een eigen open bestelling; een naam per rekening.
ALTER TABLE POS_orders
    ADD COLUMN table_part CHAR(1) NOT NULL DEFAULT 'A' COMMENT 'Deel van de tafel (A–D) bij een gesplitste tafel' AFTER table_id,
    ADD COLUMN label VARCHAR(30) NULL COMMENT 'Naam van de rekening (bv. Jan); na 30 dagen gewist' AFTER note,
    ADD CONSTRAINT chk_pos_orders_table_part CHECK (table_part IN ('A', 'B', 'C', 'D'));

-- Max. 1 open bestelling per tafel en deel (vroeger: per tafel).
ALTER TABLE POS_orders
    ADD UNIQUE KEY uq_pos_orders_open_table_part (open_table_id, table_part),
    DROP INDEX uq_pos_orders_open_table;

-- S9: langere vaste tafelnaam.
ALTER TABLE POS_tables MODIFY name VARCHAR(40) NOT NULL;

-- S1: QR-code per tafel (code als SHA-256 om op te zoeken, versleuteld om opnieuw af te drukken).
ALTER TABLE POS_tables
    ADD COLUMN qr_token_hash      CHAR(64)     NULL COMMENT 'SHA-256 van de QR-code',
    ADD COLUMN qr_token_encrypted VARCHAR(255) NULL COMMENT 'QR-code, versleuteld met de app-sleutel',
    ADD COLUMN qr_enabled         TINYINT(1)   NOT NULL DEFAULT 1 COMMENT '0 = aan deze tafel niet via QR bestellen',
    ADD UNIQUE KEY uq_pos_tables_qr_token (qr_token_hash);

-- S3/S5: instellingen per vestiging.
ALTER TABLE POS_locations
    ADD COLUMN qr_ordering_enabled      TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Bestellen via QR aan',
    ADD COLUMN qr_requires_confirmation TINYINT(1)   NOT NULL DEFAULT 1 COMMENT '1 = personeel bevestigt elke QR-bestelling',
    ADD COLUMN qr_only_when_open        TINYINT(1)   NOT NULL DEFAULT 1 COMMENT '1 = alleen zolang er een kassalade open is',
    ADD COLUMN qr_max_amount_cents      INT UNSIGNED NOT NULL DEFAULT 15000 COMMENT 'Maximumbedrag per QR-bestelling',
    ADD CONSTRAINT chk_pos_locations_qr_max CHECK (qr_max_amount_cents BETWEEN 100 AND 100000);

-- S2: product op het QR-menu (drankkaarten en lidgeld nooit, ook niet met 1).
ALTER TABLE POS_products
    ADD COLUMN on_qr_menu TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Zichtbaar op het QR-menu voor gasten';

-- S7: de QR-bestelling van een gast.
CREATE TABLE POS_guest_orders (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_id         CHAR(22)        NOT NULL COMMENT 'Willekeurige id voor de statuspagina van de gast',
    organization_id   BIGINT UNSIGNED NOT NULL,
    location_id       BIGINT UNSIGNED NOT NULL,
    table_id          BIGINT UNSIGNED NOT NULL,
    status            VARCHAR(12)     NOT NULL DEFAULT 'pending',
    note              VARCHAR(200)    NULL,
    total_cents       INT UNSIGNED    NOT NULL,
    reject_reason     VARCHAR(120)    NULL,
    order_id          BIGINT UNSIGNED NULL COMMENT 'Bestelling waarop de regels kwamen',
    batch_id          BIGINT UNSIGNED NULL COMMENT 'Verzending naar keuken en bar (status klaar voor de gast)',
    handled_by_user_id   BIGINT UNSIGNED NULL,
    handled_by_device_id BIGINT UNSIGNED NULL,
    ip_prefix         VARCHAR(45)     NULL COMMENT 'Ingekort IP-adres (misbruik); na 30 dagen gewist',
    created_at        DATETIME(3)     NOT NULL,
    handled_at        DATETIME(3)     NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_guest_orders_public (public_id),
    UNIQUE KEY uq_pos_guest_orders_org_id (organization_id, id),
    KEY ix_pos_guest_orders_pending (organization_id, location_id, status, created_at),
    KEY ix_pos_guest_orders_table (organization_id, table_id, created_at),
    CONSTRAINT fk_pos_guest_orders_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_guest_orders_table FOREIGN KEY (organization_id, table_id)
        REFERENCES POS_tables (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_guest_orders_order FOREIGN KEY (organization_id, order_id)
        REFERENCES POS_orders (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_guest_orders_batch FOREIGN KEY (organization_id, batch_id)
        REFERENCES POS_order_batches (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_guest_orders_user FOREIGN KEY (organization_id, handled_by_user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_guest_orders_status CHECK (status IN ('pending', 'accepted', 'rejected', 'expired'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_guest_order_lines (
    id               BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    organization_id  BIGINT UNSIGNED  NOT NULL,
    guest_order_id   BIGINT UNSIGNED  NOT NULL,
    variant_id       BIGINT UNSIGNED  NOT NULL,
    product_name     VARCHAR(120)     NOT NULL,
    variant_name     VARCHAR(60)      NULL,
    quantity         TINYINT UNSIGNED NOT NULL,
    unit_price_cents INT UNSIGNED     NOT NULL COMMENT 'Prijs op het QR-menu op het moment van bestellen',
    note             VARCHAR(120)     NULL,
    PRIMARY KEY (id),
    KEY ix_pos_guest_order_lines_order (organization_id, guest_order_id),
    CONSTRAINT fk_pos_guest_order_lines_order FOREIGN KEY (organization_id, guest_order_id)
        REFERENCES POS_guest_orders (organization_id, id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_guest_order_lines_variant FOREIGN KEY (organization_id, variant_id)
        REFERENCES POS_product_variants (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_guest_order_lines_qty CHECK (quantity BETWEEN 1 AND 20)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- S6: de module QR-bestellen in het abonnement (€ 10/maand bovenop het abonnement).
ALTER TABLE POS_subscriptions
    ADD COLUMN module_qr               TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Module QR-bestellen genomen (betalend)',
    ADD COLUMN module_qr_until         DATETIME(3)  NULL COMMENT 'Na opzeggen van de module: bruikbaar tot',
    ADD COLUMN module_qr_price_cents   INT UNSIGNED NOT NULL DEFAULT 1000 COMMENT 'Prijs per maand',
    ADD COLUMN module_qr_complimentary TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Module gratis (platformbeheer)';

-- Gratis verenigingen (Café De Hoek) krijgen ook de module gratis (beslissing uitbater).
UPDATE POS_subscriptions SET module_qr_complimentary = 1 WHERE complimentary = 1;
