-- Alle tabellen van HorecaPOS hebben het voorvoegsel POS_ (hoofdletters; MariaDB op Linux is hoofdlettergevoelig).
-- Technische migratieregistratie.
-- Houdt bij welke migraties zijn uitgevoerd, met checksum ter controle op wijzigingen achteraf.
-- Functionele tabellen volgen pas in Sprint 1, na review van het datamodel.

CREATE TABLE IF NOT EXISTS POS_schema_migrations (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    version      VARCHAR(191) NOT NULL COMMENT 'Bestandsnaam zonder .sql',
    checksum     CHAR(64)     NOT NULL COMMENT 'SHA-256 van het migratiebestand',
    batch        INT UNSIGNED NOT NULL COMMENT 'Uitvoeringsronde',
    execution_ms INT UNSIGNED NOT NULL DEFAULT 0,
    applied_by   VARCHAR(16)  NOT NULL DEFAULT 'cli' COMMENT 'cli of manual (phpMyAdmin)',
    applied_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_schema_migrations_version (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
