-- Sprint 5: printen (goedgekeurd F1–F13). Printers, routering (afdeling → printer, toestel →
-- bonprinter) en een wachtrij met printjobs. De server maakt de printbytes (ESC/POS, F2); een
-- lokale print-bridge (toestel van type print_bridge) haalt ze op en levert ze af (F1, F3).

CREATE TABLE POS_printers (
    id                  BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    organization_id     BIGINT UNSIGNED  NOT NULL,
    location_id         BIGINT UNSIGNED  NOT NULL,
    name                VARCHAR(60)      NOT NULL,
    driver              VARCHAR(20)      NOT NULL DEFAULT 'bridge',
    transport           VARCHAR(10)      NOT NULL DEFAULT 'raw' COMMENT 'raw = TCP 9100, epos = ePOS-Print via HTTP',
    address             VARCHAR(100)     NULL COMMENT 'IP of hostnaam in het lokale netwerk, met optionele poort',
    bridge_device_id    BIGINT UNSIGNED  NULL,
    paper_width_mm      TINYINT UNSIGNED NOT NULL DEFAULT 58,
    has_cutter          TINYINT(1)       NOT NULL DEFAULT 0,
    has_drawer          TINYINT(1)       NOT NULL DEFAULT 0,
    fallback_printer_id BIGINT UNSIGNED  NULL,
    is_active           TINYINT(1)       NOT NULL DEFAULT 1,
    last_seen_at        DATETIME(3)      NULL COMMENT 'Laatste geslaagde verbinding volgens de bridge',
    last_status         VARCHAR(16)      NULL,
    last_error          VARCHAR(200)     NULL,
    created_at          DATETIME(3)      NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at          DATETIME(3)      NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_printers_org_id (organization_id, id),
    KEY ix_pos_printers_bridge (organization_id, bridge_device_id),
    CONSTRAINT fk_pos_printers_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_printers_bridge FOREIGN KEY (organization_id, bridge_device_id)
        REFERENCES POS_devices (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_printers_fallback FOREIGN KEY (organization_id, fallback_printer_id)
        REFERENCES POS_printers (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_printers_driver CHECK (driver IN ('bridge')),
    CONSTRAINT chk_pos_printers_transport CHECK (transport IN ('raw', 'epos')),
    CONSTRAINT chk_pos_printers_paper CHECK (paper_width_mm IN (58, 80))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Routering: een afdeling (bar, keuken) → printer met modus scherm/printer/beide (F4), of een
-- kassatoestel → bonprinter met "ticket automatisch afdrukken" (F5).
CREATE TABLE POS_print_routes (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id    BIGINT UNSIGNED NOT NULL,
    production_area_id BIGINT UNSIGNED NULL,
    device_id          BIGINT UNSIGNED NULL,
    printer_id         BIGINT UNSIGNED NULL,
    mode               VARCHAR(10)     NOT NULL COMMENT 'afdeling: screen/printer/both; toestel: manual/auto',
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_print_routes_area (production_area_id),
    UNIQUE KEY uq_pos_print_routes_device (device_id),
    CONSTRAINT fk_pos_print_routes_area FOREIGN KEY (organization_id, production_area_id)
        REFERENCES POS_production_areas (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_print_routes_device FOREIGN KEY (organization_id, device_id)
        REFERENCES POS_devices (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_print_routes_printer FOREIGN KEY (organization_id, printer_id)
        REFERENCES POS_printers (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_print_routes_target CHECK ((production_area_id IS NULL) <> (device_id IS NULL)),
    CONSTRAINT chk_pos_print_routes_mode CHECK (
        (production_area_id IS NOT NULL AND mode IN ('screen', 'printer', 'both'))
        OR (device_id IS NOT NULL AND mode IN ('manual', 'auto')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Wachtrij. Minstens één keer geprint (F7): een geclaimde job zonder bevestiging gaat na de
-- claimtermijn terug naar pending. Afgedrukte jobs worden na 14 dagen opgeruimd (F11).
CREATE TABLE POS_print_jobs (
    id                 BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    organization_id    BIGINT UNSIGNED  NOT NULL,
    location_id        BIGINT UNSIGNED  NOT NULL,
    printer_id         BIGINT UNSIGNED  NOT NULL,
    original_printer_id BIGINT UNSIGNED NULL COMMENT 'Gezet bij uitwijken naar de reserveprinter',
    type               VARCHAR(12)      NOT NULL,
    source_type        VARCHAR(16)      NULL,
    source_id          BIGINT UNSIGNED  NULL,
    is_copy            TINYINT(1)       NOT NULL DEFAULT 0,
    content            MEDIUMTEXT CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'ESC/POS-bytes, base64',
    status             VARCHAR(10)      NOT NULL DEFAULT 'pending',
    attempts           SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    claimed_until      DATETIME(3)      NULL,
    claimed_by         BIGINT UNSIGNED  NULL COMMENT 'Bridge-toestel',
    printed_at         DATETIME(3)      NULL,
    error              VARCHAR(200)     NULL,
    created_by_user_id BIGINT UNSIGNED  NULL,
    created_at         DATETIME(3)      NOT NULL,
    PRIMARY KEY (id),
    KEY ix_pos_print_jobs_queue (printer_id, status, id),
    KEY ix_pos_print_jobs_location (organization_id, location_id, status),
    KEY ix_pos_print_jobs_created (status, created_at),
    CONSTRAINT fk_pos_print_jobs_printer FOREIGN KEY (organization_id, printer_id)
        REFERENCES POS_printers (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_print_jobs_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_print_jobs_type CHECK (type IN ('kitchen', 'void', 'receipt', 'report', 'drawer', 'test')),
    CONSTRAINT chk_pos_print_jobs_status CHECK (status IN ('pending', 'claimed', 'printed', 'failed', 'cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO POS_role_permissions (role_id, permission)
    SELECT id, 'printers.manage' FROM POS_roles WHERE code IN ('owner', 'manager');
