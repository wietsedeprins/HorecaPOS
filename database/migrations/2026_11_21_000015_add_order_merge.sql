-- Sprint 4b: tafels samenvoegen zonder af te rekenen. De open regels (en hun keukenbonnen) van de
-- bronbestelling gaan naar de doelbestelling; de bron krijgt status 'merged' en verwijst naar het doel.
-- Elke samenvoeging staat in POS_order_events en in de audit-log.

ALTER TABLE POS_orders
    ADD COLUMN merged_into_order_id BIGINT UNSIGNED NULL COMMENT 'Samengevoegd in deze bestelling' AFTER closed_at,
    DROP CONSTRAINT chk_pos_orders_status,
    ADD CONSTRAINT chk_pos_orders_status CHECK (status IN ('open', 'closed', 'cancelled', 'merged')),
    ADD CONSTRAINT chk_pos_orders_merged CHECK ((status = 'merged') = (merged_into_order_id IS NOT NULL));
