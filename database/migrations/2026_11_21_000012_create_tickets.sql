-- Sprint 4: tickets (verkoop, terugbetaling, pro forma), regels, btw-overzicht en betalingen.
-- Een uitgegeven ticket wordt nooit gewijzigd of verwijderd. Nummering per vestiging en type
-- zonder gaten (POS_ticket_counters, in dezelfde transactie als het ticket).

CREATE TABLE POS_ticket_counters (
    location_id BIGINT UNSIGNED NOT NULL,
    counter     VARCHAR(16)     NOT NULL COMMENT 'sale, refund, proforma, z',
    last_number INT UNSIGNED    NOT NULL DEFAULT 0,
    PRIMARY KEY (location_id, counter)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_tickets (
    id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid                 BINARY(16)      NOT NULL COMMENT 'Idempotentiesleutel van het toestel',
    organization_id      BIGINT UNSIGNED NOT NULL,
    location_id          BIGINT UNSIGNED NOT NULL,
    business_date        DATE            NOT NULL,
    ticket_type          VARCHAR(16)     NOT NULL,
    number               INT UNSIGNED    NOT NULL,
    refund_of_ticket_id  BIGINT UNSIGNED NULL,
    gross_cents          BIGINT          NOT NULL COMMENT 'Som regels incl. btw, voor korting',
    discount_cents       BIGINT          NOT NULL DEFAULT 0,
    total_cents          BIGINT          NOT NULL COMMENT 'Te betalen incl. btw = bruto - korting',
    rounding_cents       BIGINT          NOT NULL DEFAULT 0 COMMENT 'Cash-afronding op 5 cent (+/-)',
    tip_cents            BIGINT          NOT NULL DEFAULT 0 COMMENT 'Buiten omzet en btw',
    reason               VARCHAR(120)    NULL COMMENT 'Reden korting of terugbetaling',
    approved_by_user_id  BIGINT UNSIGNED NULL COMMENT 'Wie keurde korting/terugbetaling goed',
    cash_session_id      BIGINT UNSIGNED NULL,
    issued_by_user_id    BIGINT UNSIGNED NOT NULL,
    issued_by_device_id  BIGINT UNSIGNED NULL,
    issued_at            DATETIME(3)     NOT NULL,
    journal_seq          INT UNSIGNED    NOT NULL COMMENT 'Positie in het financieel journaal',
    fiscal_mode          VARCHAR(16)     NOT NULL DEFAULT 'none',
    fiscal_reference     VARCHAR(100)    NULL COMMENT 'Door een gecertificeerde FDM (later)',
    fiscal_signature     VARCHAR(255)    NULL,
    fiscal_qr            VARCHAR(500)    NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_tickets_uuid (uuid),
    UNIQUE KEY uq_pos_tickets_org_id (organization_id, id),
    UNIQUE KEY uq_pos_tickets_number (location_id, ticket_type, number),
    UNIQUE KEY uq_pos_tickets_journal (location_id, journal_seq),
    KEY ix_pos_tickets_day (organization_id, location_id, business_date),
    CONSTRAINT fk_pos_tickets_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_tickets_refund_of FOREIGN KEY (organization_id, refund_of_ticket_id)
        REFERENCES POS_tickets (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_tickets_user FOREIGN KEY (organization_id, issued_by_user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_tickets_cash_session FOREIGN KEY (organization_id, cash_session_id)
        REFERENCES POS_cash_sessions (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_tickets_type CHECK (ticket_type IN ('sale', 'refund', 'proforma')),
    CONSTRAINT chk_pos_tickets_refund CHECK ((ticket_type = 'refund') = (refund_of_ticket_id IS NOT NULL)),
    CONSTRAINT chk_pos_tickets_amounts CHECK (gross_cents >= 0 AND discount_cents >= 0 AND tip_cents >= 0
        AND total_cents = gross_cents - discount_cents AND total_cents >= 0),
    CONSTRAINT chk_pos_tickets_fiscal CHECK (fiscal_mode IN ('none', 'gks2'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Een ticketregel = (een deel van) een bestelregel. Zo kan een ticket regels van meerdere
-- bestellingen bevatten (samenvoegen, E4) en een bestelling over meerdere tickets lopen (splitsen, E3).
CREATE TABLE POS_ticket_lines (
    id                       BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    organization_id          BIGINT UNSIGNED   NOT NULL,
    ticket_id                BIGINT UNSIGNED   NOT NULL,
    order_line_id            BIGINT UNSIGNED   NOT NULL,
    refund_of_ticket_line_id BIGINT UNSIGNED   NULL,
    quantity                 SMALLINT UNSIGNED NOT NULL,
    product_name             VARCHAR(100)      NOT NULL COMMENT 'Momentopname',
    variant_name             VARCHAR(40)       NULL,
    modifiers_text           VARCHAR(255)      NULL,
    unit_gross_cents         BIGINT            NOT NULL COMMENT 'Per stuk incl. extra''s en btw',
    gross_cents              BIGINT            NOT NULL,
    discount_cents           BIGINT            NOT NULL DEFAULT 0 COMMENT 'Regelkorting + aandeel ticketkorting',
    total_cents              BIGINT            NOT NULL,
    tax_label                CHAR(1)           NOT NULL,
    tax_rate_basis_points    SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_ticket_lines_org_id (organization_id, id),
    KEY ix_pos_ticket_lines_ticket (organization_id, ticket_id),
    KEY ix_pos_ticket_lines_order_line (organization_id, order_line_id),
    KEY ix_pos_ticket_lines_refund_of (organization_id, refund_of_ticket_line_id),
    CONSTRAINT fk_pos_ticket_lines_ticket FOREIGN KEY (organization_id, ticket_id)
        REFERENCES POS_tickets (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_ticket_lines_order_line FOREIGN KEY (organization_id, order_line_id)
        REFERENCES POS_order_lines (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_ticket_lines_refund_of FOREIGN KEY (organization_id, refund_of_ticket_line_id)
        REFERENCES POS_ticket_lines (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_ticket_lines_qty CHECK (quantity BETWEEN 1 AND 999),
    CONSTRAINT chk_pos_ticket_lines_amounts CHECK (gross_cents >= 0 AND discount_cents >= 0 AND total_cents = gross_cents - discount_cents AND total_cents >= 0),
    CONSTRAINT chk_pos_ticket_lines_tax CHECK (tax_label IN ('A', 'B', 'C', 'D'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Btw-overzicht per label op ticketniveau (E10).
CREATE TABLE POS_ticket_vat (
    organization_id       BIGINT UNSIGNED   NOT NULL,
    ticket_id             BIGINT UNSIGNED   NOT NULL,
    tax_label             CHAR(1)           NOT NULL,
    tax_rate_basis_points SMALLINT UNSIGNED NOT NULL,
    total_cents           BIGINT            NOT NULL COMMENT 'Incl. btw, na korting',
    net_cents             BIGINT            NOT NULL,
    vat_cents             BIGINT            NOT NULL,
    PRIMARY KEY (ticket_id, tax_label, tax_rate_basis_points),
    CONSTRAINT fk_pos_ticket_vat_ticket FOREIGN KEY (organization_id, ticket_id)
        REFERENCES POS_tickets (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_ticket_vat_sum CHECK (net_cents + vat_cents = total_cents)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_ticket_payments (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    ticket_id       BIGINT UNSIGNED NOT NULL,
    method          VARCHAR(16)     NOT NULL,
    amount_cents    BIGINT          NOT NULL COMMENT 'Toegerekend aan het ticket (na afronding)',
    tendered_cents  BIGINT          NULL COMMENT 'Cash: gegeven',
    change_cents    BIGINT          NULL COMMENT 'Cash: teruggegeven',
    tip_cents       BIGINT          NOT NULL DEFAULT 0,
    reference       VARCHAR(40)     NULL COMMENT 'Bv. terminalticket; nooit kaartgegevens',
    PRIMARY KEY (id),
    KEY ix_pos_ticket_payments_ticket (organization_id, ticket_id),
    CONSTRAINT fk_pos_ticket_payments_ticket FOREIGN KEY (organization_id, ticket_id)
        REFERENCES POS_tickets (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_ticket_payments_method CHECK (method IN ('cash', 'card', 'voucher', 'other')),
    CONSTRAINT chk_pos_ticket_payments_amounts CHECK (amount_cents >= 0 AND tip_cents >= 0
        AND (change_cents IS NULL OR change_cents >= 0)
        AND (tendered_cents IS NULL OR tendered_cents = amount_cents + tip_cents + change_cents))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
