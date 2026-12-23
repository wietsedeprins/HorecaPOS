<?php

declare(strict_types=1);

namespace App\Modules\Platform;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Modules\Audit\AuditLogger;
use App\Modules\Billing\SubscriptionService;

/**
 * Platformbeheer (Sprint 10, N8): overzicht van verenigingen zonder kassagegevens (alleen
 * aantallen en datums), acties op het abonnement, en een beperkt leesoverzicht alleen als de
 * vereniging tijdelijke toegang gaf.
 */
final class PlatformService
{
    public function __construct(
        private Database $db,
        private SubscriptionService $subscriptions,
        private SupportGrants $grants,
        private PlatformAudit $audit,
        private AuditLogger $orgAudit,
        private ClockInterface $clock,
        private \App\Modules\Organization\OrganizationData $data,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function organizations(): array
    {
        $rows = $this->db->query(
            "SELECT o.id, o.name, o.status, o.created_at, s.trial_ends_at, s.paid_until, s.complimentary, s.cancelled_at, s.delete_after, s.blocked_at, s.module_qr, s.module_qr_complimentary, o.is_demo,
                    s.location_price_cents, s.locations_complimentary, s.max_locations, s.module_kiosk_price_cents, s.module_kiosk_complimentary,
                    (SELECT COUNT(*) FROM POS_devices k WHERE k.organization_id = o.id AND k.type = 'kiosk' AND k.archived_at IS NULL) AS kiosks,
                    (SELECT COUNT(*) FROM POS_locations l WHERE l.organization_id = o.id AND l.status = 'active') AS locations,
                    (SELECT COUNT(*) FROM POS_devices d WHERE d.organization_id = o.id AND d.status = 'active') AS devices,
                    (SELECT COUNT(*) FROM POS_users u WHERE u.organization_id = o.id AND u.status = 'active') AS users,
                    (SELECT MAX(a.occurred_at) FROM POS_audit_log a WHERE a.organization_id = o.id) AS last_activity
               FROM POS_organizations o LEFT JOIN POS_subscriptions s ON s.organization_id = o.id ORDER BY o.id",
        )->fetchAll();

        return array_map(fn (array $r): array => [
            'id' => (int) $r['id'], 'name' => $r['name'], 'created_at' => $r['created_at'],
            'subscription' => $this->subscriptions->status((int) $r['id']),
            'trial_ends_at' => $r['trial_ends_at'], 'paid_until' => $r['paid_until'], 'complimentary' => (bool) $r['complimentary'],
            'demo' => (bool) $r['is_demo'],
            'module_qr' => (bool) $r['module_qr'], 'module_qr_complimentary' => (bool) $r['module_qr_complimentary'],
            'locations' => (int) $r['locations'], 'location_price_cents' => $r['location_price_cents'] !== null ? (int) $r['location_price_cents'] : null,
            'locations_complimentary' => (bool) $r['locations_complimentary'], 'max_locations' => $r['max_locations'] !== null ? (int) $r['max_locations'] : null,
            'cancelled_at' => $r['cancelled_at'], 'delete_after' => $r['delete_after'], 'blocked' => $r['blocked_at'] !== null,
            'kiosks' => (int) $r['kiosks'], 'kiosk_price_cents' => $r['module_kiosk_price_cents'] !== null ? (int) $r['module_kiosk_price_cents'] : null,
            'kiosk_complimentary' => (bool) $r['module_kiosk_complimentary'],
            'devices' => (int) $r['devices'], 'users' => (int) $r['users'], 'last_activity' => $r['last_activity'],
            'support_until' => $this->grants->active((int) $r['id'])['expires_at'] ?? null,
            'deletable' => $this->data->whyNotDeletable((int) $r['id']) === null,
        ], $rows);
    }

    /** @param array<string, mixed> $data */
    public function act(int $platformUser, int $org, string $action, array $data): void
    {
        if ($this->db->query('SELECT 1 FROM POS_organizations WHERE id = ?', [$org])->fetchColumn() === false) {
            throw HttpException::notFound();
        }
        $in = new Input($data);
        $now = $this->clock->now();
        switch ($action) {
            case 'complimentary':
                $on = ($data['on'] ?? null) === true;
                $this->subscriptions->adminUpdate($org, ['complimentary' => (int) $on]);
                $details = ['on' => $on];
                break;
            case 'module-qr-free':
                // Sprint 14: module QR-bestellen gratis aan of uit.
                $on = ($data['on'] ?? null) === true;
                $this->subscriptions->adminUpdate($org, ['module_qr_complimentary' => (int) $on]);
                $details = ['on' => $on];
                break;
            case 'extend-trial':
                $days = (int) $in->int('days', true, 1, 90);
                $in->validate();
                $row = $this->subscriptions->row($org);
                $from = max($now, new \DateTimeImmutable((string) $row['trial_ends_at'], new \DateTimeZone('UTC')));
                $this->subscriptions->adminUpdate($org, ['trial_ends_at' => SystemClock::toDb($from->modify("+$days days"))]);
                $details = ['days' => $days];
                break;
            case 'block':
                $reason = trim((string) $in->string('reason', true, 200, 3));
                $in->validate();
                $this->subscriptions->adminUpdate($org, ['blocked_at' => SystemClock::toDb($now), 'blocked_reason' => $reason]);
                $details = ['reason' => $reason];
                break;
            case 'locations':
                // Sprint 17: toeslag per extra vestiging, extra vestigingen gratis, maximum.
                $price = $in->int('price_cents', false, 0, 100000);
                $max = $in->int('max', false, 1, 200);
                $in->validate();
                $changes = ['locations_complimentary' => (int) (($data['complimentary'] ?? false) === true), 'max_locations' => $max];
                if ($price !== null) {
                    $changes['location_price_cents'] = $price;
                }
                $old = $this->subscriptions->monthlyNow($org);
                $this->subscriptions->adminUpdate($org, $changes);
                $this->subscriptions->priceChanged($org, null, 'aangepast door platformbeheer', null, $old);
                $details = $changes;
                break;
            case 'kiosk':
                // Sprint 25: prijs per kiosk per maand en kiosken gratis.
                $price = $in->int('price_cents', false, 0, 100000);
                $in->validate();
                $changes = ['module_kiosk_complimentary' => (int) (($data['complimentary'] ?? false) === true)];
                if ($price !== null) {
                    $changes['module_kiosk_price_cents'] = $price;
                }
                $old = $this->subscriptions->monthlyNow($org);
                $this->subscriptions->adminUpdate($org, $changes);
                $this->subscriptions->priceChanged($org, null, 'aangepast door platformbeheer', null, $old);
                $details = $changes;
                break;
            case 'unblock':
                $this->subscriptions->adminUpdate($org, ['blocked_at' => null, 'blocked_reason' => null]);
                $details = [];
                break;
            default:
                throw HttpException::notFound();
        }
        $this->audit->record($platformUser, $org, 'platform.' . $action, $details);
        $this->orgAudit->record($org, 'platform.' . $action, null, null, null, 'organization', $org, $details);
    }

    public function delete(int $platformUser, int $org, string $confirm): void
    {
        $name = $this->data->delete($org, $confirm);
        $this->audit->record($platformUser, $org, 'platform.deleted', ['name' => $name]);
    }

    /**
     * Leesoverzicht voor ondersteuning: alleen met actieve toestemming van de vereniging. Bewust
     * beperkt: toestellen, printers, laatste Z-rapporten (totalen) en recente audit-acties.
     *
     * @return array<string, mixed>
     */
    public function support(int $platformUser, int $org): array
    {
        $grant = $this->grants->active($org);
        if ($grant === null) {
            $this->audit->record($platformUser, $org, 'platform.support_denied');
            throw HttpException::forbidden('Deze vereniging gaf geen (geldige) toegang voor ondersteuning.');
        }
        $this->audit->record($platformUser, $org, 'platform.support_viewed');
        $this->orgAudit->record($org, 'support.viewed', null, null, null, 'organization', $org, ['platform_user' => $platformUser]);

        return [
            'grant' => $grant,
            'devices' => $this->db->query('SELECT name, type, status, last_seen_at FROM POS_devices WHERE organization_id = ? ORDER BY id', [$org])->fetchAll(),
            'printers' => $this->db->query('SELECT name, is_active, last_seen_at, last_status, last_error FROM POS_printers WHERE organization_id = ? ORDER BY id', [$org])->fetchAll(),
            'z_reports' => $this->db->query('SELECT number, business_date, created_at FROM POS_z_reports WHERE organization_id = ? ORDER BY id DESC LIMIT 10', [$org])->fetchAll(),
            'audit' => $this->db->query('SELECT occurred_at, action FROM POS_audit_log WHERE organization_id = ? ORDER BY id DESC LIMIT 50', [$org])->fetchAll(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function auditLog(): array
    {
        return $this->db->query('SELECT a.occurred_at, a.action, a.organization_id, a.details, u.display_name FROM POS_platform_audit a LEFT JOIN POS_platform_users u ON u.id = a.platform_user_id ORDER BY a.id DESC LIMIT 200')->fetchAll();
    }
}
