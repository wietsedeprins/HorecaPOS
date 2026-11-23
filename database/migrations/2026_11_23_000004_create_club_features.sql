-- Sprint 9: functies voor verenigingen (M2–M7).
--  B1 drankkaart: vakjes met een vaste waarde per vestiging; de verkoop van een kaart is voorverkoop
--     (geen omzet), betalen met vakjes is omzet zonder ontvangst.
--  B2 evenementen: eigen prijslijst, kosten en resultaat.
--  B3 ledenprijzen (standaard uit per organisatie).
--  B4 vrijwilligers: medewerker met einddatum.
--  B5 kasboek: categorieën voor geld in en uit de lade.

-- ---- B1 drankkaart
ALTER TABLE POS_locations
    ADD COLUMN token_value_cents INT UNSIGNED NULL COMMENT 'Waarde van één vakje; NULL = geen drankkaart',
    ADD CONSTRAINT chk_pos_locations_token_value CHECK (token_value_cents IS NULL OR token_value_cents BETWEEN 1 AND 100000);

ALTER TABLE POS_products
    ADD COLUMN is_token_card  TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = drankkaart (voorverkoop, geen omzet)',
    ADD COLUMN only_in_events TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = alleen te koop tijdens een evenement dat het product bevat';

ALTER TABLE POS_product_variants
    ADD COLUMN token_count        SMALLINT UNSIGNED NULL COMMENT 'Vakjes per stuk; NULL = niet met een drankkaart te betalen',
    ADD COLUMN member_price_cents INT UNSIGNED      NULL COMMENT 'Ledenprijs (incl. btw); NULL = geen',
    ADD CONSTRAINT chk_pos_product_variants_tokens CHECK (token_count IS NULL OR token_count BETWEEN 1 AND 1000);

-- Momentopname op de bestelregel (zoals de prijs).
ALTER TABLE POS_order_lines
    ADD COLUMN price_source VARCHAR(8)        NOT NULL DEFAULT 'normal' COMMENT 'normal, member of event',
    ADD COLUMN token_count  SMALLINT UNSIGNED NULL COMMENT 'Vakjes per stuk bij versturen',
    ADD COLUMN is_prepaid   TINYINT(1)        NOT NULL DEFAULT 0 COMMENT '1 = verkoop van een drankkaart',
    ADD CONSTRAINT chk_pos_order_lines_price_source CHECK (price_source IN ('normal', 'member', 'event'));

ALTER TABLE POS_ticket_payments
    DROP CONSTRAINT chk_pos_ticket_payments_method,
    ADD COLUMN tokens SMALLINT UNSIGNED NULL COMMENT 'Afgestreepte vakjes (alleen bij method = tokens)' AFTER amount_cents,
    ADD CONSTRAINT chk_pos_ticket_payments_method CHECK (method IN ('cash', 'card', 'voucher', 'other', 'tokens')),
    ADD CONSTRAINT chk_pos_ticket_payments_tokens CHECK ((method = 'tokens') = (tokens IS NOT NULL));

-- ---- B3 ledenprijzen
ALTER TABLE POS_organizations
    ADD COLUMN member_prices_enabled TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Knop "Lid" op de kassa';

ALTER TABLE POS_orders
    ADD COLUMN is_member TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Nieuwe regels aan ledenprijs';

-- ---- B2 evenementen
CREATE TABLE POS_events (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id    BIGINT UNSIGNED NOT NULL,
    location_id        BIGINT UNSIGNED NOT NULL,
    name               VARCHAR(100)    NOT NULL,
    starts_on          DATE            NOT NULL,
    ends_on            DATE            NOT NULL,
    is_active          TINYINT(1)      NOT NULL DEFAULT 0 COMMENT 'Nu bezig op de kassa (hoogstens één per vestiging)',
    active_location_id BIGINT UNSIGNED AS (IF(is_active = 1, location_id, NULL)) PERSISTENT,
    note               VARCHAR(500)    NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at         DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at         DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_events_org_id (organization_id, id),
    UNIQUE KEY uq_pos_events_active (active_location_id),
    KEY ix_pos_events_location (organization_id, location_id, starts_on),
    CONSTRAINT fk_pos_events_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_events_dates CHECK (ends_on >= starts_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Prijslijst van een evenement: een variant met een eigen prijs (of NULL = gewone prijs, maar wel
-- beschikbaar; nodig voor producten "alleen tijdens evenementen").
CREATE TABLE POS_event_prices (
    organization_id BIGINT UNSIGNED NOT NULL,
    event_id        BIGINT UNSIGNED NOT NULL,
    variant_id      BIGINT UNSIGNED NOT NULL,
    price_cents     INT UNSIGNED    NULL,
    PRIMARY KEY (event_id, variant_id),
    KEY ix_pos_event_prices_variant (organization_id, variant_id),
    CONSTRAINT fk_pos_event_prices_event FOREIGN KEY (organization_id, event_id)
        REFERENCES POS_events (organization_id, id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_event_prices_variant FOREIGN KEY (organization_id, variant_id)
        REFERENCES POS_product_variants (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kosten die buiten de kassa betaald zijn (facturen). Uitgaven uit de lade hangen via
-- POS_cash_movements.event_id aan het evenement.
CREATE TABLE POS_event_costs (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id    BIGINT UNSIGNED NOT NULL,
    event_id           BIGINT UNSIGNED NOT NULL,
    amount_cents       INT UNSIGNED    NOT NULL,
    description        VARCHAR(120)    NOT NULL,
    created_by_user_id BIGINT UNSIGNED NULL,
    created_at         DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    KEY ix_pos_event_costs_event (organization_id, event_id),
    CONSTRAINT fk_pos_event_costs_event FOREIGN KEY (organization_id, event_id)
        REFERENCES POS_events (organization_id, id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_event_costs_amount CHECK (amount_cents > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE POS_tickets
    ADD COLUMN event_id BIGINT UNSIGNED NULL COMMENT 'Evenement dat actief was bij het afrekenen',
    ADD KEY ix_pos_tickets_event (organization_id, event_id),
    ADD CONSTRAINT fk_pos_tickets_event FOREIGN KEY (organization_id, event_id)
        REFERENCES POS_events (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT;

-- ---- B5 kasboek
CREATE TABLE POS_cash_categories (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    name            VARCHAR(60)     NOT NULL,
    direction       VARCHAR(4)      NOT NULL COMMENT 'in, out of both',
    is_active       TINYINT(1)      NOT NULL DEFAULT 1,
    sort_order      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_cash_categories_org_id (organization_id, id),
    UNIQUE KEY uq_pos_cash_categories_name (organization_id, name),
    CONSTRAINT fk_pos_cash_categories_org FOREIGN KEY (organization_id)
        REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_cash_categories_direction CHECK (direction IN ('in', 'out', 'both'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO POS_cash_categories (organization_id, name, direction, sort_order)
SELECT o.id, c.name, c.direction, c.sort_order FROM POS_organizations o
  JOIN (SELECT 'Aankopen' AS name, 'out' AS direction, 1 AS sort_order
        UNION ALL SELECT 'Storting naar de bank', 'out', 2
        UNION ALL SELECT 'Wisselgeld van de bank', 'in', 3
        UNION ALL SELECT 'Onkostenvergoeding', 'out', 4
        UNION ALL SELECT 'Andere', 'both', 9) c;

ALTER TABLE POS_cash_movements
    ADD COLUMN category_id BIGINT UNSIGNED NULL,
    ADD COLUMN event_id    BIGINT UNSIGNED NULL,
    ADD KEY ix_pos_cash_movements_category (organization_id, category_id),
    ADD KEY ix_pos_cash_movements_event (organization_id, event_id),
    ADD CONSTRAINT fk_pos_cash_movements_category FOREIGN KEY (organization_id, category_id)
        REFERENCES POS_cash_categories (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT fk_pos_cash_movements_event FOREIGN KEY (organization_id, event_id)
        REFERENCES POS_events (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT;

-- ---- B4 vrijwilligers
ALTER TABLE POS_users
    ADD COLUMN valid_until DATETIME(3) NULL COMMENT 'Na dit moment (UTC) niet meer aanmelden; NULL = onbeperkt';

-- ---- recht
INSERT IGNORE INTO POS_role_permissions (role_id, permission)
    SELECT id, 'club.manage' FROM POS_roles WHERE code IN ('owner', 'manager');
