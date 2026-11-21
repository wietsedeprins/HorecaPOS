-- Sprint 2: btw-percentages per label (A/B/C/D zoals bij het Belgische GKS), met geldigheidsperiode.
-- Referentiedata, niet per klant. Een tariefwijziging = een nieuwe migratie met een nieuwe rij.
-- TE BEVESTIGEN DOOR DE BOEKHOUDER vóór de kassa in gebruik gaat (zie COMPLIANCE.md).

CREATE TABLE POS_tax_rates (
    id                BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    country_code      CHAR(2)           NOT NULL,
    label             CHAR(1)           NOT NULL,
    rate_basis_points SMALLINT UNSIGNED NOT NULL COMMENT '2100 = 21,00 %',
    valid_from        DATE              NOT NULL COMMENT 'inclusief',
    valid_until       DATE              NULL COMMENT 'exclusief; NULL = lopend',
    description       VARCHAR(100)      NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_tax_rates_label_from (country_code, label, valid_from),
    CONSTRAINT chk_pos_tax_rates_label CHECK (label IN ('A', 'B', 'C', 'D')),
    CONSTRAINT chk_pos_tax_rates_rate CHECK (rate_basis_points <= 10000),
    CONSTRAINT chk_pos_tax_rates_period CHECK (valid_until IS NULL OR valid_until > valid_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO POS_tax_rates (country_code, label, rate_basis_points, valid_from, valid_until, description) VALUES
    ('BE', 'A', 2100, '2010-01-01', NULL, 'Normaal tarief (o.a. dranken ter plaatse)'),
    ('BE', 'B', 1200, '2010-01-01', NULL, 'Restaurant- en cateringdiensten (zonder dranken)'),
    ('BE', 'C',  600, '2010-01-01', NULL, 'Verlaagd tarief (o.a. voeding en frisdrank meenemen)'),
    ('BE', 'D',    0, '2010-01-01', NULL, 'Nultarief / vrijgesteld');
