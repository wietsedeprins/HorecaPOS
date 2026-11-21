-- Sprint 2: extra's (keuzegroepen zoals "Cuisson", "Saus", "Extra's") en koppeling aan producten.
-- De btw van een extra volgt die van het product waarbij het gekozen wordt.

CREATE TABLE POS_modifier_groups (
    id              BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED   NOT NULL,
    name            VARCHAR(60)       NOT NULL,
    prompt          VARCHAR(60)       NULL COMMENT 'Vraag op de kassa',
    min_select      TINYINT UNSIGNED  NOT NULL DEFAULT 0,
    max_select      TINYINT UNSIGNED  NOT NULL DEFAULT 1,
    sort_order      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active       TINYINT(1)        NOT NULL DEFAULT 1,
    created_at      DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at      DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_modifier_groups_org_id (organization_id, id),
    CONSTRAINT fk_pos_modifier_groups_organization FOREIGN KEY (organization_id)
        REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_modifier_groups_select CHECK (max_select >= 1 AND max_select >= min_select)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_modifiers (
    id                BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    organization_id   BIGINT UNSIGNED   NOT NULL,
    group_id          BIGINT UNSIGNED   NOT NULL,
    name              VARCHAR(60)       NOT NULL,
    price_delta_cents BIGINT            NOT NULL DEFAULT 0 COMMENT 'Meerprijs incl. btw',
    sort_order        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    status            VARCHAR(16)       NOT NULL DEFAULT 'active',
    created_at        DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at        DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_modifiers_org_id (organization_id, id),
    KEY ix_pos_modifiers_group (organization_id, group_id, status, sort_order),
    CONSTRAINT fk_pos_modifiers_group FOREIGN KEY (organization_id, group_id)
        REFERENCES POS_modifier_groups (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_modifiers_price CHECK (price_delta_cents >= 0 AND price_delta_cents <= 100000000),
    CONSTRAINT chk_pos_modifiers_status CHECK (status IN ('active', 'archived'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_product_modifier_groups (
    organization_id BIGINT UNSIGNED   NOT NULL,
    product_id      BIGINT UNSIGNED   NOT NULL,
    group_id        BIGINT UNSIGNED   NOT NULL,
    sort_order      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (product_id, group_id),
    KEY ix_pos_pmg_group (organization_id, group_id),
    CONSTRAINT fk_pos_pmg_product FOREIGN KEY (organization_id, product_id)
        REFERENCES POS_products (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_pmg_group FOREIGN KEY (organization_id, group_id)
        REFERENCES POS_modifier_groups (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
