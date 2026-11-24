-- Sprint 13: functies aan/uit per organisatie (R1) en verwijderen = verbergen bij historiek (R2/R3).

ALTER TABLE POS_organizations
    ADD COLUMN feature_tokens  TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Drankkaart (papier en saldo)',
    ADD COLUMN feature_members TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Ledenbeheer (ledenlijst, lidgeld, lidkaart)',
    ADD COLUMN feature_events  TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Evenementen',
    ADD COLUMN feature_stock   TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Voorraad';

-- Bestaande organisaties (Café De Hoek): drankkaart en ledenbeheer voorlopig uit (beslissing uitbater).
UPDATE POS_organizations SET feature_tokens = 0, feature_members = 0;

ALTER TABLE POS_users            ADD COLUMN archived_at DATETIME(3) NULL COMMENT 'Verwijderd (verborgen; historiek blijft)';
ALTER TABLE POS_devices          ADD COLUMN archived_at DATETIME(3) NULL COMMENT 'Verwijderd (verborgen; historiek blijft)';
ALTER TABLE POS_categories       ADD COLUMN archived_at DATETIME(3) NULL COMMENT 'Verwijderd (verborgen; historiek blijft)';
ALTER TABLE POS_modifier_groups  ADD COLUMN archived_at DATETIME(3) NULL COMMENT 'Verwijderd (verborgen; historiek blijft)';
ALTER TABLE POS_production_areas ADD COLUMN archived_at DATETIME(3) NULL COMMENT 'Verwijderd (verborgen; historiek blijft)';
