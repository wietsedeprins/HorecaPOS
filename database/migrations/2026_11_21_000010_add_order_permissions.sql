-- Sprint 3: rechten voor bestellen, annuleren, keukenscherm en zaalplan op de standaardrollen.
-- Eigen rollen blijven ongewijzigd.

INSERT IGNORE INTO POS_role_permissions (role_id, permission)
    SELECT id, 'orders.create' FROM POS_roles WHERE code IN ('owner', 'manager', 'waiter', 'bar');

INSERT IGNORE INTO POS_role_permissions (role_id, permission)
    SELECT id, 'orders.void' FROM POS_roles WHERE code IN ('owner', 'manager');

INSERT IGNORE INTO POS_role_permissions (role_id, permission)
    SELECT id, 'kds.bump' FROM POS_roles WHERE code IN ('owner', 'manager', 'bar', 'kitchen');

INSERT IGNORE INTO POS_role_permissions (role_id, permission)
    SELECT id, 'floor.manage' FROM POS_roles WHERE code IN ('owner', 'manager');
