-- Sprint 2: afdelingen (bar, keuken, ...) en categorieën. Ontwerp: docs/datamodel/sprint-2-voorstel.md.
-- "Geen eigen ouder" en "maximaal één niveau" worden in de code bewaakt (CHECK op een
-- AUTO_INCREMENT-kolom is in MySQL 8 niet toegestaan).

CREATE TABLE POS_production_areas (
    id              BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED   NOT NULL,
    name            VARCHAR(50)       NOT NULL,
    sort_order      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active       TINYINT(1)        NOT NULL DEFAULT 1,
    created_at      DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at      DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_production_areas_org_id (organization_id, id),
    UNIQUE KEY uq_pos_production_areas_org_name (organization_id, name),
    CONSTRAINT fk_pos_production_areas_organization FOREIGN KEY (organization_id)
        REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Standaardafdelingen voor bestaande organisaties.
INSERT INTO POS_production_areas (organization_id, name, sort_order) SELECT id, 'Bar', 1 FROM POS_organizations;
INSERT INTO POS_production_areas (organization_id, name, sort_order) SELECT id, 'Keuken', 2 FROM POS_organizations;

CREATE TABLE POS_categories (
    id              BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED   NOT NULL,
    parent_id       BIGINT UNSIGNED   NULL COMMENT 'Eén niveau subcategorie',
    name            VARCHAR(60)       NOT NULL,
    color           CHAR(7)           NOT NULL DEFAULT '#14532D',
    sort_order      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active       TINYINT(1)        NOT NULL DEFAULT 1,
    created_at      DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at      DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_categories_org_id (organization_id, id),
    KEY ix_pos_categories_org_parent (organization_id, parent_id, sort_order),
    CONSTRAINT fk_pos_categories_organization FOREIGN KEY (organization_id)
        REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_categories_parent FOREIGN KEY (organization_id, parent_id)
        REFERENCES POS_categories (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_categories_color CHECK (color REGEXP '^#[0-9A-Fa-f]{6}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
