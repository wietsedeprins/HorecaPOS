-- Sprint 2: allergenen per product en per extra. De 14 EU-allergenen (verordening 1169/2011)
-- staan als codelijst in de code (App\Modules\Catalog\Allergen); de CHECK bewaakt de codes.

CREATE TABLE POS_product_allergens (
    organization_id BIGINT UNSIGNED NOT NULL,
    product_id      BIGINT UNSIGNED NOT NULL,
    allergen        VARCHAR(16)     NOT NULL,
    level           VARCHAR(16)     NOT NULL DEFAULT 'contains',
    PRIMARY KEY (product_id, allergen),
    CONSTRAINT fk_pos_product_allergens_product FOREIGN KEY (organization_id, product_id)
        REFERENCES POS_products (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_product_allergens_code CHECK (allergen IN ('gluten', 'crustaceans', 'eggs', 'fish', 'peanuts', 'soy', 'milk', 'nuts', 'celery', 'mustard', 'sesame', 'sulphites', 'lupin', 'molluscs')),
    CONSTRAINT chk_pos_product_allergens_level CHECK (level IN ('contains', 'may_contain'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE POS_modifier_allergens (
    organization_id BIGINT UNSIGNED NOT NULL,
    modifier_id     BIGINT UNSIGNED NOT NULL,
    allergen        VARCHAR(16)     NOT NULL,
    level           VARCHAR(16)     NOT NULL DEFAULT 'contains',
    PRIMARY KEY (modifier_id, allergen),
    CONSTRAINT fk_pos_modifier_allergens_modifier FOREIGN KEY (organization_id, modifier_id)
        REFERENCES POS_modifiers (organization_id, id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pos_modifier_allergens_code CHECK (allergen IN ('gluten', 'crustaceans', 'eggs', 'fish', 'peanuts', 'soy', 'milk', 'nuts', 'celery', 'mustard', 'sesame', 'sulphites', 'lupin', 'molluscs')),
    CONSTRAINT chk_pos_modifier_allergens_level CHECK (level IN ('contains', 'may_contain'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
