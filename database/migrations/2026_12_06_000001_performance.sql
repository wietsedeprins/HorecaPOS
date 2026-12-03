-- Sprint 18: snelheid en beveiliging na de audit van december 2026 (docs/audit/).
-- P4: favorieten (bestverkochte producten van de laatste dagen) en het X-rapport (geannuleerde
-- regels sinds het openen van de kassa) filterden op een kolom zonder index en doorliepen zo alle
-- bestelregels van de vereniging. Met een jaar gegevens was dat 120-190 ms per aanvraag.

ALTER TABLE POS_order_lines
    ADD KEY ix_pos_order_lines_created (organization_id, created_at),
    ADD KEY ix_pos_order_lines_voided (organization_id, voided_at);
