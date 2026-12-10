-- Sprint 19 (D): dagtabel voor de omzet (audit december 2026, punt P5).
-- Een bedrijfsdag die met een Z-rapport is afgesloten, verandert niet meer: afrekenen en annuleren
-- kan dan niet meer op die dag, en het Z-rapport vraagt dat alle bestellingen dicht zijn. De
-- rapporten lezen voor zulke dagen deze kleine tabellen in plaats van alle tickets en regels.
-- De tabellen worden automatisch gevuld (na een Z-rapport en bij het openen van een rapport);
-- na de update vullen ze zich dus vanzelf met de bestaande historiek.

CREATE TABLE POS_daily_sales (
    organization_id BIGINT UNSIGNED NOT NULL,
    location_id     BIGINT UNSIGNED NOT NULL,
    business_date   DATE            NOT NULL,
    sale_count      INT UNSIGNED    NOT NULL DEFAULT 0,
    gross_cents     BIGINT          NOT NULL DEFAULT 0,
    discount_cents  BIGINT          NOT NULL DEFAULT 0,
    sales_cents     BIGINT          NOT NULL DEFAULT 0,
    refund_count    INT UNSIGNED    NOT NULL DEFAULT 0,
    refunds_cents   BIGINT          NOT NULL DEFAULT 0,
    rounding_cents  BIGINT          NOT NULL DEFAULT 0,
    tips_cents      BIGINT          NOT NULL DEFAULT 0,
    prepaid_cents   BIGINT          NOT NULL DEFAULT 0 COMMENT 'Verkoop van drankkaarten (voorverkoop, geen omzet)',
    void_count      INT UNSIGNED    NOT NULL DEFAULT 0,
    voids_cents     BIGINT          NOT NULL DEFAULT 0,
    computed_at     DATETIME(3)     NOT NULL,
    PRIMARY KEY (organization_id, location_id, business_date),
    CONSTRAINT fk_pos_daily_sales_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_daily_product_sales (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    location_id     BIGINT UNSIGNED NOT NULL,
    business_date   DATE            NOT NULL,
    product_id      BIGINT UNSIGNED NOT NULL,
    variant_name    VARCHAR(100)    NULL,
    quantity        INT             NOT NULL DEFAULT 0,
    total_cents     BIGINT          NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY ix_pos_daily_product_sales_day (organization_id, location_id, business_date),
    CONSTRAINT fk_pos_daily_product_sales_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
