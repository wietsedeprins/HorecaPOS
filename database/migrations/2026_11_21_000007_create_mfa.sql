-- Sprint 3: tweestapsverificatie (TOTP, RFC 6238) voor de back-office.
-- Het geheim staat versleuteld (libsodium secretbox, sleutel afgeleid van APP_KEY);
-- herstelcodes alleen als HMAC-SHA256-hash.

CREATE TABLE POS_user_mfa (
    user_id          BIGINT UNSIGNED NOT NULL,
    organization_id  BIGINT UNSIGNED NOT NULL,
    secret_encrypted VARBINARY(128)  NOT NULL COMMENT 'nonce + versleuteld TOTP-geheim',
    confirmed_at     DATETIME(3)     NULL COMMENT 'NULL = instelling nog niet bevestigd',
    last_used_step   BIGINT UNSIGNED NULL COMMENT 'Laatst gebruikte tijdstap (geen hergebruik)',
    created_at       DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at       DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (user_id),
    CONSTRAINT fk_pos_user_mfa_user FOREIGN KEY (organization_id, user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_user_recovery_codes (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    user_id         BIGINT UNSIGNED NOT NULL,
    code_hash       CHAR(64)        NOT NULL,
    used_at         DATETIME(3)     NULL,
    created_at      DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_user_recovery_codes_hash (code_hash),
    KEY ix_pos_user_recovery_codes_user (organization_id, user_id),
    CONSTRAINT fk_pos_user_recovery_codes_user FOREIGN KEY (organization_id, user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
