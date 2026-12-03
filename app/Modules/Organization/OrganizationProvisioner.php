<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Modules\Access\AccessRepository;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;

/**
 * Maakt een organisatie aan met eerste vestiging, standaardrollen en eigenaar
 * (zelfde resultaat als OrganizationBootstrapSql, maar via prepared statements).
 */
final class OrganizationProvisioner
{
    public function __construct(
        private Database $db,
        private AccessRepository $access,
        private AuditLogger $audit,
        private ClockInterface $clock,
        private ?\App\Core\Config $config = null,
    ) {
    }

    /** @return array{organization_id: int, location_id: int, owner_id: int} */
    public function provision(string $organizationName, string $locationName, string $ownerDisplayName, string $ownerEmail, string $passwordHash, string $via, ?int $trialDays = null): array
    {
        return $this->db->transaction(function () use ($organizationName, $locationName, $ownerDisplayName, $ownerEmail, $passwordHash, $via, $trialDays): array {
            $this->db->query('INSERT INTO POS_organizations (name) VALUES (?)', [$organizationName]);
            $orgId = (int) $this->db->pdo()->lastInsertId();
            $this->db->query('INSERT INTO POS_locations (organization_id, name) VALUES (?, ?)', [$orgId, $locationName]);
            $locationId = (int) $this->db->pdo()->lastInsertId();
            $this->db->query("INSERT INTO POS_production_areas (organization_id, name, sort_order) VALUES (?, 'Bar', 1), (?, 'Keuken', 2)", [$orgId, $orgId]);
            $this->db->query("INSERT INTO POS_floor_areas (organization_id, location_id, name, sort_order) VALUES (?, ?, 'Zaal', 1)", [$orgId, $locationId]);

            $roleIds = [];
            foreach (Permission::roleTemplates() as $code => $template) {
                $roleIds[$code] = $this->access->createRole($orgId, $code, $template['name'], true);
                $this->access->setRolePermissions($roleIds[$code], $template['permissions']);
            }

            $this->db->query(
                'INSERT INTO POS_users (organization_id, display_name, email, password_hash, password_changed_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(3))',
                [$orgId, $ownerDisplayName, mb_strtolower($ownerEmail), $passwordHash],
            );
            $ownerId = (int) $this->db->pdo()->lastInsertId();
            // Sprint 10: abonnement. Zelf aangemeld = proefperiode; eerste installatie (setup) = gratis.
            // Sprint 14: wie gratis is, krijgt ook de module QR-bestellen gratis.
            $this->db->query('INSERT INTO POS_subscriptions (organization_id, trial_ends_at, complimentary, module_qr_complimentary, location_price_cents) VALUES (?, ?, ?, ?, ?)',
                [$orgId, SystemClock::toDb($this->clock->now()->modify('+' . ($trialDays ?? 0) . ' days')), $trialDays === null ? 1 : 0, $trialDays === null ? 1 : 0,
                    (int) ($this->config?->get('saas.location_price_cents', 1000) ?? 1000)]);
            $this->access->replaceAssignments($orgId, $ownerId, [$locationId => $roleIds['owner']], null);
            $this->audit->record($orgId, 'organization.bootstrapped', $locationId, null, null, 'user', $ownerId, ['via' => $via]);

            return ['organization_id' => $orgId, 'location_id' => $locationId, 'owner_id' => $ownerId];
        });
    }
}
