-- Sprint 23: waarborgen (leeggoed en herbruikbare bekers) en leeggoed bij de drankenhandel.
--
-- Een waarborgartikel is een product met is_deposit = 1 (zoals de drankkaart een product met
-- is_token_card is). Verkoop = een gewone bestel- en ticketregel met is_deposit = 1: geld dat
-- binnenkomt maar geen omzet is. Een variant kan een waarborg meebrengen (deposit_variant_id ×
-- deposit_qty); de kassa en het QR-menu zetten die regel dan mee op de rekening.
--
-- Teruggave en afboeken staan in POS_deposit_returns (kop) en POS_deposit_return_lines (per
-- artikel), nooit als negatieve ticketregel (tickets blijven >= 0):
--   kind = return     de gast krijgt zijn waarborg terug: cash uit de lade (ladebeweging
--                     deposit_return) en/of vakjes op het saldo van een lid;
--   kind = write_off  een manager boekt niet-teruggebrachte waarborgen af: pas dan inkomsten.
--
-- Leeggoed bij de drankenhandel: leveranciers en bewegingen (vol ontvangen = waarborg betaald,
-- leeg terug = waarborg terug) met aantal en bedrag per stuk. Geen geld in de kassa.

ALTER TABLE POS_products
    ADD COLUMN is_deposit TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = waarborgartikel (geen omzet)';

ALTER TABLE POS_product_variants
    ADD COLUMN deposit_variant_id BIGINT UNSIGNED  NULL COMMENT 'Waarborg die bij elke verkoop meekomt',
    ADD COLUMN deposit_qty        SMALLINT UNSIGNED NULL COMMENT 'Aantal waarborgen per stuk',
    ADD CONSTRAINT fk_pos_product_variants_deposit FOREIGN KEY (organization_id, deposit_variant_id)
        REFERENCES POS_product_variants (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT chk_pos_product_variants_deposit CHECK (
        (deposit_variant_id IS NULL AND deposit_qty IS NULL)
        OR (deposit_variant_id IS NOT NULL AND deposit_qty BETWEEN 1 AND 100));

ALTER TABLE POS_order_lines
    ADD COLUMN is_deposit TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = waarborg (geen omzet)';

ALTER TABLE POS_daily_sales
    ADD COLUMN deposit_cents BIGINT NOT NULL DEFAULT 0 COMMENT 'Ontvangen waarborgen (geen omzet)' AFTER prepaid_cents;

-- Teruggave van een waarborg gaat cash uit de lade.
ALTER TABLE POS_cash_movements
    DROP CONSTRAINT chk_pos_cash_movements_type,
    DROP CONSTRAINT chk_pos_cash_movements_sign;
ALTER TABLE POS_cash_movements
    ADD CONSTRAINT chk_pos_cash_movements_type CHECK (type IN ('opening_float', 'sale', 'refund', 'paid_in', 'paid_out', 'no_sale', 'deposit_return')),
    ADD CONSTRAINT chk_pos_cash_movements_sign CHECK (
        (type IN ('opening_float', 'sale', 'paid_in') AND amount_cents >= 0)
        OR (type IN ('refund', 'paid_out', 'deposit_return') AND amount_cents <= 0)
        OR (type = 'no_sale' AND amount_cents = 0));

-- Teruggave op het saldo van een lid (vakjes).
ALTER TABLE POS_member_token_movements
    DROP CONSTRAINT chk_pos_member_token_movements_kind;
ALTER TABLE POS_member_token_movements
    ADD CONSTRAINT chk_pos_member_token_movements_kind CHECK (kind IN ('topup', 'payment', 'refund', 'correction', 'deposit'));

CREATE TABLE POS_deposit_returns (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid             BINARY(16)      NOT NULL COMMENT 'Nummer van het toestel (tweede poging = zelfde teruggave)',
    organization_id  BIGINT UNSIGNED NOT NULL,
    location_id      BIGINT UNSIGNED NOT NULL,
    business_date    DATE            NOT NULL,
    kind             VARCHAR(10)     NOT NULL COMMENT 'return of write_off',
    amount_cents     BIGINT          NOT NULL COMMENT 'Totale waarde van de teruggenomen of afgeboekte waarborgen',
    cash_cents       BIGINT          NOT NULL DEFAULT 0 COMMENT 'Cash uit de lade',
    member_id        BIGINT UNSIGNED NULL COMMENT 'Lid dat vakjes kreeg',
    tokens           INT             NULL COMMENT 'Vakjes op het saldo van het lid',
    token_cents      BIGINT          NOT NULL DEFAULT 0 COMMENT 'Waarde van die vakjes',
    cash_movement_id BIGINT UNSIGNED NULL,
    event_id         BIGINT UNSIGNED NULL,
    user_id          BIGINT UNSIGNED NOT NULL,
    device_id        BIGINT UNSIGNED NULL,
    reason           VARCHAR(200)    NULL,
    offline_ref      VARCHAR(20)     NULL COMMENT 'Sprint 21A: zonder internet geregistreerd',
    occurred_at      DATETIME(3)     NOT NULL COMMENT 'Wanneer het echt gebeurde',
    created_at       DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_deposit_returns_uuid (uuid),
    UNIQUE KEY uq_pos_deposit_returns_org_id (organization_id, id),
    KEY ix_pos_deposit_returns_day (organization_id, location_id, business_date),
    KEY ix_pos_deposit_returns_event (organization_id, event_id),
    CONSTRAINT fk_pos_deposit_returns_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_deposit_returns_member FOREIGN KEY (organization_id, member_id)
        REFERENCES POS_members (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_deposit_returns_user FOREIGN KEY (organization_id, user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_deposit_returns_kind CHECK (kind IN ('return', 'write_off')),
    CONSTRAINT chk_pos_deposit_returns_amounts CHECK (amount_cents > 0 AND cash_cents >= 0 AND token_cents >= 0
        AND (kind = 'write_off' OR cash_cents + token_cents = amount_cents)
        AND (kind = 'return' OR (cash_cents = 0 AND token_cents = 0))),
    CONSTRAINT chk_pos_deposit_returns_member CHECK ((member_id IS NULL) = (tokens IS NULL) AND (tokens IS NULL OR tokens > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_deposit_return_lines (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    return_id       BIGINT UNSIGNED NOT NULL,
    variant_id      BIGINT UNSIGNED NOT NULL,
    product_name    VARCHAR(100)    NOT NULL COMMENT 'Momentopname',
    quantity        INT             NOT NULL,
    unit_cents      BIGINT          NOT NULL,
    amount_cents    BIGINT          NOT NULL,
    PRIMARY KEY (id),
    KEY ix_pos_deposit_return_lines_return (organization_id, return_id),
    KEY ix_pos_deposit_return_lines_variant (organization_id, variant_id),
    CONSTRAINT fk_pos_deposit_return_lines_return FOREIGN KEY (organization_id, return_id)
        REFERENCES POS_deposit_returns (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_deposit_return_lines_variant FOREIGN KEY (organization_id, variant_id)
        REFERENCES POS_product_variants (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_deposit_return_lines_amounts CHECK (quantity BETWEEN 1 AND 100000 AND unit_cents >= 0 AND amount_cents = unit_cents * quantity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_suppliers (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    name            VARCHAR(100)    NOT NULL,
    note            VARCHAR(200)    NULL,
    is_active       TINYINT(1)      NOT NULL DEFAULT 1,
    created_at      DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_suppliers_org_id (organization_id, id),
    UNIQUE KEY uq_pos_suppliers_name (organization_id, name),
    CONSTRAINT fk_pos_suppliers_org FOREIGN KEY (organization_id)
        REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_supplier_empties (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    location_id     BIGINT UNSIGNED NOT NULL,
    supplier_id     BIGINT UNSIGNED NOT NULL,
    variant_id      BIGINT UNSIGNED NOT NULL COMMENT 'Waarborgartikel (bak, vat, fles)',
    direction       VARCHAR(8)      NOT NULL COMMENT 'in = vol ontvangen (waarborg betaald), out = leeg terug (waarborg terug)',
    quantity        INT             NOT NULL,
    unit_cents      BIGINT          NOT NULL COMMENT 'Waarborg per stuk bij deze leverancier',
    amount_cents    BIGINT          NOT NULL,
    moved_on        DATE            NOT NULL,
    reference       VARCHAR(60)     NULL COMMENT 'Bv. nummer van de leveringsbon',
    user_id         BIGINT UNSIGNED NOT NULL,
    created_at      DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    KEY ix_pos_supplier_empties_supplier (organization_id, supplier_id, moved_on),
    KEY ix_pos_supplier_empties_location (organization_id, location_id, moved_on),
    CONSTRAINT fk_pos_supplier_empties_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_supplier_empties_supplier FOREIGN KEY (organization_id, supplier_id)
        REFERENCES POS_suppliers (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_supplier_empties_variant FOREIGN KEY (organization_id, variant_id)
        REFERENCES POS_product_variants (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_supplier_empties_user FOREIGN KEY (organization_id, user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_supplier_empties_direction CHECK (direction IN ('in', 'out')),
    CONSTRAINT chk_pos_supplier_empties_amounts CHECK (quantity BETWEEN 1 AND 100000 AND unit_cents >= 0 AND amount_cents = unit_cents * quantity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sprint 21A: een teruggave zonder internet wordt later doorgestuurd zoals een verkoop.
ALTER TABLE POS_offline_issues
    DROP CONSTRAINT chk_pos_offline_issues_type;
ALTER TABLE POS_offline_issues
    ADD CONSTRAINT chk_pos_offline_issues_type CHECK (op_type IN ('send', 'pay', 'deposit'));
