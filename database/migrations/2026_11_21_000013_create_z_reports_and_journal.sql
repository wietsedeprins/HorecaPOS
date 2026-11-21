-- Sprint 4: Z-rapporten (E11) en het financieel journaal met SHA-256-hashketen (E12).
-- hash = SHA-256(prev_hash | location_id | seq | type | payload); eerste prev_hash = 64 nullen.

CREATE TABLE POS_journal_heads (
    location_id     BIGINT UNSIGNED NOT NULL,
    organization_id BIGINT UNSIGNED NOT NULL,
    last_seq        INT UNSIGNED    NOT NULL DEFAULT 0,
    last_hash       CHAR(64)        NOT NULL,
    PRIMARY KEY (location_id),
    CONSTRAINT fk_pos_journal_heads_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_fiscal_journal (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    location_id     BIGINT UNSIGNED NOT NULL,
    seq             INT UNSIGNED    NOT NULL,
    type            VARCHAR(32)     NOT NULL,
    entity_id       BIGINT UNSIGNED NULL,
    payload         MEDIUMTEXT      NOT NULL COMMENT 'Canonieke JSON',
    prev_hash       CHAR(64)        NOT NULL,
    hash            CHAR(64)        NOT NULL,
    created_at      DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_fiscal_journal_seq (location_id, seq),
    KEY ix_pos_fiscal_journal_type (organization_id, location_id, type),
    CONSTRAINT fk_pos_fiscal_journal_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_z_reports (
    id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id      BIGINT UNSIGNED NOT NULL,
    location_id          BIGINT UNSIGNED NOT NULL,
    number               INT UNSIGNED    NOT NULL,
    business_date        DATE            NOT NULL,
    from_seq             INT UNSIGNED    NOT NULL COMMENT 'Eerste journaalpositie in dit rapport',
    to_seq               INT UNSIGNED    NOT NULL COMMENT 'Positie van dit rapport zelf',
    totals               MEDIUMTEXT      NOT NULL COMMENT 'JSON-momentopname',
    created_by_user_id   BIGINT UNSIGNED NOT NULL,
    created_by_device_id BIGINT UNSIGNED NULL,
    created_at           DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_z_reports_org_id (organization_id, id),
    UNIQUE KEY uq_pos_z_reports_number (location_id, number),
    UNIQUE KEY uq_pos_z_reports_day (location_id, business_date),
    CONSTRAINT fk_pos_z_reports_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_z_reports_user FOREIGN KEY (organization_id, created_by_user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fiscale modus per vestiging (E1). Alleen 'none' tot HorecaPOS GKS 2.0-gecertificeerd is.
ALTER TABLE POS_locations
    ADD COLUMN fiscal_mode VARCHAR(16) NOT NULL DEFAULT 'none' COMMENT 'none = geen geldig btw-kasticket' AFTER business_day_starts_at,
    ADD CONSTRAINT chk_pos_locations_fiscal_mode CHECK (fiscal_mode IN ('none'));
