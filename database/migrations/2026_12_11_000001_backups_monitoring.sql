-- Sprint 20 (A, B): automatische back-up en bewaking.
-- POS_backups: één rij per back-up. Een back-up wordt in kleine stappen gemaakt (geen cron nodig,
-- elke stap duurt hoogstens ± 1 seconde); de plaats waar hij gebleven is, staat in `state`.
-- Het bestand zelf staat in storage/backups/ (geen webtoegang) en wordt alleen via platformbeheer
-- gedownload.
-- POS_error_events: onverwachte fouten (HTTP 500) en mislukte taken, gegroepeerd per plaats in de
-- code. Bewust zonder foutboodschap, invoer of gebruikersgegevens: alleen klasse, bestand en regel,
-- de route (met getallen en lange codes vervangen) en tellers.

CREATE TABLE POS_backups (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    status           VARCHAR(8)      NOT NULL DEFAULT 'running',
    trigger_type     VARCHAR(8)      NOT NULL DEFAULT 'auto' COMMENT 'auto (taak) of manual (platformbeheer)',
    platform_user_id BIGINT UNSIGNED NULL,
    file_name        VARCHAR(80)     NOT NULL,
    state            LONGTEXT        NULL COMMENT 'Voortgang (tabel, laatste sleutel) zolang de back-up loopt',
    table_count      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    row_count        BIGINT UNSIGNED NOT NULL DEFAULT 0,
    size_bytes       BIGINT UNSIGNED NOT NULL DEFAULT 0,
    sha256           CHAR(64)        NULL,
    error_code       VARCHAR(40)     NULL,
    started_at       DATETIME(3)     NOT NULL,
    updated_at       DATETIME(3)     NOT NULL,
    finished_at      DATETIME(3)     NULL,
    removed_at       DATETIME(3)     NULL COMMENT 'Bestand verwijderd (bewaartermijn)',
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_backups_file (file_name),
    KEY ix_pos_backups_status (status, started_at),
    CONSTRAINT fk_pos_backups_platform_user FOREIGN KEY (platform_user_id) REFERENCES POS_platform_users (id),
    CONSTRAINT chk_pos_backups_status CHECK (status IN ('running', 'done', 'failed')),
    CONSTRAINT chk_pos_backups_trigger CHECK (trigger_type IN ('auto', 'manual'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_error_events (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    fingerprint     CHAR(40)        NOT NULL COMMENT 'sha1 van soort, klasse, bestand, regel en route',
    kind            VARCHAR(8)      NOT NULL COMMENT 'request of task',
    exception_class VARCHAR(150)    NOT NULL,
    location        VARCHAR(190)    NOT NULL COMMENT 'Bestand:regel, relatief aan de installatie',
    method          VARCHAR(8)      NULL,
    route           VARCHAR(190)    NULL COMMENT 'Pad met getallen en lange codes vervangen; taaknaam bij een taak',
    occurrences     INT UNSIGNED    NOT NULL DEFAULT 1,
    notified_count  INT UNSIGNED    NOT NULL DEFAULT 0 COMMENT 'Aantal op het moment van de laatste e-mail',
    last_reference  VARCHAR(16)     NULL COMMENT 'Referentiecode van de laatste keer (staat ook in het logbestand)',
    first_seen_at   DATETIME(3)     NOT NULL,
    last_seen_at    DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_error_events_fingerprint (fingerprint),
    KEY ix_pos_error_events_last (last_seen_at),
    CONSTRAINT chk_pos_error_events_kind CHECK (kind IN ('request', 'task'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
