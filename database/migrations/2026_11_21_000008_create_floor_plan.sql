-- Sprint 3: zaalplan (zones en tafels), wisseluur van de bedrijfsdag, afdelingen per keukenscherm.
-- Ontwerp: docs/datamodel/sprint-3-voorstel.md (goedgekeurd D1-D12).

ALTER TABLE POS_locations
    ADD COLUMN business_day_starts_at TIME NOT NULL DEFAULT '05:00:00' COMMENT 'Bedrijfsdag wisselt om dit uur (lokale tijd)' AFTER staff_auto_lock_seconds;

CREATE TABLE POS_floor_areas (
    id              BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED   NOT NULL,
    location_id     BIGINT UNSIGNED   NOT NULL,
    name            VARCHAR(40)       NOT NULL,
    sort_order      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active       TINYINT(1)        NOT NULL DEFAULT 1,
    created_at      DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at      DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_floor_areas_org_id (organization_id, id),
    UNIQUE KEY uq_pos_floor_areas_location_name (location_id, name),
    CONSTRAINT fk_pos_floor_areas_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Standaardzone voor bestaande vestigingen.
INSERT INTO POS_floor_areas (organization_id, location_id, name, sort_order) SELECT organization_id, id, 'Zaal', 1 FROM POS_locations;

CREATE TABLE POS_tables (
    id              BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED   NOT NULL,
    location_id     BIGINT UNSIGNED   NOT NULL,
    floor_area_id   BIGINT UNSIGNED   NOT NULL,
    name            VARCHAR(20)       NOT NULL,
    seats           TINYINT UNSIGNED  NOT NULL DEFAULT 4,
    pos_x           SMALLINT UNSIGNED NULL,
    pos_y           SMALLINT UNSIGNED NULL,
    width           SMALLINT UNSIGNED NULL,
    height          SMALLINT UNSIGNED NULL,
    sort_order      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active       TINYINT(1)        NOT NULL DEFAULT 1,
    created_at      DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at      DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_tables_org_id (organization_id, id),
    UNIQUE KEY uq_pos_tables_location_name (location_id, name),
    KEY ix_pos_tables_area (organization_id, floor_area_id, sort_order),
    CONSTRAINT fk_pos_tables_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_tables_area FOREIGN KEY (organization_id, floor_area_id)
        REFERENCES POS_floor_areas (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_tables_seats CHECK (seats BETWEEN 1 AND 99)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Welke afdelingen een keukenscherm toont (geen rijen = alle afdelingen).
CREATE TABLE POS_device_production_areas (
    organization_id    BIGINT UNSIGNED NOT NULL,
    device_id          BIGINT UNSIGNED NOT NULL,
    production_area_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (device_id, production_area_id),
    CONSTRAINT fk_pos_dpa_device FOREIGN KEY (organization_id, device_id)
        REFERENCES POS_devices (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_dpa_area FOREIGN KEY (organization_id, production_area_id)
        REFERENCES POS_production_areas (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
