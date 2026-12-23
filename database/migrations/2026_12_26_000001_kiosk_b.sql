-- Sprint 26: Kiosk B — betalen met een QR-code (Mollie), talen NL/FR/EN, menu's met een eigen prijs
-- (ook aan de kassa), suggesties, betaalwijzen en standaardtaal per kiosk.
--
-- Betalingen: een QR-betaling is een gewone Mollie-betaling zonder terminal. Ze staat in dezelfde
--             tabel als de terminalbetalingen (zelfde afhandeling: ticket, terugbetalen, "betaald
--             zonder ticket"), met channel = 'qr', zonder terminal en met de aanbieder erbij.
-- Kiosk:      welke betaalwijzen (kaart, QR of beide) en in welke taal de kiosk begint.
-- Vertalingen: Frans en Engels voor namen en beschrijvingen (Nederlands blijft de hoofdtekst).
-- Menu's:     een vaste combinatie met een eigen prijs. Per keuzevak (bv. "Bijgerecht") de
--             mogelijke producten, eventueel met een meerprijs. Een verkocht menu wordt gewone
--             orderregels per onderdeel, met de menuprijs verdeeld over die onderdelen.
-- Suggesties: per product "stel ook voor" (op de kiosk na het toevoegen).

ALTER TABLE POS_terminal_payments
    MODIFY COLUMN terminal_id BIGINT UNSIGNED NULL COMMENT 'Leeg bij een QR-betaling',
    ADD COLUMN channel  VARCHAR(8)  NOT NULL DEFAULT 'terminal' COMMENT 'terminal of qr' AFTER kind,
    ADD COLUMN provider VARCHAR(16) NULL COMMENT 'Aanbieder van een QR-betaling (mollie, simulator)' AFTER channel,
    ADD COLUMN qr_url   VARCHAR(500) NULL COMMENT 'Betaalpagina voor de QR-code (geen geheim)' AFTER provider_reference,
    ADD CONSTRAINT chk_pos_terminal_payments_channel CHECK (channel IN ('terminal', 'qr')),
    ADD CONSTRAINT chk_pos_terminal_payments_terminal CHECK (channel = 'qr' OR terminal_id IS NOT NULL);

ALTER TABLE POS_devices
    ADD COLUMN kiosk_pay      VARCHAR(5) NOT NULL DEFAULT 'both' COMMENT 'Betaalwijzen op de kiosk: card, qr of both' AFTER kiosk_max_cents,
    ADD COLUMN kiosk_language CHAR(2)    NOT NULL DEFAULT 'nl' COMMENT 'Taal waarmee de kiosk begint' AFTER kiosk_pay,
    ADD CONSTRAINT chk_pos_devices_kiosk_pay CHECK (kiosk_pay IN ('card', 'qr', 'both')),
    ADD CONSTRAINT chk_pos_devices_kiosk_language CHECK (kiosk_language IN ('nl', 'fr', 'en'));

ALTER TABLE POS_kiosk_orders
    ADD COLUMN pay_method VARCHAR(5) NOT NULL DEFAULT 'card' COMMENT 'card (terminal) of qr' AFTER total_cents,
    ADD CONSTRAINT chk_pos_kiosk_orders_pay_method CHECK (pay_method IN ('card', 'qr'));

CREATE TABLE POS_translations (
    organization_id BIGINT UNSIGNED NOT NULL,
    entity          VARCHAR(16)     NOT NULL,
    entity_id       BIGINT UNSIGNED NOT NULL,
    field           VARCHAR(12)     NOT NULL,
    language        CHAR(2)         NOT NULL,
    text            VARCHAR(255)    NOT NULL,
    updated_at      DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (organization_id, entity, entity_id, field, language),
    CONSTRAINT fk_pos_translations_org FOREIGN KEY (organization_id)
        REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_translations_entity CHECK (entity IN ('category', 'product', 'variant', 'modifier_group', 'modifier', 'menu', 'menu_slot')),
    CONSTRAINT chk_pos_translations_field CHECK (field IN ('name', 'description')),
    CONSTRAINT chk_pos_translations_language CHECK (language IN ('fr', 'en'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_menus (
    id                    BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    organization_id       BIGINT UNSIGNED   NOT NULL,
    category_id           BIGINT UNSIGNED   NOT NULL COMMENT 'Waar de menuknop staat (kassa en kiosk)',
    name                  VARCHAR(60)       NOT NULL,
    description           VARCHAR(255)      NULL,
    price_cents           INT UNSIGNED      NOT NULL COMMENT 'Prijs van het menu (ter plaatse)',
    take_away_price_cents INT UNSIGNED      NULL COMMENT 'Leeg = dezelfde prijs om mee te nemen',
    on_kiosk              TINYINT(1)        NOT NULL DEFAULT 0,
    status                VARCHAR(10)       NOT NULL DEFAULT 'active',
    sort_order            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at            DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at            DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_menus_org_id (organization_id, id),
    KEY ix_pos_menus_category (organization_id, category_id),
    CONSTRAINT fk_pos_menus_category FOREIGN KEY (organization_id, category_id)
        REFERENCES POS_categories (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_menus_status CHECK (status IN ('active', 'archived'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_menu_slots (
    id              BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED  NOT NULL,
    menu_id         BIGINT UNSIGNED  NOT NULL,
    name            VARCHAR(40)      NOT NULL COMMENT 'bv. Hoofdgerecht, Bijgerecht, Drank',
    position        TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_menu_slots_org_id (organization_id, id),
    UNIQUE KEY uq_pos_menu_slots_position (menu_id, position),
    CONSTRAINT fk_pos_menu_slots_menu FOREIGN KEY (organization_id, menu_id)
        REFERENCES POS_menus (organization_id, id) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_menu_slot_options (
    organization_id BIGINT UNSIGNED   NOT NULL,
    slot_id         BIGINT UNSIGNED   NOT NULL,
    variant_id      BIGINT UNSIGNED   NOT NULL,
    extra_cents     INT UNSIGNED      NOT NULL DEFAULT 0 COMMENT 'Meerprijs binnen het menu (bv. groot)',
    position        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (slot_id, variant_id),
    KEY ix_pos_menu_slot_options_variant (organization_id, variant_id),
    CONSTRAINT fk_pos_menu_slot_options_slot FOREIGN KEY (organization_id, slot_id)
        REFERENCES POS_menu_slots (organization_id, id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_menu_slot_options_variant FOREIGN KEY (organization_id, variant_id)
        REFERENCES POS_product_variants (organization_id, id) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE POS_order_lines
    ADD COLUMN menu_id    BIGINT UNSIGNED NULL COMMENT 'Onderdeel van dit menu',
    ADD COLUMN menu_group BINARY(16)      NULL COMMENT 'Zelfde waarde = hetzelfde verkochte menu',
    ADD COLUMN menu_name  VARCHAR(60)     NULL COMMENT 'Momentopname',
    ADD KEY ix_pos_order_lines_menu_group (organization_id, menu_group),
    ADD CONSTRAINT fk_pos_order_lines_menu FOREIGN KEY (organization_id, menu_id)
        REFERENCES POS_menus (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    DROP CONSTRAINT chk_pos_order_lines_price_source;
ALTER TABLE POS_order_lines
    ADD CONSTRAINT chk_pos_order_lines_price_source CHECK (price_source IN ('normal', 'member', 'event', 'menu')),
    ADD CONSTRAINT chk_pos_order_lines_menu CHECK ((menu_id IS NULL) = (menu_group IS NULL));

CREATE TABLE POS_product_suggestions (
    organization_id      BIGINT UNSIGNED  NOT NULL,
    product_id           BIGINT UNSIGNED  NOT NULL,
    suggested_product_id BIGINT UNSIGNED  NOT NULL,
    position             TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (product_id, suggested_product_id),
    KEY ix_pos_product_suggestions_org (organization_id),
    CONSTRAINT fk_pos_product_suggestions_product FOREIGN KEY (organization_id, product_id)
        REFERENCES POS_products (organization_id, id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_product_suggestions_suggested FOREIGN KEY (organization_id, suggested_product_id)
        REFERENCES POS_products (organization_id, id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_product_suggestions_self CHECK (product_id <> suggested_product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
