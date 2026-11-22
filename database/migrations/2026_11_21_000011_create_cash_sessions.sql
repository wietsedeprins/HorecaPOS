-- Sprint 4: kassalade per toestel (E8). Eén open lade per toestel, afgedwongen door de database.
-- Bewegingen zijn append-only; het sluiten zet alleen de afsluitvelden van de sessie.

CREATE TABLE POS_cash_sessions (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id     BIGINT UNSIGNED NOT NULL,
    location_id         BIGINT UNSIGNED NOT NULL,
    device_id           BIGINT UNSIGNED NOT NULL,
    status              VARCHAR(16)     NOT NULL DEFAULT 'open',
    open_device_id      BIGINT UNSIGNED AS (IF(status = 'open', device_id, NULL)) STORED COMMENT 'Max. 1 open lade per toestel',
    opening_float_cents BIGINT          NOT NULL,
    opened_by_user_id   BIGINT UNSIGNED NOT NULL,
    opened_at           DATETIME(3)     NOT NULL,
    closed_by_user_id   BIGINT UNSIGNED NULL,
    closed_at           DATETIME(3)     NULL,
    expected_cents      BIGINT          NULL COMMENT 'Volgens de bewegingen',
    counted_cents       BIGINT          NULL COMMENT 'Geteld bij het sluiten',
    difference_cents    BIGINT          NULL COMMENT 'Geteld - verwacht',
    counts              TEXT            NULL COMMENT 'JSON: telling per munt/biljet (optioneel)',
    note                VARCHAR(200)    NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_cash_sessions_org_id (organization_id, id),
    UNIQUE KEY uq_pos_cash_sessions_open_device (open_device_id),
    KEY ix_pos_cash_sessions_location (organization_id, location_id, status),
    CONSTRAINT fk_pos_cash_sessions_location FOREIGN KEY (organization_id, location_id)
        REFERENCES POS_locations (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_cash_sessions_device FOREIGN KEY (organization_id, device_id)
        REFERENCES POS_devices (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_cash_sessions_opened_by FOREIGN KEY (organization_id, opened_by_user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_cash_sessions_status CHECK (status IN ('open', 'closed')),
    CONSTRAINT chk_pos_cash_sessions_float CHECK (opening_float_cents >= 0),
    CONSTRAINT chk_pos_cash_sessions_closed CHECK ((status = 'closed') = (closed_at IS NOT NULL AND counted_cents IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_cash_movements (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    cash_session_id BIGINT UNSIGNED NOT NULL,
    type            VARCHAR(16)     NOT NULL,
    amount_cents    BIGINT          NOT NULL COMMENT 'In de lade (+) of eruit (-)',
    ticket_id       BIGINT UNSIGNED NULL,
    reason          VARCHAR(120)    NULL,
    user_id         BIGINT UNSIGNED NOT NULL,
    created_at      DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    KEY ix_pos_cash_movements_session (organization_id, cash_session_id),
    CONSTRAINT fk_pos_cash_movements_session FOREIGN KEY (organization_id, cash_session_id)
        REFERENCES POS_cash_sessions (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_cash_movements_user FOREIGN KEY (organization_id, user_id)
        REFERENCES POS_users (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_cash_movements_type CHECK (type IN ('opening_float', 'sale', 'refund', 'paid_in', 'paid_out', 'no_sale')),
    CONSTRAINT chk_pos_cash_movements_sign CHECK (
        (type IN ('opening_float', 'sale', 'paid_in') AND amount_cents >= 0)
        OR (type IN ('refund', 'paid_out') AND amount_cents <= 0)
        OR (type = 'no_sale' AND amount_cents = 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
