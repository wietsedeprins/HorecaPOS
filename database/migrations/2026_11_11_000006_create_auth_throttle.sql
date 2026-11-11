-- Sprint 1: rate limiting voor aanmelden, PIN en koppelen (zonder Redis, zonder cron).
-- throttle_key is een SHA-256-hash; e-mailadressen en IP-adressen staan er nooit leesbaar in.

CREATE TABLE POS_auth_throttle (
    throttle_key      CHAR(64)          NOT NULL,
    attempts          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME(3)       NOT NULL,
    locked_until      DATETIME(3)       NULL,
    updated_at        DATETIME(3)       NOT NULL,
    PRIMARY KEY (throttle_key),
    KEY ix_pos_auth_throttle_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
