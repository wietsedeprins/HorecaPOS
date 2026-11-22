-- Sprint 7: betaalterminal (goedgekeurd H1–H12). De kassa stuurt het bedrag via de cloud-API van de
-- betaalaanbieder (SumUp) naar de terminal; het ticket wordt pas gemaakt na "betaald" (§ 4 van het
-- voorstel). Een simulator ("oefenterminal") werkt zonder aanbieder, om te testen en te oefenen.

-- Aanbieder per organisatie. Geheimen versleuteld (SecretBox, H10); nooit terug te lezen.
CREATE TABLE POS_payment_providers (
    id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id        BIGINT UNSIGNED NOT NULL,
    provider               VARCHAR(16)     NOT NULL,
    merchant_code          VARCHAR(32)     NULL,
    api_key_encrypted      VARBINARY(512)  NULL COMMENT 'nonce + versleutelde API-sleutel',
    affiliate_app_id       VARCHAR(100)    NULL,
    affiliate_key_encrypted VARBINARY(512) NULL COMMENT 'nonce + versleutelde affiliate key',
    webhook_token_hash     CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'sha256 van het geheim in de webhook-URL (opzoeken)',
    webhook_token_encrypted VARBINARY(128) NOT NULL COMMENT 'Zelfde geheim versleuteld (om de URL mee te sturen)',
    is_active              TINYINT(1)      NOT NULL DEFAULT 1,
    created_at             DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at             DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_payment_providers_org_id (organization_id, id),
    UNIQUE KEY uq_pos_payment_providers_org_provider (organization_id, provider),
    UNIQUE KEY uq_pos_payment_providers_webhook (webhook_token_hash),
    CONSTRAINT fk_pos_payment_providers_org FOREIGN KEY (organization_id)
        REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_payment_providers_provider CHECK (provider IN ('sumup', 'simulator'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Terminals (bij SumUp: "readers"), per vestiging.
CREATE TABLE POS_payment_terminals (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    location_id     BIGINT UNSIGNED NOT NULL,
    provider_id     BIGINT UNSIGNED NOT NULL,
    external_id     VARCHAR(64)     NOT NULL COMMENT 'Reader-id bij de aanbieder',
    name            VARCHAR(60)     NOT NULL,
    status          VARCHAR(12)     NOT NULL DEFAULT 'processing' COMMENT 'Koppelstatus bij de aanbieder',
    is_active       TINYINT(1)      NOT NULL DEFAULT 1,
    created_at      DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at      DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_payment_terminals_org_id (organization_id, id),
    UNIQUE KEY uq_pos_payment_terminals_external (provider_id, external_id),
    CONSTRAINT fk_pos_payment_terminals_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_payment_terminals_provider FOREIGN KEY (organization_id, provider_id)
        REFERENCES POS_payment_providers (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_payment_terminals_status CHECK (status IN ('unknown', 'processing', 'paired', 'expired'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Welke terminal hoort bij welk kassatoestel (H2). Meerdere toestellen mogen één terminal delen.
ALTER TABLE POS_devices
    ADD COLUMN payment_terminal_id BIGINT UNSIGNED NULL AFTER type,
    ADD CONSTRAINT fk_pos_devices_payment_terminal FOREIGN KEY (organization_id, payment_terminal_id)
        REFERENCES POS_payment_terminals (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT;

-- Elke betaling (en terugbetaling) via een terminal. Hangt pas na "betaald" aan een ticket, in
-- dezelfde transactie als het ticket; een betaling kan nooit aan twee tickets hangen (H7).
CREATE TABLE POS_terminal_payments (
    id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid                    BINARY(16)      NOT NULL COMMENT 'Door de kassa gekozen; idempotent',
    organization_id         BIGINT UNSIGNED NOT NULL,
    location_id             BIGINT UNSIGNED NOT NULL,
    terminal_id             BIGINT UNSIGNED NOT NULL,
    device_id               BIGINT UNSIGNED NOT NULL,
    user_id                 BIGINT UNSIGNED NOT NULL,
    kind                    VARCHAR(8)      NOT NULL DEFAULT 'sale',
    refund_of_id            BIGINT UNSIGNED NULL,
    amount_cents            BIGINT          NOT NULL COMMENT 'Zonder fooi',
    tip_cents               BIGINT          NOT NULL DEFAULT 0,
    status                  VARCHAR(10)     NOT NULL DEFAULT 'pending',
    provider_checkout_id    VARCHAR(64)     NULL,
    provider_client_txn_id  VARCHAR(64)     NULL,
    provider_transaction_id VARCHAR(64)     NULL COMMENT 'Nodig om terug te betalen',
    provider_reference      VARCHAR(40)     NULL COMMENT 'Transactiecode, op het ticket',
    failure_reason          VARCHAR(200)    NULL,
    cancel_requested_at     DATETIME(3)     NULL,
    checked_at              DATETIME(3)     NULL COMMENT 'Laatste keer status gevraagd aan de aanbieder',
    completed_at            DATETIME(3)     NULL,
    ticket_id               BIGINT UNSIGNED NULL,
    resolved_at             DATETIME(3)     NULL COMMENT 'Betaald zonder ticket: afgehandeld in beheer',
    resolved_by_user_id     BIGINT UNSIGNED NULL,
    resolution_note         VARCHAR(200)    NULL,
    created_at              DATETIME(3)     NOT NULL,
    updated_at              DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    open_terminal_id        BIGINT UNSIGNED AS (IF(status = 'pending', terminal_id, NULL)) STORED COMMENT 'Max. 1 lopende betaling per terminal',
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_terminal_payments_org_id (organization_id, id),
    UNIQUE KEY uq_pos_terminal_payments_uuid (uuid),
    UNIQUE KEY uq_pos_terminal_payments_open (open_terminal_id),
    KEY ix_pos_terminal_payments_ticket (organization_id, ticket_id),
    KEY ix_pos_terminal_payments_client_txn (provider_client_txn_id),
    KEY ix_pos_terminal_payments_unattached (organization_id, location_id, status, ticket_id),
    CONSTRAINT fk_pos_terminal_payments_terminal FOREIGN KEY (organization_id, terminal_id)
        REFERENCES POS_payment_terminals (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_terminal_payments_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_terminal_payments_device FOREIGN KEY (organization_id, device_id)
        REFERENCES POS_devices (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_terminal_payments_ticket FOREIGN KEY (organization_id, ticket_id)
        REFERENCES POS_tickets (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_terminal_payments_refund_of FOREIGN KEY (organization_id, refund_of_id)
        REFERENCES POS_terminal_payments (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_terminal_payments_kind CHECK (kind IN ('sale', 'refund') AND (kind = 'refund') = (refund_of_id IS NOT NULL)),
    CONSTRAINT chk_pos_terminal_payments_status CHECK (status IN ('pending', 'succeeded', 'failed', 'cancelled', 'expired')),
    CONSTRAINT chk_pos_terminal_payments_amounts CHECK (amount_cents > 0 AND tip_cents >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kaartbetaling op een ticket ← terminalbetaling (één op één).
ALTER TABLE POS_ticket_payments
    ADD COLUMN terminal_payment_id BIGINT UNSIGNED NULL AFTER reference,
    ADD UNIQUE KEY uq_pos_ticket_payments_terminal (terminal_payment_id),
    ADD CONSTRAINT fk_pos_ticket_payments_terminal FOREIGN KEY (organization_id, terminal_payment_id)
        REFERENCES POS_terminal_payments (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT;

INSERT IGNORE INTO POS_role_permissions (role_id, permission)
    SELECT id, 'terminals.manage' FROM POS_roles WHERE code IN ('owner', 'manager');
