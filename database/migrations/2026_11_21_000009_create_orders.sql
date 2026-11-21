-- Sprint 3: bestellingen, verzendingen (keukenbonnen), append-only regels en gebeurtenissen.
-- Verstuurde regels worden nooit gewijzigd of verwijderd: alleen geannuleerd (met reden).

CREATE TABLE POS_order_counters (
    location_id   BIGINT UNSIGNED NOT NULL,
    business_date DATE            NOT NULL,
    last_number   INT UNSIGNED    NOT NULL DEFAULT 0,
    PRIMARY KEY (location_id, business_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_orders (
    id                  BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    uuid                BINARY(16)       NOT NULL COMMENT 'Aangemaakt door het toestel',
    organization_id     BIGINT UNSIGNED  NOT NULL,
    location_id         BIGINT UNSIGNED  NOT NULL,
    business_date       DATE             NOT NULL,
    order_number        INT UNSIGNED     NOT NULL,
    order_type          VARCHAR(16)      NOT NULL,
    service_mode        VARCHAR(16)      NOT NULL,
    table_id            BIGINT UNSIGNED  NULL,
    open_table_id       BIGINT UNSIGNED  AS (IF(status = 'open', table_id, NULL)) STORED COMMENT 'Max. 1 open bestelling per tafel',
    covers              TINYINT UNSIGNED NULL,
    status              VARCHAR(16)      NOT NULL DEFAULT 'open',
    note                VARCHAR(200)     NULL,
    opened_by_user_id   BIGINT UNSIGNED  NOT NULL,
    opened_by_device_id BIGINT UNSIGNED  NULL,
    opened_at           DATETIME(3)      NOT NULL,
    closed_at           DATETIME(3)      NULL,
    updated_at          DATETIME(3)      NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_orders_uuid (uuid),
    UNIQUE KEY uq_pos_orders_org_id (organization_id, id),
    UNIQUE KEY uq_pos_orders_number (location_id, business_date, order_number),
    UNIQUE KEY uq_pos_orders_open_table (open_table_id),
    KEY ix_pos_orders_location_status (organization_id, location_id, status),
    CONSTRAINT fk_pos_orders_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_orders_table FOREIGN KEY (organization_id, table_id)
        REFERENCES POS_tables (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_orders_user FOREIGN KEY (organization_id, opened_by_user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_orders_type CHECK (order_type IN ('table', 'counter', 'take_away')),
    CONSTRAINT chk_pos_orders_mode CHECK (service_mode IN ('eat_in', 'take_away')),
    CONSTRAINT chk_pos_orders_status CHECK (status IN ('open', 'closed', 'cancelled')),
    CONSTRAINT chk_pos_orders_table CHECK ((order_type = 'table') = (table_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Eén druk op "Versturen" = één batch (idempotentiesleutel van het toestel).
CREATE TABLE POS_order_batches (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid              BINARY(16)      NOT NULL,
    organization_id   BIGINT UNSIGNED NOT NULL,
    order_id          BIGINT UNSIGNED NOT NULL,
    sent_by_user_id   BIGINT UNSIGNED NOT NULL,
    sent_by_device_id BIGINT UNSIGNED NULL,
    sent_at           DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_order_batches_uuid (uuid),
    UNIQUE KEY uq_pos_order_batches_org_id (organization_id, id),
    CONSTRAINT fk_pos_order_batches_order FOREIGN KEY (organization_id, order_id)
        REFERENCES POS_orders (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per batch één verzending per afdeling en gang (= één keukenbon / KDS-kaartje).
CREATE TABLE POS_order_sends (
    id                        BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    organization_id           BIGINT UNSIGNED   NOT NULL,
    location_id               BIGINT UNSIGNED   NOT NULL,
    order_id                  BIGINT UNSIGNED   NOT NULL,
    batch_id                  BIGINT UNSIGNED   NOT NULL,
    production_area_id        BIGINT UNSIGNED   NULL,
    sequence                  SMALLINT UNSIGNED NOT NULL,
    course                    TINYINT UNSIGNED  NULL,
    status                    VARCHAR(16)       NOT NULL DEFAULT 'new',
    sent_at                   DATETIME(3)       NOT NULL,
    status_changed_at         DATETIME(3)       NULL,
    status_changed_by_user_id BIGINT UNSIGNED   NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_order_sends_org_id (organization_id, id),
    KEY ix_pos_order_sends_board (organization_id, location_id, status, production_area_id),
    KEY ix_pos_order_sends_order (organization_id, order_id),
    CONSTRAINT fk_pos_order_sends_order FOREIGN KEY (organization_id, order_id)
        REFERENCES POS_orders (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_order_sends_batch FOREIGN KEY (organization_id, batch_id)
        REFERENCES POS_order_batches (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_order_sends_area FOREIGN KEY (organization_id, production_area_id)
        REFERENCES POS_production_areas (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_order_sends_status CHECK (status IN ('new', 'in_progress', 'ready', 'served')),
    CONSTRAINT chk_pos_order_sends_course CHECK (course IS NULL OR course BETWEEN 1 AND 9)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_order_lines (
    id                    BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    uuid                  BINARY(16)        NOT NULL,
    organization_id       BIGINT UNSIGNED   NOT NULL,
    order_id              BIGINT UNSIGNED   NOT NULL,
    send_id               BIGINT UNSIGNED   NOT NULL,
    variant_id            BIGINT UNSIGNED   NOT NULL,
    product_name          VARCHAR(100)      NOT NULL COMMENT 'Momentopname',
    variant_name          VARCHAR(40)       NULL COMMENT 'Momentopname',
    quantity              SMALLINT UNSIGNED NOT NULL,
    unit_price_cents      BIGINT            NOT NULL COMMENT 'Incl. btw, momentopname',
    modifiers_price_cents BIGINT            NOT NULL DEFAULT 0 COMMENT 'Som meerprijzen per stuk',
    tax_label             CHAR(1)           NOT NULL,
    tax_rate_basis_points SMALLINT UNSIGNED NOT NULL COMMENT 'Momentopname',
    note                  VARCHAR(120)      NULL,
    voided_at             DATETIME(3)       NULL,
    voided_by_user_id     BIGINT UNSIGNED   NULL,
    void_approved_by_user_id BIGINT UNSIGNED NULL,
    void_reason           VARCHAR(120)      NULL,
    created_at            DATETIME(3)       NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_order_lines_uuid (uuid),
    UNIQUE KEY uq_pos_order_lines_org_id (organization_id, id),
    KEY ix_pos_order_lines_order (organization_id, order_id),
    KEY ix_pos_order_lines_send (organization_id, send_id),
    CONSTRAINT fk_pos_order_lines_order FOREIGN KEY (organization_id, order_id)
        REFERENCES POS_orders (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_order_lines_send FOREIGN KEY (organization_id, send_id)
        REFERENCES POS_order_sends (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_order_lines_variant FOREIGN KEY (organization_id, variant_id)
        REFERENCES POS_product_variants (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_order_lines_qty CHECK (quantity BETWEEN 1 AND 999),
    CONSTRAINT chk_pos_order_lines_price CHECK (unit_price_cents >= 0 AND modifiers_price_cents >= 0),
    CONSTRAINT chk_pos_order_lines_tax CHECK (tax_label IN ('A', 'B', 'C', 'D')),
    CONSTRAINT chk_pos_order_lines_void CHECK ((voided_at IS NULL) = (void_reason IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_order_line_modifiers (
    organization_id   BIGINT UNSIGNED NOT NULL,
    line_id           BIGINT UNSIGNED NOT NULL,
    modifier_id       BIGINT UNSIGNED NOT NULL,
    name              VARCHAR(60)     NOT NULL COMMENT 'Momentopname',
    price_delta_cents BIGINT          NOT NULL COMMENT 'Momentopname',
    PRIMARY KEY (line_id, modifier_id),
    CONSTRAINT fk_pos_olm_line FOREIGN KEY (organization_id, line_id)
        REFERENCES POS_order_lines (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_olm_modifier FOREIGN KEY (organization_id, modifier_id)
        REFERENCES POS_modifiers (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only gebeurtenissen: cursor voor keukenschermen en tablets (en basis voor het journaal).
CREATE TABLE POS_order_events (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    location_id     BIGINT UNSIGNED NOT NULL,
    order_id        BIGINT UNSIGNED NULL,
    send_id         BIGINT UNSIGNED NULL,
    line_id         BIGINT UNSIGNED NULL,
    type            VARCHAR(32)     NOT NULL,
    actor_user_id   BIGINT UNSIGNED NULL,
    actor_device_id BIGINT UNSIGNED NULL,
    payload         JSON            NULL,
    created_at      DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    KEY ix_pos_order_events_location (location_id, id),
    KEY ix_pos_order_events_order (organization_id, order_id),
    CONSTRAINT fk_pos_order_events_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
