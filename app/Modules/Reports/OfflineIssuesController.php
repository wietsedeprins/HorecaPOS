<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;

/**
 * Sprint 21A: Beheer → Cijfers → Offline verkopen. Wat een kassa zonder internet deed en bij het
 * doorsturen een opmerking kreeg (gemarkeerd) of niet geboekt kon worden (geweigerd).
 * Bekijken: reports.view. Als nagekeken markeren: reports.close_day (wie de dag afsluit).
 */
final class OfflineIssuesController
{
    public function __construct(
        private Database $db,
        private Authorizer $authorizer,
        private AuditLogger $audit,
        private ClockInterface $clock,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $in = new Input(['location_id' => $request->query('location_id'), 'status' => $request->query('status') ?? 'open']);
        $locationId = (int) $in->int('location_id', true, 1);
        $status = $in->oneOf('status', ['open', 'all'], false) ?? 'open';
        $in->validate();
        $ctx = $request->attribute('auth');
        $this->authorizer->require($ctx, Permission::REPORTS_VIEW, $locationId);

        $rows = $this->db->query(
            'SELECT i.id, i.op_type, i.status, i.flags, i.details, i.payload, i.offline_ref, i.ticket_id, t.number AS ticket_number, i.order_id, o.order_number,
                    i.amount_cents, i.occurred_at, i.created_at, i.resolved_at, i.resolution_note, u.display_name AS user_name, d.name AS device_name, r.display_name AS resolved_by
               FROM POS_offline_issues i
               LEFT JOIN POS_tickets t ON t.organization_id = i.organization_id AND t.id = i.ticket_id
               LEFT JOIN POS_orders o ON o.organization_id = i.organization_id AND o.id = i.order_id
               LEFT JOIN POS_users u ON u.organization_id = i.organization_id AND u.id = i.user_id
               LEFT JOIN POS_devices d ON d.organization_id = i.organization_id AND d.id = i.device_id
               LEFT JOIN POS_users r ON r.organization_id = i.organization_id AND r.id = i.resolved_by_user_id
              WHERE i.organization_id = ? AND i.location_id = ?' . ($status === 'open' ? ' AND i.resolved_at IS NULL' : '') . '
              ORDER BY i.resolved_at IS NULL DESC, i.occurred_at DESC, i.id DESC LIMIT 200',
            [$ctx->organizationId, $locationId],
        )->fetchAll();
        $open = (int) $this->db->query('SELECT COUNT(*) FROM POS_offline_issues WHERE organization_id = ? AND location_id = ? AND resolved_at IS NULL', [$ctx->organizationId, $locationId])->fetchColumn();

        return JsonResponse::data([
            'open' => $open,
            'can_resolve' => $ctx->can(Permission::REPORTS_CLOSE_DAY, $locationId),
            'issues' => array_map(fn (array $r): array => [
                'id' => (int) $r['id'],
                'type' => $r['op_type'],
                'status' => $r['status'],
                'flags' => $r['flags'] !== null && $r['flags'] !== '' ? explode(',', (string) $r['flags']) : [],
                'details' => json_decode((string) $r['details'], true) ?: [],
                'summary' => $r['status'] === 'rejected' ? $this->summary($ctx->organizationId, (string) $r['payload']) : null,
                'offline_ref' => $r['offline_ref'],
                'ticket' => $r['ticket_id'] !== null ? ['id' => (int) $r['ticket_id'], 'number' => (int) $r['ticket_number']] : null,
                'order_number' => $r['order_number'] !== null ? (int) $r['order_number'] : null,
                'amount_cents' => $r['amount_cents'] !== null ? (int) $r['amount_cents'] : null,
                'user' => $r['user_name'],
                'device' => $r['device_name'],
                'occurred_at' => $r['occurred_at'],
                'synced_at' => $r['created_at'],
                'resolved_at' => $r['resolved_at'],
                'resolved_by' => $r['resolved_by'],
                'note' => $r['resolution_note'],
            ], $rows),
        ]);
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $row = $this->db->query('SELECT id, location_id, resolved_at FROM POS_offline_issues WHERE organization_id = ? AND id = ?', [$ctx->organizationId, (int) $id])->fetch();
        if ($row === false || !$ctx->can(Permission::REPORTS_VIEW, (int) $row['location_id'])) {
            throw HttpException::notFound();
        }
        $this->authorizer->require($ctx, Permission::REPORTS_CLOSE_DAY, (int) $row['location_id']);
        $in = new Input($request->all());
        $note = $in->string('note', false, 255);
        $in->validate();
        if ($row['resolved_at'] !== null) {
            throw HttpException::conflict('already_resolved', 'Dit is al nagekeken.');
        }
        $this->db->query(
            'UPDATE POS_offline_issues SET resolved_at = ?, resolved_by_user_id = ?, resolution_note = ? WHERE organization_id = ? AND id = ? AND resolved_at IS NULL',
            [SystemClock::toDb($this->clock->now()), $ctx->userId, $note !== null && trim($note) !== '' ? trim($note) : null, $ctx->organizationId, (int) $id],
        );
        $this->audit->record($ctx->organizationId, 'offline.resolved', (int) $row['location_id'], $ctx->userId, null, 'offline_issue', (int) $id, ['note' => $note]);

        return JsonResponse::data(['id' => (int) $id, 'resolved' => true]);
    }

    /**
     * Wat er geweigerd werd, leesbaar voor manueel boeken (productnamen uit de catalogus).
     *
     * @return list<string>
     */
    private function summary(int $org, string $payload): array
    {
        $op = json_decode($payload, true);
        if (!is_array($op)) {
            return [];
        }
        $out = [];
        foreach (is_array($op['lines'] ?? null) ? $op['lines'] : [] as $l) {
            if (!is_array($l)) {
                continue;
            }
            $qty = is_int($l['quantity'] ?? null) ? $l['quantity'] : 0;
            if (is_int($l['variant_id'] ?? null)) {
                $name = $this->db->query(
                    'SELECT CONCAT(p.name, IFNULL(CONCAT(\' \', v.name), \'\')) FROM POS_product_variants v JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id WHERE v.organization_id = ? AND v.id = ?',
                    [$org, $l['variant_id']],
                )->fetchColumn();
                $price = is_int($l['charged_unit_cents'] ?? null) ? sprintf(' à € %d,%02d', intdiv($l['charged_unit_cents'], 100), $l['charged_unit_cents'] % 100) : '';
                $out[] = $qty . ' × ' . ($name !== false ? $name : 'product #' . $l['variant_id']) . $price;
            } else {
                $out[] = $qty . ' × regel ' . (is_string($l['line_uuid'] ?? null) ? 'van een offline bestelling' : '#' . (int) ($l['order_line_id'] ?? 0));
            }
        }
        foreach (is_array($op['payments'] ?? null) ? $op['payments'] : [] as $p) {
            if (!is_array($p)) {
                continue;
            }
            $amount = is_int($p['amount_cents'] ?? null) ? $p['amount_cents'] : (is_int($p['tendered_cents'] ?? null) ? $p['tendered_cents'] : null);
            $out[] = 'Betaald: ' . (is_string($p['method'] ?? null) ? $p['method'] : '?') . ($amount !== null ? sprintf(' € %d,%02d', intdiv($amount, 100), $amount % 100) . (($p['method'] ?? '') === 'cash' ? ' (gegeven)' : '') : '');
        }

        return $out;
    }
}
