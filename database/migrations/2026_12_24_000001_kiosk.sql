-- Sprint 25: module Kiosk (zelf bestellen en betalen aan een zuil met aanraakscherm).
--
-- Toestellen:   nieuw type 'kiosk'. Elke kiosk krijgt een technische medewerker (kiosk_user_id),
--               zonder PIN en zonder aanmelden, zodat journaal en audit weten wie verkocht.
-- Gebruikers:   is_system = technische medewerker (niet in Team, geen tegel, kan niet aanmelden).
-- Catalogus:    on_kiosk (standaard uit) en contains_alcohol (komt nooit op de kiosk); foto's in
--               een eigen tabel, zodat de gewone catalogusvragen licht blijven.
-- Bestellingen: POS_kiosk_orders = het mandje dat wacht op betaling. Pas na een geslaagde betaling
--               gaat het naar keuken en bar (order) en komt het ticket.
-- Abonnement:   prijs per kiosk per maand.

ALTER TABLE POS_devices
    DROP CONSTRAINT chk_pos_devices_type;
ALTER TABLE POS_devices
    ADD CONSTRAINT chk_pos_devices_type CHECK (type IN ('pos', 'tablet', 'handheld', 'kds', 'print_bridge', 'kiosk')),
    ADD COLUMN kiosk_user_id   BIGINT UNSIGNED NULL COMMENT 'Technische medewerker van de kiosk' AFTER payment_terminal_id,
    ADD COLUMN kiosk_closed    TINYINT(1)      NOT NULL DEFAULT 0 COMMENT 'Kiosk tijdelijk gesloten' AFTER kiosk_user_id,
    ADD COLUMN kiosk_max_cents INT UNSIGNED    NOT NULL DEFAULT 15000 COMMENT 'Maximumbedrag per kioskbestelling' AFTER kiosk_closed,
    ADD CONSTRAINT fk_pos_devices_kiosk_user FOREIGN KEY (organization_id, kiosk_user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE POS_users
    ADD COLUMN is_system TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Technische medewerker (kiosk): niet in Team, kan niet aanmelden' AFTER status;

ALTER TABLE POS_products
    ADD COLUMN on_kiosk         TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Zichtbaar op de kiosk',
    ADD COLUMN contains_alcohol TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Bevat alcohol: nooit op de kiosk (geen leeftijdscontrole)';

CREATE TABLE POS_product_images (
    organization_id BIGINT UNSIGNED NOT NULL,
    product_id      BIGINT UNSIGNED NOT NULL,
    image           MEDIUMBLOB      NOT NULL COMMENT 'Foto (max. 500 kB), in de databank: mee in back-ups',
    image_type      VARCHAR(20)     NOT NULL,
    version         CHAR(12)        NOT NULL COMMENT 'Begin van de SHA-256, voor de cache',
    updated_at      DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (product_id),
    KEY ix_pos_product_images_org (organization_id),
    CONSTRAINT fk_pos_product_images_product FOREIGN KEY (organization_id, product_id)
        REFERENCES POS_products (organization_id, id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_product_images_type CHECK (image_type IN ('image/jpeg', 'image/png', 'image/webp'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_kiosk_orders (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid                  BINARY(16)      NOT NULL COMMENT 'Door de kiosk gekozen; idempotent',
    organization_id       BIGINT UNSIGNED NOT NULL,
    location_id           BIGINT UNSIGNED NOT NULL,
    device_id             BIGINT UNSIGNED NOT NULL,
    service_mode          VARCHAR(16)     NOT NULL,
    language              CHAR(2)         NOT NULL DEFAULT 'nl',
    cart                  JSON            NOT NULL COMMENT 'variant_id, quantity, modifier_ids zoals besteld',
    total_cents           INT UNSIGNED    NOT NULL COMMENT 'Door de server berekend bij het aanmaken',
    status                VARCHAR(16)     NOT NULL DEFAULT 'pending',
    terminal_payment_uuid BINARY(16)      NULL,
    order_id              BIGINT UNSIGNED NULL,
    ticket_id             BIGINT UNSIGNED NULL,
    order_number          INT UNSIGNED    NULL COMMENT 'Afhaalnummer (bestelnummer van de dag)',
    attempts              SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Pogingen om af te werken',
    last_error            VARCHAR(200)    NULL,
    created_at            DATETIME(3)     NOT NULL,
    paid_at               DATETIME(3)     NULL,
    completed_at          DATETIME(3)     NULL,
    updated_at            DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_kiosk_orders_uuid (uuid),
    UNIQUE KEY uq_pos_kiosk_orders_terminal (terminal_payment_uuid),
    KEY ix_pos_kiosk_orders_status (status, created_at),
    KEY ix_pos_kiosk_orders_device (organization_id, device_id, created_at),
    CONSTRAINT fk_pos_kiosk_orders_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_kiosk_orders_device FOREIGN KEY (organization_id, device_id)
        REFERENCES POS_devices (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_kiosk_orders_order FOREIGN KEY (organization_id, order_id)
        REFERENCES POS_orders (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_kiosk_orders_mode CHECK (service_mode IN ('eat_in', 'take_away')),
    CONSTRAINT chk_pos_kiosk_orders_language CHECK (language IN ('nl', 'fr', 'en')),
    CONSTRAINT chk_pos_kiosk_orders_status CHECK (status IN ('pending', 'paying', 'paid', 'completed', 'cancelled', 'failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE POS_subscriptions
    ADD COLUMN module_kiosk_price_cents   INT UNSIGNED NOT NULL DEFAULT 1500 COMMENT 'Prijs per kiosk per maand, incl. btw',
    ADD COLUMN module_kiosk_complimentary TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Kiosken gratis (platformbeheer)';
