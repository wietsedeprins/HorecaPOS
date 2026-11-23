-- Sprint 8: voorraad voor alle producten (I10, aangepast door de uitbater), rapporten en activiteit.
-- Hoeveelheden in duizendsten (1000 = 1 stuk/fles), zodat een glas wijn 0,2 fles kan zijn zonder
-- afrondingsfouten (I12).

-- Per variant: hoeveel van het product één stuk verbruikt (1000 = 1; glas wijn = 200).
ALTER TABLE POS_product_variants
    ADD COLUMN stock_factor_milli INT UNSIGNED NOT NULL DEFAULT 1000 COMMENT 'Verbruik per stuk, in duizendsten van het product',
    ADD CONSTRAINT chk_pos_product_variants_stock_factor CHECK (stock_factor_milli BETWEEN 1 AND 1000000);

-- Stand per vestiging en product (som van de bewegingen, bijgewerkt in dezelfde transactie).
CREATE TABLE POS_stock_items (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id  BIGINT UNSIGNED NOT NULL,
    location_id      BIGINT UNSIGNED NOT NULL,
    product_id       BIGINT UNSIGNED NOT NULL,
    unit             VARCHAR(16)     NOT NULL DEFAULT 'stuk',
    on_hand_milli    BIGINT          NOT NULL DEFAULT 0 COMMENT 'Mag negatief zijn (nog niet geteld)',
    min_milli        BIGINT          NULL COMMENT 'Melding onder dit niveau; NULL = geen melding',
    auto_soldout     TINYINT(1)      NOT NULL DEFAULT 0 COMMENT 'Bij 0 of minder automatisch uitverkocht (I13)',
    last_counted_at  DATETIME(3)     NULL,
    updated_at       DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_stock_items_org_id (organization_id, id),
    UNIQUE KEY uq_pos_stock_items_product (location_id, product_id),
    CONSTRAINT fk_pos_stock_items_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_stock_items_product FOREIGN KEY (organization_id, product_id)
        REFERENCES POS_products (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_stock_items_min CHECK (min_milli IS NULL OR min_milli >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bewegingen, append-only: verkoop (bij versturen), annulering, levering, telling, correctie.
CREATE TABLE POS_stock_movements (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id  BIGINT UNSIGNED NOT NULL,
    location_id      BIGINT UNSIGNED NOT NULL,
    product_id       BIGINT UNSIGNED NOT NULL,
    type             VARCHAR(12)     NOT NULL,
    quantity_milli   BIGINT          NOT NULL COMMENT 'Positief = erbij, negatief = eraf',
    on_hand_after_milli BIGINT       NOT NULL,
    order_line_id    BIGINT UNSIGNED NULL,
    reason           VARCHAR(120)    NULL,
    user_id          BIGINT UNSIGNED NULL,
    device_id        BIGINT UNSIGNED NULL,
    created_at       DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    KEY ix_pos_stock_movements_product (location_id, product_id, id),
    KEY ix_pos_stock_movements_line (organization_id, order_line_id),
    KEY ix_pos_stock_movements_time (location_id, created_at),
    CONSTRAINT fk_pos_stock_movements_product FOREIGN KEY (organization_id, product_id)
        REFERENCES POS_products (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_stock_movements_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_stock_movements_type CHECK (type IN ('sale', 'void', 'delivery', 'count', 'correction'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Activiteit (E) en rapporten per periode: zoeken op tijd.
ALTER TABLE POS_order_events ADD KEY ix_pos_order_events_time (location_id, created_at);
ALTER TABLE POS_tickets ADD KEY ix_pos_tickets_issued (location_id, issued_at);

INSERT IGNORE INTO POS_role_permissions (role_id, permission)
    SELECT id, 'stock.manage' FROM POS_roles WHERE code IN ('owner', 'manager');
