-- Sprint 2: catalogusversie (voor ETag-caching op toestellen) en de nieuwe catalogusrechten
-- op de bestaande standaardrollen. Eigen aanpassingen aan rollen blijven behouden.

ALTER TABLE POS_organizations
    ADD COLUMN catalog_version INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '+1 bij elke cataloguswijziging' AFTER status;

INSERT IGNORE INTO POS_role_permissions (role_id, permission)
    SELECT id, 'catalog.manage' FROM POS_roles WHERE code IN ('owner', 'manager');

INSERT IGNORE INTO POS_role_permissions (role_id, permission)
    SELECT id, 'catalog.availability' FROM POS_roles WHERE code IN ('owner', 'manager', 'bar', 'kitchen');
