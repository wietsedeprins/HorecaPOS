-- Sprint 11 (P3): facturen voor het abonnement.
-- Facturen zijn onveranderlijk; een correctie gebeurt met een creditnota. Nummering zonder gaten
-- per jaar (zelfde reeks voor facturen en creditnota's). Ze worden 7 jaar bewaard, ook als de
-- organisatie verwijderd wordt: daarom geen foreign key naar POS_organizations (organization_id
-- wordt dan NULL) en een volledige momentopname van verkoper en klant.

ALTER TABLE POS_subscriptions
    ADD COLUMN billing_name           VARCHAR(150) NULL COMMENT 'Officiële naam op de factuur (leeg = naam organisatie)' AFTER blocked_reason,
    ADD COLUMN billing_address        VARCHAR(200) NULL AFTER billing_name,
    ADD COLUMN billing_postcode       VARCHAR(12)  NULL AFTER billing_address,
    ADD COLUMN billing_city           VARCHAR(100) NULL AFTER billing_postcode,
    ADD COLUMN billing_country        CHAR(2)      NOT NULL DEFAULT 'BE' AFTER billing_city,
    ADD COLUMN billing_company_number VARCHAR(20)  NULL COMMENT 'Ondernemingsnummer (KBO)' AFTER billing_country,
    ADD COLUMN billing_vat_number     VARCHAR(20)  NULL COMMENT 'Btw-nummer, alleen als btw-plichtig' AFTER billing_company_number;

CREATE TABLE POS_invoice_counters (
    year        SMALLINT UNSIGNED NOT NULL,
    last_number INT UNSIGNED      NOT NULL DEFAULT 0,
    PRIMARY KEY (year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_invoices (
    id                 BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    organization_id    BIGINT UNSIGNED   NULL COMMENT 'NULL na verwijderen van de organisatie (factuur blijft 7 jaar)',
    kind               VARCHAR(12)       NOT NULL COMMENT 'invoice of credit_note',
    year               SMALLINT UNSIGNED NOT NULL,
    sequence           INT UNSIGNED      NOT NULL,
    number             VARCHAR(16)       NOT NULL COMMENT 'bv. 2027-0001',
    issued_at          DATETIME(3)       NOT NULL,
    mollie_payment_id  VARCHAR(40)       NULL COMMENT 'Eén factuur per betaling',
    credits_invoice_id BIGINT UNSIGNED   NULL COMMENT 'Creditnota: de gecrediteerde factuur',
    period_from        DATE              NULL,
    period_to          DATE              NULL,
    description        VARCHAR(200)      NOT NULL,
    seller             JSON              NOT NULL COMMENT 'Momentopname verkoper',
    customer           JSON              NOT NULL COMMENT 'Momentopname klant',
    vat_mode           VARCHAR(8)        NOT NULL COMMENT 'exempt of liable',
    vat_rate_bp        SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Btw-tarief in basispunten (2100 = 21 %)',
    net_cents          INT               NOT NULL COMMENT 'Negatief bij een creditnota',
    vat_cents          INT               NOT NULL,
    total_cents        INT               NOT NULL,
    note               VARCHAR(300)      NULL,
    emailed_at         DATETIME(3)       NULL,
    created_at         DATETIME(3)       NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_invoices_number (year, sequence),
    UNIQUE KEY uq_pos_invoices_payment (mollie_payment_id),
    UNIQUE KEY uq_pos_invoices_credits (credits_invoice_id),
    KEY ix_pos_invoices_org (organization_id, id),
    KEY ix_pos_invoices_issued (issued_at),
    CONSTRAINT fk_pos_invoices_credits FOREIGN KEY (credits_invoice_id) REFERENCES POS_invoices (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_invoices_kind CHECK (kind IN ('invoice', 'credit_note')),
    CONSTRAINT chk_pos_invoices_vat_mode CHECK (vat_mode IN ('exempt', 'liable')),
    CONSTRAINT chk_pos_invoices_total CHECK (total_cents = net_cents + vat_cents),
    CONSTRAINT chk_pos_invoices_sign CHECK ((kind = 'invoice' AND total_cents >= 0 AND credits_invoice_id IS NULL) OR (kind = 'credit_note' AND total_cents <= 0 AND credits_invoice_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
