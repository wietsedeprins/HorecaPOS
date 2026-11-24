-- Sprint 12: ledenbeheer (Q1–Q7).
--  Q1 leden met zo weinig mogelijk gegevens; uitschrijven = anonimiseren (ook automatisch na 2 jaar);
--  Q3 lid aan een bestelling en een ticket; ledenprijs alleen voor een geldig lid;
--  Q4 lidkaart met QR-code (willekeurige code: versleuteld bewaard + hash om op te zoeken);
--  Q5 lidgeld via de kassa verlengt "lid tot" tot het einde van het seizoen;
--  Q6 digitale drankkaart: saldo in vakjes per lid, met een append-only logboek.

ALTER TABLE POS_organizations
    ADD COLUMN members_required       TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = ledenprijs alleen met een gekozen lid',
    ADD COLUMN member_season_end      CHAR(5)    NOT NULL DEFAULT '08-31' COMMENT 'Einde van het seizoen (MM-DD)',
    ADD COLUMN member_digital_tokens  TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = drankkaart op het saldo van het lid',
    ADD CONSTRAINT chk_pos_organizations_season CHECK (member_season_end REGEXP '^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$');

CREATE TABLE POS_members (
    id                  BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    organization_id     BIGINT UNSIGNED   NOT NULL,
    number              INT UNSIGNED      NOT NULL COMMENT 'Lidnummer, uniek per vereniging',
    first_name          VARCHAR(60)       NOT NULL,
    last_name           VARCHAR(80)       NOT NULL,
    email               VARCHAR(190)      NULL,
    phone               VARCHAR(30)       NULL,
    birth_year          SMALLINT UNSIGNED NULL,
    note                VARCHAR(300)      NULL,
    member_since        DATE              NOT NULL,
    valid_until         DATE              NULL COMMENT 'Lid tot en met; NULL = (nog) geen lidgeld',
    status              VARCHAR(10)       NOT NULL DEFAULT 'active',
    left_at             DATETIME(3)       NULL,
    anonymized_at       DATETIME(3)       NULL,
    card_token_hash     CHAR(64)          NULL COMMENT 'SHA-256 van de code op de lidkaart',
    card_token_encrypted TEXT             NULL COMMENT 'Code van de lidkaart, versleuteld (om opnieuw af te drukken)',
    token_balance       INT               NOT NULL DEFAULT 0 COMMENT 'Digitale drankkaart: vakjes',
    created_at          DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at          DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_members_org_id (organization_id, id),
    UNIQUE KEY uq_pos_members_number (organization_id, number),
    UNIQUE KEY uq_pos_members_card (card_token_hash),
    KEY ix_pos_members_name (organization_id, last_name, first_name),
    KEY ix_pos_members_valid (organization_id, valid_until),
    CONSTRAINT fk_pos_members_org FOREIGN KEY (organization_id) REFERENCES POS_organizations (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_members_status CHECK (status IN ('active', 'left', 'anonymized')),
    CONSTRAINT chk_pos_members_balance CHECK (token_balance >= 0),
    CONSTRAINT chk_pos_members_birth CHECK (birth_year IS NULL OR birth_year BETWEEN 1900 AND 2100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Logboek van de digitale drankkaart (append-only): opladen, betalen, terugbetalen, correctie.
CREATE TABLE POS_member_token_movements (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id  BIGINT UNSIGNED NOT NULL,
    member_id        BIGINT UNSIGNED NOT NULL,
    kind             VARCHAR(12)     NOT NULL,
    tokens           INT             NOT NULL COMMENT 'Positief = erbij, negatief = eraf',
    balance_after    INT             NOT NULL,
    ticket_id        BIGINT UNSIGNED NULL,
    user_id          BIGINT UNSIGNED NULL,
    device_id        BIGINT UNSIGNED NULL,
    reason           VARCHAR(200)    NULL,
    created_at       DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    KEY ix_pos_member_token_movements_member (organization_id, member_id, id),
    KEY ix_pos_member_token_movements_ticket (organization_id, ticket_id),
    CONSTRAINT fk_pos_member_token_movements_member FOREIGN KEY (organization_id, member_id)
        REFERENCES POS_members (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_member_token_movements_ticket FOREIGN KEY (organization_id, ticket_id)
        REFERENCES POS_tickets (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_member_token_movements_kind CHECK (kind IN ('topup', 'payment', 'refund', 'correction')),
    CONSTRAINT chk_pos_member_token_movements_after CHECK (balance_after >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lidgeld via de kassa (Q5): wat de betaling verlengde, om bij een terugbetaling terug te draaien.
CREATE TABLE POS_member_fees (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id    BIGINT UNSIGNED NOT NULL,
    member_id          BIGINT UNSIGNED NOT NULL,
    ticket_id          BIGINT UNSIGNED NOT NULL,
    amount_cents       INT             NOT NULL,
    season_end         DATE            NOT NULL COMMENT 'Seizoen waarvoor betaald (einddatum)',
    valid_until_before DATE            NULL,
    valid_until_after  DATE            NOT NULL,
    refunded_at        DATETIME(3)     NULL,
    created_at         DATETIME(3)     NOT NULL,
    PRIMARY KEY (id),
    KEY ix_pos_member_fees_member (organization_id, member_id, id),
    KEY ix_pos_member_fees_ticket (organization_id, ticket_id),
    KEY ix_pos_member_fees_season (organization_id, season_end),
    CONSTRAINT fk_pos_member_fees_member FOREIGN KEY (organization_id, member_id)
        REFERENCES POS_members (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_pos_member_fees_ticket FOREIGN KEY (organization_id, ticket_id)
        REFERENCES POS_tickets (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE POS_products
    ADD COLUMN is_membership TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = lidgeld (verlengt het lidmaatschap)';

ALTER TABLE POS_orders
    ADD COLUMN member_id BIGINT UNSIGNED NULL AFTER is_member,
    ADD KEY ix_pos_orders_member (organization_id, member_id),
    ADD CONSTRAINT fk_pos_orders_member FOREIGN KEY (organization_id, member_id)
        REFERENCES POS_members (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE POS_tickets
    ADD COLUMN member_id BIGINT UNSIGNED NULL,
    ADD KEY ix_pos_tickets_member (organization_id, member_id),
    ADD CONSTRAINT fk_pos_tickets_member FOREIGN KEY (organization_id, member_id)
        REFERENCES POS_members (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT;

-- Drankkaart van het saldo van een lid: zelfde betaalwijze (vakjes), met het lid erbij.
ALTER TABLE POS_ticket_payments
    ADD COLUMN member_id BIGINT UNSIGNED NULL COMMENT 'Vakjes van het saldo van dit lid (digitale drankkaart)' AFTER tokens,
    ADD CONSTRAINT chk_pos_ticket_payments_member CHECK (member_id IS NULL OR method = 'tokens'),
    ADD CONSTRAINT fk_pos_ticket_payments_member FOREIGN KEY (organization_id, member_id)
        REFERENCES POS_members (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT;

-- Recht: leden aanmaken aan de kassa (bv. bij het lidgeld); beheer van de ledenlijst valt onder club.manage.
INSERT IGNORE INTO POS_role_permissions (role_id, permission)
    SELECT id, 'members.register' FROM POS_roles WHERE code IN ('owner', 'manager');
