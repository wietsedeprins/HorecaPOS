-- Sprint 1: gekoppelde toestellen (kassa, tablet, handheld, keukenscherm, print-bridge).
-- Alleen SHA-256-hashes van koppelcodes en apparaattokens worden bewaard.

CREATE TABLE POS_devices (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id    BIGINT UNSIGNED NOT NULL,
    location_id        BIGINT UNSIGNED NOT NULL,
    name               VARCHAR(64)     NOT NULL,
    type               VARCHAR(16)     NOT NULL,
    status             VARCHAR(16)     NOT NULL DEFAULT 'pending',
    pairing_code_hash  CHAR(64)        NULL,
    pairing_expires_at DATETIME(3)     NULL,
    token_hash         CHAR(64)        NULL,
    token_rotated_at   DATETIME(3)     NULL,
    paired_at          DATETIME(3)     NULL,
    paired_by_user_id  BIGINT UNSIGNED NULL COMMENT 'Beheerder die de koppelcode aanmaakte',
    last_seen_at       DATETIME(3)     NULL,
    revoked_at         DATETIME(3)     NULL,
    created_at         DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at         DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_devices_token_hash (token_hash),
    UNIQUE KEY uq_pos_devices_pairing_code_hash (pairing_code_hash),
    UNIQUE KEY uq_pos_devices_org_id (organization_id, id),
    KEY ix_pos_devices_location_status (location_id, status),
    CONSTRAINT fk_pos_devices_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_devices_paired_by FOREIGN KEY (organization_id, paired_by_user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_devices_type CHECK (type IN ('pos', 'tablet', 'handheld', 'kds', 'print_bridge')),
    CONSTRAINT chk_pos_devices_status CHECK (status IN ('pending', 'active', 'revoked'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
