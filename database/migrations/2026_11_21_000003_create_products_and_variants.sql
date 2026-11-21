-- Sprint 2: producten, varianten (het verkoopbare item met prijs) en instellingen per vestiging.
-- Prijzen in eurocent, inclusief btw. Geen harde deletes: archiveren.

CREATE TABLE POS_products (
    id                  BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    organization_id     BIGINT UNSIGNED   NOT NULL,
    category_id         BIGINT UNSIGNED   NOT NULL,
    production_area_id  BIGINT UNSIGNED   NULL,
    name                VARCHAR(100)      NOT NULL,
    button_label        VARCHAR(30)       NULL COMMENT 'Korte naam op kassaknop/bon',
    description         VARCHAR(500)      NULL,
    tax_label_eat_in    CHAR(1)           NOT NULL,
    tax_label_take_away CHAR(1)           NOT NULL,
    color               CHAR(7)           NULL COMMENT 'NULL = kleur van de categorie',
    sort_order          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    status              VARCHAR(16)       NOT NULL DEFAULT 'active',
    created_at          DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at          DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_products_org_id (organization_id, id),
    KEY ix_pos_products_org_category (organization_id, category_id, status, sort_order),
    CONSTRAINT fk_pos_products_category FOREIGN KEY (organization_id, category_id)
        REFERENCES POS_categories (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_products_area FOREIGN KEY (organization_id, production_area_id)
        REFERENCES POS_production_areas (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_products_tax_eat_in CHECK (tax_label_eat_in IN ('A', 'B', 'C', 'D')),
    CONSTRAINT chk_pos_products_tax_take_away CHECK (tax_label_take_away IN ('A', 'B', 'C', 'D')),
    CONSTRAINT chk_pos_products_color CHECK (color IS NULL OR color REGEXP '^#[0-9A-Fa-f]{6}$'),
    CONSTRAINT chk_pos_products_status CHECK (status IN ('active', 'archived'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_product_variants (
    id                    BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    organization_id       BIGINT UNSIGNED   NOT NULL,
    product_id            BIGINT UNSIGNED   NOT NULL,
    name                  VARCHAR(40)       NULL COMMENT 'NULL bij de enige variant',
    price_cents           BIGINT            NOT NULL COMMENT 'Incl. btw, ter plaatse',
    take_away_price_cents BIGINT            NULL COMMENT 'NULL = zelfde als ter plaatse',
    plu                   VARCHAR(20)       NULL,
    sort_order            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    status                VARCHAR(16)       NOT NULL DEFAULT 'active',
    created_at            DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at            DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_product_variants_org_id (organization_id, id),
    UNIQUE KEY uq_pos_product_variants_org_plu (organization_id, plu),
    KEY ix_pos_product_variants_product (organization_id, product_id, status, sort_order),
    CONSTRAINT fk_pos_product_variants_product FOREIGN KEY (organization_id, product_id)
        REFERENCES POS_products (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_product_variants_price CHECK (price_cents >= 0 AND price_cents <= 100000000),
    CONSTRAINT chk_pos_product_variants_ta_price CHECK (take_away_price_cents IS NULL OR (take_away_price_cents >= 0 AND take_away_price_cents <= 100000000)),
    CONSTRAINT chk_pos_product_variants_status CHECK (status IN ('active', 'archived'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_variant_location_settings (
    organization_id    BIGINT UNSIGNED NOT NULL,
    variant_id         BIGINT UNSIGNED NOT NULL,
    location_id        BIGINT UNSIGNED NOT NULL,
    price_cents        BIGINT          NULL COMMENT 'Afwijkende prijs; NULL = standaard',
    is_available       TINYINT(1)      NOT NULL DEFAULT 1 COMMENT '0 = uitverkocht',
    updated_at         DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    updated_by_user_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (variant_id, location_id),
    KEY ix_pos_vls_location (organization_id, location_id),
    CONSTRAINT fk_pos_vls_variant FOREIGN KEY (organization_id, variant_id)
        REFERENCES POS_product_variants (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_vls_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_vls_user FOREIGN KEY (organization_id, updated_by_user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_vls_price CHECK (price_cents IS NULL OR (price_cents >= 0 AND price_cents <= 100000000))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
