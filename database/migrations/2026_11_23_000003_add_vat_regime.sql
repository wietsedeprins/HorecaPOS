-- Live-sprint (L1, L2): btw-regime per organisatie en een eigen naam op het ticket.
-- 'exempt' = vereniging die niet btw-plichtig is (nieuwe standaard): geen btw op tickets en in
-- rapporten, elk product op label D (0 %). 'liable' = btw-plichtig (gedrag van Sprint 2–8).
-- De btw-logica blijft volledig bestaan; het regime bepaalt alleen wat getoond en gevraagd wordt.

ALTER TABLE POS_organizations
    ADD COLUMN vat_regime   VARCHAR(8)   NOT NULL DEFAULT 'exempt' COMMENT 'exempt = niet btw-plichtig, liable = btw-plichtig',
    ADD COLUMN receipt_name VARCHAR(150) NULL COMMENT 'Naam bovenaan en onderaan het ticket; leeg = naam van de organisatie',
    ADD CONSTRAINT chk_pos_organizations_vat_regime CHECK (vat_regime IN ('exempt', 'liable'));

-- Momentopname per ticket: een latere wijziging van het regime verandert oude tickets niet.
-- NULL = ticket van vóór deze migratie (getoond zoals toen, met btw).
ALTER TABLE POS_tickets
    ADD COLUMN vat_regime VARCHAR(8) NULL COMMENT 'Btw-regime bij uitgifte (momentopname)' AFTER fiscal_mode,
    ADD CONSTRAINT chk_pos_tickets_vat_regime CHECK (vat_regime IS NULL OR vat_regime IN ('exempt', 'liable'));

-- Niet btw-plichtig: alle producten op label D (0 %). Open bestellingen houden hun momentopname.
UPDATE POS_products p JOIN POS_organizations o ON o.id = p.organization_id
   SET p.tax_label_eat_in = 'D', p.tax_label_take_away = 'D'
 WHERE o.vat_regime = 'exempt' AND (p.tax_label_eat_in <> 'D' OR p.tax_label_take_away <> 'D');

-- Kassa's halen de catalogus opnieuw op.
UPDATE POS_organizations SET catalog_version = catalog_version + 1;
