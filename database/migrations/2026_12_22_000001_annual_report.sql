-- Sprint 24: jaaroverzicht voor de penningmeester.
-- Boekjaar per organisatie (beginmaand) en de rubriek van het minimumschema voor kleine vzw's
-- per categorie (catalogus) en per kasboekcategorie. NULL = de standaard (zie AnnualReportService).

ALTER TABLE POS_organizations
    ADD COLUMN fiscal_year_start_month TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Eerste maand van het boekjaar (1 = kalenderjaar)',
    ADD CONSTRAINT chk_pos_organizations_fiscal_month CHECK (fiscal_year_start_month BETWEEN 1 AND 12);

ALTER TABLE POS_categories
    ADD COLUMN annual_heading VARCHAR(16) NULL COMMENT 'Rubriek jaaroverzicht (ontvangsten); NULL = andere ontvangsten',
    ADD CONSTRAINT chk_pos_categories_annual_heading CHECK (annual_heading IS NULL OR annual_heading IN ('membership', 'donations', 'subsidies', 'other_income'));

ALTER TABLE POS_cash_categories
    ADD COLUMN annual_heading VARCHAR(16) NULL COMMENT 'Rubriek jaaroverzicht; NULL = standaard volgens de richting',
    ADD CONSTRAINT chk_pos_cash_categories_annual_heading CHECK (annual_heading IS NULL OR annual_heading IN
        ('membership', 'donations', 'subsidies', 'other_income', 'goods', 'salaries', 'other_expenses'));
