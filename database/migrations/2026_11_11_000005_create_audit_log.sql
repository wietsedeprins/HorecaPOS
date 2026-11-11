-- Sprint 1: audit-log (append-only: de code voert hier nooit UPDATE of DELETE op uit).
-- actor_* zijn bewust geen foreign keys: de log mag nooit een andere wijziging blokkeren.

CREATE TABLE POS_audit_log (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id BIGINT UNSIGNED NOT NULL,
    location_id     BIGINT UNSIGNED NULL,
    occurred_at     DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    actor_user_id   BIGINT UNSIGNED NULL,
    actor_device_id BIGINT UNSIGNED NULL,
    action          VARCHAR(64)     NOT NULL,
    subject_type    VARCHAR(32)     NULL,
    subject_id      BIGINT UNSIGNED NULL,
    details         JSON            NULL COMMENT 'Nooit wachtwoorden, PIN''s of tokens',
    PRIMARY KEY (id),
    KEY ix_pos_audit_org_time (organization_id, occurred_at),
    KEY ix_pos_audit_org_actor_time (organization_id, actor_user_id, occurred_at),
    KEY ix_pos_audit_subject (subject_type, subject_id),
    CONSTRAINT fk_pos_audit_organization FOREIGN KEY (organization_id)
        REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
