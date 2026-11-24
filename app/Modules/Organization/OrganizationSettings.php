<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Database\Database;
use App\Core\Http\Input;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;

/**
 * Btw-regime en naam op het ticket (live-sprint L1, L2).
 * exempt = vereniging die niet btw-plichtig is: geen btw op tickets en in rapporten, producten op D (0 %).
 * liable = btw-plichtig: het gedrag van Sprint 2–8. De btw-logica blijft in beide gevallen bestaan.
 */
final class OrganizationSettings
{
    public const EXEMPT = 'exempt';
    public const LIABLE = 'liable';

    public function __construct(
        private Database $db,
        private Authorizer $authz,
        private AuditLogger $audit,
    ) {
    }

    /** @return array{name: string, vat_regime: string, receipt_name: ?string, ticket_name: string} */
    public function get(int $org): array
    {
        $o = $this->db->query('SELECT name, vat_regime, receipt_name FROM POS_organizations WHERE id = ?', [$org])->fetch();
        $name = (string) ($o['name'] ?? '');
        $receipt = isset($o['receipt_name']) && $o['receipt_name'] !== '' ? (string) $o['receipt_name'] : null;

        return [
            'name' => $name,
            'vat_regime' => (string) ($o['vat_regime'] ?? self::EXEMPT),
            'receipt_name' => $receipt,
            'ticket_name' => $receipt ?? $name,
        ];
    }

    public function isExempt(int $org): bool
    {
        return $this->get($org)['vat_regime'] === self::EXEMPT;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{name: string, vat_regime: string, receipt_name: ?string, ticket_name: string}
     */
    public function update(AuthContext $ctx, array $data): array
    {
        $this->authz->require($ctx, Permission::ORGANIZATION_MANAGE);
        $in = new Input($data);
        $regime = $in->oneOf('vat_regime', [self::EXEMPT, self::LIABLE], true);
        $receipt = $in->string('receipt_name', false, 150);
        $in->validate();
        $receipt = $receipt !== null && trim($receipt) !== '' ? trim($receipt) : null;
        $org = $ctx->organizationId;

        return $this->db->transaction(function () use ($ctx, $org, $regime, $receipt): array {
            $before = $this->get($org);
            $this->db->query('UPDATE POS_organizations SET vat_regime = ?, receipt_name = ? WHERE id = ?', [$regime, $receipt, $org]);
            if ($regime === self::EXEMPT && $before['vat_regime'] !== self::EXEMPT) {
                // Niet btw-plichtig: alle producten op 0 %; de kassa's halen de catalogus opnieuw op.
                $this->db->query("UPDATE POS_products SET tax_label_eat_in = 'D', tax_label_take_away = 'D' WHERE organization_id = ?", [$org]);
            }
            if ($regime !== $before['vat_regime']) {
                $this->db->query('UPDATE POS_organizations SET catalog_version = catalog_version + 1 WHERE id = ?', [$org]);
            }
            $this->audit->record($org, 'organization.settings_changed', null, $ctx->userId, null, 'organization', $org, [
                'vat_regime' => [$before['vat_regime'], $regime],
                'receipt_name' => [$before['receipt_name'], $receipt],
            ]);

            return $this->get($org);
        });
    }
}
