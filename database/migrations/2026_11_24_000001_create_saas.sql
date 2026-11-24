-- Sprint 10: HorecaPOS als dienst (N1–N13).
--  * betaalterminal via Mollie (point of sale) naast SumUp en de oefenterminal (N13);
--  * abonnement per organisatie (proef 15 dagen, € 20/maand via Mollie; "gratis" mogelijk);
--  * e-mail (wachtwoord vergeten, aanmelden met bevestiging) via een wachtrij;
--  * platformbeheer met eigen accounts en tijdelijke toegang voor ondersteuning;
--  * achtergrondtaken met vergrendeling (cron of opportunistisch).

-- ---- N13: Mollie als terminal-aanbieder
ALTER TABLE POS_payment_providers
    DROP CONSTRAINT chk_pos_payment_providers_provider,
    ADD CONSTRAINT chk_pos_payment_providers_provider CHECK (provider IN ('sumup', 'simulator', 'mollie'));

-- ---- abonnement (één rij per organisatie)
CREATE TABLE POS_subscriptions (
    organization_id        BIGINT UNSIGNED NOT NULL,
    price_cents            INT UNSIGNED    NOT NULL DEFAULT 2000,
    trial_ends_at          DATETIME(3)     NOT NULL,
    complimentary          TINYINT(1)      NOT NULL DEFAULT 0 COMMENT '1 = gratis (door platformbeheer)',
    mollie_customer_id     VARCHAR(40)     NULL,
    mollie_mandate_id      VARCHAR(40)     NULL,
    mollie_subscription_id VARCHAR(40)     NULL,
    paid_until             DATETIME(3)     NULL COMMENT 'Betaald tot (UTC)',
    payment_failed_at      DATETIME(3)     NULL COMMENT 'Laatste mislukte betaling sinds paid_until',
    cancelled_at           DATETIME(3)     NULL COMMENT 'Opgezegd: geen nieuwe betalingen; lezen en export blijven',
    delete_after           DATETIME(3)     NULL COMMENT 'Opgezegd + 90 dagen',
    blocked_at             DATETIME(3)     NULL COMMENT 'Geblokkeerd door platformbeheer (misbruik)',
    blocked_reason         VARCHAR(200)    NULL,
    exported_at            DATETIME(3)     NULL COMMENT 'Laatste volledige export door de eigenaar (voorwaarde voor nulstellen)',
    created_at             DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at             DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (organization_id),
    CONSTRAINT fk_pos_subscriptions_org FOREIGN KEY (organization_id) REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bestaande organisaties (van vóór de SaaS-versie) zijn gratis; de uitbater kan dat later herzien.
INSERT INTO POS_subscriptions (organization_id, trial_ends_at, complimentary)
SELECT id, UTC_TIMESTAMP(3), 1 FROM POS_organizations;

CREATE TABLE POS_billing_payments (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id   BIGINT UNSIGNED NOT NULL,
    mollie_payment_id VARCHAR(40)     NOT NULL,
    sequence_type     VARCHAR(10)     NOT NULL COMMENT 'first of recurring',
    status            VARCHAR(12)     NOT NULL,
    amount_cents      INT UNSIGNED    NOT NULL,
    paid_at           DATETIME(3)     NULL,
    created_at        DATETIME(3)     NOT NULL,
    updated_at        DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_billing_payments_mollie (mollie_payment_id),
    KEY ix_pos_billing_payments_org (organization_id, id),
    CONSTRAINT fk_pos_billing_payments_org FOREIGN KEY (organization_id) REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_billing_payments_sequence CHECK (sequence_type IN ('first', 'recurring')),
    CONSTRAINT chk_pos_billing_payments_status CHECK (status IN ('open', 'pending', 'authorized', 'paid', 'failed', 'canceled', 'expired'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- e-mail: eenmalige links (alleen de hash) en een wachtrij
CREATE TABLE POS_email_tokens (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    purpose      VARCHAR(12)     NOT NULL COMMENT 'signup of reset',
    token_hash   CHAR(64)        NOT NULL,
    email        VARCHAR(190)    NOT NULL,
    user_id      BIGINT UNSIGNED NULL,
    payload      TEXT            NULL COMMENT 'Aanmelden: versleutelde gegevens (naam, wachtwoordhash)',
    expires_at   DATETIME(3)     NOT NULL,
    used_at      DATETIME(3)     NULL,
    created_at   DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_email_tokens_hash (token_hash),
    KEY ix_pos_email_tokens_email (email, purpose, created_at),
    CONSTRAINT chk_pos_email_tokens_purpose CHECK (purpose IN ('signup', 'reset'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_mail_outbox (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NULL,
    to_email        VARCHAR(190)    NOT NULL,
    subject         VARCHAR(200)    NOT NULL,
    body            TEXT            NOT NULL,
    status          VARCHAR(8)      NOT NULL DEFAULT 'queued',
    attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_error      VARCHAR(200)    NULL,
    created_at      DATETIME(3)     NOT NULL,
    sent_at         DATETIME(3)     NULL,
    PRIMARY KEY (id),
    KEY ix_pos_mail_outbox_status (status, id),
    CONSTRAINT chk_pos_mail_outbox_status CHECK (status IN ('queued', 'sent', 'failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- platformbeheer
CREATE TABLE POS_platform_users (
    id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email                VARCHAR(190)    NOT NULL,
    display_name         VARCHAR(100)    NOT NULL,
    password_hash        VARCHAR(255)    NOT NULL,
    mfa_secret_encrypted TEXT            NULL,
    mfa_confirmed_at     DATETIME(3)     NULL,
    mfa_last_step        BIGINT          NULL,
    status               VARCHAR(10)     NOT NULL DEFAULT 'active',
    session_version      INT UNSIGNED    NOT NULL DEFAULT 1,
    last_login_at        DATETIME(3)     NULL,
    created_at           DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_platform_users_email (email),
    CONSTRAINT chk_pos_platform_users_status CHECK (status IN ('active', 'disabled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_platform_audit (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    platform_user_id BIGINT UNSIGNED NULL,
    organization_id  BIGINT UNSIGNED NULL,
    action           VARCHAR(60)     NOT NULL,
    details          TEXT            NULL,
    occurred_at      DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    KEY ix_pos_platform_audit_org (organization_id, id),
    KEY ix_pos_platform_audit_time (occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tijdelijke toegang (alleen lezen, 24 uur) die een vereniging geeft voor ondersteuning.
CREATE TABLE POS_support_grants (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id    BIGINT UNSIGNED NOT NULL,
    granted_by_user_id BIGINT UNSIGNED NOT NULL,
    reason             VARCHAR(200)    NULL,
    expires_at         DATETIME(3)     NOT NULL,
    revoked_at         DATETIME(3)     NULL,
    created_at         DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    KEY ix_pos_support_grants_org (organization_id, expires_at),
    CONSTRAINT fk_pos_support_grants_org FOREIGN KEY (organization_id) REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- achtergrondtaken (cron of opportunistisch), met vergrendeling
CREATE TABLE POS_task_runs (
    task         VARCHAR(40) NOT NULL,
    last_run_at  DATETIME(3) NULL,
    locked_until DATETIME(3) NULL,
    PRIMARY KEY (task)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
