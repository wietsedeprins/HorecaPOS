-- Sprint 1: organisaties (uitbaters/klanten) en vestigingen.
-- Ontwerp: docs/datamodel/sprint-1-voorstel.md (goedgekeurd).

CREATE TABLE POS_organizations (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name            VARCHAR(150) NOT NULL COMMENT 'Handelsnaam',
    legal_name      VARCHAR(200) NULL,
    vat_number      VARCHAR(20)  NULL COMMENT 'Genormaliseerd, bv. BE0123456789',
    country_code    CHAR(2)      NOT NULL DEFAULT 'BE',
    default_locale  VARCHAR(10)  NOT NULL DEFAULT 'nl_BE',
    timezone        VARCHAR(64)  NOT NULL DEFAULT 'Europe/Brussels',
    status          VARCHAR(16)  NOT NULL DEFAULT 'active',
    created_at      DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at      DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    KEY ix_pos_organizations_status (status),
    CONSTRAINT chk_pos_organizations_status CHECK (status IN ('active', 'suspended'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_locations (
    id                      BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    organization_id         BIGINT UNSIGNED   NOT NULL,
    name                    VARCHAR(150)      NOT NULL,
    street                  VARCHAR(150)      NULL,
    postal_code             VARCHAR(10)       NULL,
    city                    VARCHAR(100)      NULL,
    establishment_number    VARCHAR(20)       NULL COMMENT 'Vestigingseenheidsnummer (KBO)',
    timezone                VARCHAR(64)       NOT NULL DEFAULT 'Europe/Brussels',
    currency                CHAR(3)           NOT NULL DEFAULT 'EUR',
    staff_auto_lock_seconds SMALLINT UNSIGNED NOT NULL DEFAULT 60,
    status                  VARCHAR(16)       NOT NULL DEFAULT 'active',
    created_at              DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at              DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_locations_org_id (organization_id, id),
    UNIQUE KEY uq_pos_locations_org_name (organization_id, name),
    CONSTRAINT fk_pos_locations_organization FOREIGN KEY (organization_id)
        REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_locations_status CHECK (status IN ('active', 'closed')),
    CONSTRAINT chk_pos_locations_auto_lock CHECK (staff_auto_lock_seconds BETWEEN 10 AND 3600)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
