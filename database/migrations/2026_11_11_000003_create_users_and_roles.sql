-- Sprint 1: gebruikers, rollen, rechten per rol en rol per vestiging.
-- Samengestelde foreign keys (organization_id, x_id) maken koppelingen tussen
-- verschillende organisaties onmogelijk.

CREATE TABLE POS_users (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id     BIGINT UNSIGNED NOT NULL,
    display_name        VARCHAR(50)     NOT NULL COMMENT 'Naam op de kassategel',
    full_name           VARCHAR(150)    NULL,
    email               VARCHAR(191)    NULL COMMENT 'Alleen voor back-office; kleine letters',
    password_hash       VARCHAR(255)    NULL COMMENT 'NULL = geen back-office-toegang',
    password_changed_at DATETIME(3)     NULL,
    pin_hash            VARCHAR(255)    NULL COMMENT 'Argon2id over HMAC(APP_KEY, PIN); NULL = geen kassatoegang',
    pin_changed_at      DATETIME(3)     NULL,
    session_version     INT UNSIGNED    NOT NULL DEFAULT 1 COMMENT '+1 maakt alle sessies ongeldig',
    status              VARCHAR(16)     NOT NULL DEFAULT 'active',
    last_login_at       DATETIME(3)     NULL,
    disabled_at         DATETIME(3)     NULL,
    created_at          DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at          DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_users_email (email),
    UNIQUE KEY uq_pos_users_org_id (organization_id, id),
    KEY ix_pos_users_org_status (organization_id, status),
    CONSTRAINT fk_pos_users_organization FOREIGN KEY (organization_id)
        REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_users_status CHECK (status IN ('active', 'disabled', 'anonymized'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_roles (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    code            VARCHAR(32)     NOT NULL COMMENT 'owner, manager, waiter, bar, kitchen of eigen code',
    name            VARCHAR(64)     NOT NULL,
    is_system       TINYINT(1)      NOT NULL DEFAULT 0,
    created_at      DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at      DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_roles_org_code (organization_id, code),
    UNIQUE KEY uq_pos_roles_org_id (organization_id, id),
    CONSTRAINT fk_pos_roles_organization FOREIGN KEY (organization_id)
        REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_roles_code CHECK (code REGEXP '^[a-z][a-z0-9_]{1,31}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_role_permissions (
    role_id    BIGINT UNSIGNED NOT NULL,
    permission VARCHAR(64)     NOT NULL COMMENT 'Code uit de permissiecatalogus in de code',
    PRIMARY KEY (role_id, permission),
    CONSTRAINT fk_pos_role_permissions_role FOREIGN KEY (role_id)
        REFERENCES POS_roles (id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_user_location_roles (
    organization_id    BIGINT UNSIGNED NOT NULL,
    user_id            BIGINT UNSIGNED NOT NULL,
    location_id        BIGINT UNSIGNED NOT NULL,
    role_id            BIGINT UNSIGNED NOT NULL,
    created_at         DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    created_by_user_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (user_id, location_id),
    KEY ix_pos_ulr_location_role (organization_id, location_id, role_id),
    CONSTRAINT fk_pos_ulr_user FOREIGN KEY (organization_id, user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_ulr_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_ulr_role FOREIGN KEY (organization_id, role_id)
        REFERENCES POS_roles (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_ulr_created_by FOREIGN KEY (organization_id, created_by_user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
