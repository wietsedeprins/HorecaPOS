-- Sprint 4: rechten voor afrekenen, korting, terugbetaling, kassalade en rapporten op de
-- standaardrollen. Eigen rollen blijven ongewijzigd.

INSERT IGNORE INTO POS_role_permissions (role_id, permission)
    SELECT id, 'payments.take' FROM POS_roles WHERE code IN ('owner', 'manager', 'waiter', 'bar');

INSERT IGNORE INTO POS_role_permissions (role_id, permission)
    SELECT id, p.permission FROM POS_roles
      JOIN (SELECT 'orders.discount' AS permission UNION ALL SELECT 'payments.refund'
            UNION ALL SELECT 'reports.view' UNION ALL SELECT 'reports.close_day') p
     WHERE code IN ('owner', 'manager');

INSERT IGNORE INTO POS_role_permissions (role_id, permission)
    SELECT id, 'cash.drawer' FROM POS_roles WHERE code IN ('owner', 'manager', 'bar');
