<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Billing\SubscriptionService;

/**
 * Sprint 17: vestigingen beheren (eigenaar). Toevoegen, wijzigen, sluiten, heropenen en verwijderen
 * (dat laatste alleen zonder historiek). De eerste vestiging zit in het abonnement; elke extra
 * actieve vestiging kost een toeslag per maand, vanaf de volgende betaling.
 *
 * Een gesloten vestiging blijft bestaan (tickets, Z-rapporten en journaal: wettelijke
 * bewaarplicht) en is alleen nog te lezen; haar toestellen worden ingetrokken.
 */
final class LocationService
{
    public function __construct(
        private Database $db,
        private SubscriptionService $subscriptions,
        private AuditLogger $audit,
        private ClockInterface $clock,
    ) {
    }

    /** @return array<string, mixed> */
    public function overview(AuthContext $ctx): array
    {
        $this->owner($ctx);
        $org = $ctx->organizationId;
        $activeCount = (int) $this->db->query("SELECT COUNT(*) FROM POS_locations WHERE organization_id = ? AND status = 'active'", [$org])->fetchColumn();
        $rows = $this->db->query(
            "SELECT l.id, l.name, l.street, l.postal_code, l.city, l.establishment_number, l.timezone, l.status, l.closed_at, l.qr_ordering_enabled,
                    (SELECT COUNT(*) FROM POS_devices d WHERE d.organization_id = l.organization_id AND d.location_id = l.id AND d.status = 'active') AS devices,
                    (SELECT COUNT(DISTINCT u.user_id) FROM POS_user_location_roles u WHERE u.organization_id = l.organization_id AND u.location_id = l.id) AS users,
                    (EXISTS (SELECT 1 FROM POS_tickets t WHERE t.organization_id = l.organization_id AND t.location_id = l.id)
                     OR EXISTS (SELECT 1 FROM POS_orders o WHERE o.organization_id = l.organization_id AND o.location_id = l.id)
                     OR EXISTS (SELECT 1 FROM POS_cash_sessions c WHERE c.organization_id = l.organization_id AND c.location_id = l.id)
                     OR EXISTS (SELECT 1 FROM POS_events e WHERE e.organization_id = l.organization_id AND e.location_id = l.id)
                     OR EXISTS (SELECT 1 FROM POS_devices d WHERE d.organization_id = l.organization_id AND d.location_id = l.id)
                     OR EXISTS (SELECT 1 FROM POS_printers p WHERE p.organization_id = l.organization_id AND p.location_id = l.id)) AS has_tickets
               FROM POS_locations l WHERE l.organization_id = ? ORDER BY l.status, l.name",
            [$org],
        )->fetchAll();
        $billing = $this->subscriptions->locationsView($org);

        return [
            'locations' => array_map(static fn (array $l): array => [
                'id' => (int) $l['id'], 'name' => $l['name'], 'street' => $l['street'], 'postal_code' => $l['postal_code'], 'city' => $l['city'],
                'establishment_number' => $l['establishment_number'], 'timezone' => $l['timezone'], 'active' => $l['status'] === 'active',
                'closed_at' => $l['closed_at'], 'qr' => (bool) $l['qr_ordering_enabled'], 'devices' => (int) $l['devices'], 'users' => (int) $l['users'],
                // Verwijderen alleen zonder historiek, toestellen of printers, en nooit de laatste actieve vestiging.
                'deletable' => !(bool) $l['has_tickets'] && !($l['status'] === 'active' && $activeCount <= 1),
            ], $rows),
            'billing' => $billing,
            'status' => $this->subscriptions->status($org),
            'quote_add' => $this->subscriptions->quote($org, ['active' => $billing['active'] + 1, 'qr' => $billing['qr']]),
            'monthly_cents' => $this->subscriptions->view($org)['monthly_cents'],
        ];
    }

    /** @param array<string, mixed> $data */
    public function create(AuthContext $ctx, array $data): int
    {
        $this->owner($ctx);
        $org = $ctx->organizationId;
        $status = $this->subscriptions->status($org);
        // Keuze uitbater: geen gratis extra vestigingen tijdens de proef.
        if ($status === 'trial') {
            throw HttpException::conflict('trial', 'Tijdens de proef werk je met één vestiging. Start het abonnement (Instellingen → Abonnement) om vestigingen toe te voegen.');
        }
        if (!in_array($status, ['free', 'active', 'past_due'], true)) {
            throw HttpException::conflict('not_writable', 'Je abonnement is niet in orde: eerst het abonnement in orde brengen.');
        }
        $fields = $this->fields($data, true);
        $before = $this->subscriptions->locationCounts($org);
        $max = $this->subscriptions->maxLocations($this->subscriptions->row($org));
        if ($before['active'] >= $max) {
            throw HttpException::conflict('max_locations', "Hoogstens $max vestigingen. Meer nodig? Neem contact op.");
        }
        $this->confirmPrice($org, $data, ['active' => $before['active'] + 1, 'qr' => $before['qr']]);

        $id = $this->db->transaction(function () use ($ctx, $org, $fields): int {
            $this->assertUniqueName($org, (string) $fields['name'], null);
            $this->db->query('INSERT INTO POS_locations (organization_id, name, street, postal_code, city, establishment_number) VALUES (?, ?, ?, ?, ?, ?)',
                [$org, $fields['name'], $fields['street'], $fields['postal_code'], $fields['city'], $fields['establishment_number']]);
            $id = (int) $this->db->pdo()->lastInsertId();
            $this->db->query("INSERT INTO POS_floor_areas (organization_id, location_id, name, sort_order) VALUES (?, ?, 'Zaal', 1)", [$org, $id]);
            // Wie de vestiging maakt, wordt er eigenaar.
            $owner = $this->db->query("SELECT id FROM POS_roles WHERE organization_id = ? AND code = 'owner'", [$org])->fetchColumn();
            if ($owner !== false) {
                $this->db->query('INSERT INTO POS_user_location_roles (organization_id, user_id, location_id, role_id, created_by_user_id) VALUES (?, ?, ?, ?, ?)',
                    [$org, $ctx->userId, $id, (int) $owner, $ctx->userId]);
            }
            $this->audit->record($org, 'location.created', $id, $ctx->userId, null, 'location', $id, ['name' => $fields['name']]);

            return $id;
        });
        $this->subscriptions->priceChanged($org, $ctx->userId, 'vestiging "' . $fields['name'] . '" toegevoegd', $before);

        return $id;
    }

    /** @param array<string, mixed> $data */
    public function update(AuthContext $ctx, int $id, array $data): void
    {
        $this->owner($ctx);
        $loc = $this->find($ctx->organizationId, $id);
        $fields = $this->fields($data, false);
        $tz = (new Input($data))->string('timezone', false, 64) ?? (string) $loc['timezone'];
        if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            throw ValidationException::field('timezone', 'Onbekende tijdzone.');
        }
        $this->assertUniqueName($ctx->organizationId, (string) $fields['name'], $id);
        $this->db->query('UPDATE POS_locations SET name = ?, street = ?, postal_code = ?, city = ?, establishment_number = ?, timezone = ? WHERE organization_id = ? AND id = ?',
            [$fields['name'], $fields['street'], $fields['postal_code'], $fields['city'], $fields['establishment_number'], $tz, $ctx->organizationId, $id]);
        $this->audit->record($ctx->organizationId, 'location.updated', $id, $ctx->userId, null, 'location', $id, ['name' => $fields['name']]);
    }

    /** Sluiten: geen open kassalade of bestelling, en niet de laatste actieve vestiging. */
    public function close(AuthContext $ctx, int $id, array $data): void
    {
        $this->owner($ctx);
        $org = $ctx->organizationId;
        $loc = $this->find($org, $id);
        if ($loc['status'] !== 'active') {
            throw HttpException::conflict('already_closed', 'Deze vestiging is al gesloten.');
        }
        if (($data['confirm'] ?? null) !== $loc['name']) {
            throw HttpException::conflict('confirm_required', 'Typ de naam van de vestiging om te bevestigen.');
        }
        $before = $this->subscriptions->locationCounts($org);
        if ($before['active'] <= 1) {
            throw HttpException::conflict('last_location', 'De laatste vestiging kan niet gesloten worden.');
        }
        $this->db->transaction(function () use ($ctx, $org, $id): void {
            $this->db->query('SELECT id FROM POS_locations WHERE organization_id = ? AND id = ? FOR UPDATE', [$org, $id]);
            if ($this->db->query("SELECT 1 FROM POS_cash_sessions WHERE organization_id = ? AND location_id = ? AND status = 'open' LIMIT 1", [$org, $id])->fetchColumn() !== false) {
                throw HttpException::conflict('cash_open', 'Er is nog een kassalade open in deze vestiging. Sluit eerst de kassa af (Z).');
            }
            if ($this->db->query("SELECT 1 FROM POS_orders WHERE organization_id = ? AND location_id = ? AND status = 'open' LIMIT 1", [$org, $id])->fetchColumn() !== false) {
                throw HttpException::conflict('orders_open', 'Er staan nog open bestellingen in deze vestiging. Reken ze eerst af of annuleer ze.');
            }
            $now = SystemClock::toDb($this->clock->now());
            $this->db->query("UPDATE POS_locations SET status = 'closed', closed_at = ?, qr_ordering_enabled = 0 WHERE organization_id = ? AND id = ?", [$now, $org, $id]);
            $revoked = $this->db->query("UPDATE POS_devices SET status = 'revoked', revoked_at = ? WHERE organization_id = ? AND location_id = ? AND status <> 'revoked'", [$now, $org, $id])->rowCount();
            $this->audit->record($org, 'location.closed', $id, $ctx->userId, null, 'location', $id, ['devices_revoked' => $revoked]);
        });
        $this->subscriptions->priceChanged($org, $ctx->userId, 'vestiging "' . $loc['name'] . '" gesloten', $before);
    }

    /** @param array<string, mixed> $data */
    public function reopen(AuthContext $ctx, int $id, array $data): void
    {
        $this->owner($ctx);
        $org = $ctx->organizationId;
        $loc = $this->find($org, $id);
        if ($loc['status'] === 'active') {
            return;
        }
        $before = $this->subscriptions->locationCounts($org);
        $max = $this->subscriptions->maxLocations($this->subscriptions->row($org));
        if ($before['active'] >= $max) {
            throw HttpException::conflict('max_locations', "Hoogstens $max vestigingen. Meer nodig? Neem contact op.");
        }
        $this->confirmPrice($org, $data, ['active' => $before['active'] + 1, 'qr' => $before['qr']]);
        $this->db->query("UPDATE POS_locations SET status = 'active', closed_at = NULL WHERE organization_id = ? AND id = ?", [$org, $id]);
        $this->audit->record($org, 'location.reopened', $id, $ctx->userId, null, 'location', $id);
        $this->subscriptions->priceChanged($org, $ctx->userId, 'vestiging "' . $loc['name'] . '" heropend', $before);
    }

    /** Verwijderen kan alleen zonder historiek (per vergissing aangemaakt). */
    public function delete(AuthContext $ctx, int $id): void
    {
        $this->owner($ctx);
        $org = $ctx->organizationId;
        $loc = $this->find($org, $id);
        $before = $this->subscriptions->locationCounts($org);
        if ($loc['status'] === 'active' && $before['active'] <= 1) {
            throw HttpException::conflict('last_location', 'De laatste vestiging kan niet verwijderd worden.');
        }
        foreach (['POS_tickets', 'POS_orders', 'POS_cash_sessions', 'POS_z_reports', 'POS_journal_heads', 'POS_events', 'POS_guest_orders'] as $table) {
            if ($this->db->query("SELECT 1 FROM $table WHERE organization_id = ? AND location_id = ? LIMIT 1", [$org, $id])->fetchColumn() !== false) {
                throw HttpException::conflict('has_history', 'Deze vestiging heeft al historiek (verkoop, kassa of evenementen). Sluit ze in plaats van ze te verwijderen.');
            }
        }
        try {
            $this->db->transaction(function () use ($org, $id): void {
                $this->db->query('DELETE FROM POS_user_location_roles WHERE organization_id = ? AND location_id = ?', [$org, $id]);
                $this->db->query('DELETE FROM POS_variant_location_settings WHERE organization_id = ? AND location_id = ?', [$org, $id]);
                $this->db->query('DELETE FROM POS_qr_points WHERE organization_id = ? AND location_id = ?', [$org, $id]);
                $this->db->query('DELETE FROM POS_tables WHERE organization_id = ? AND location_id = ?', [$org, $id]);
                $this->db->query('DELETE FROM POS_floor_areas WHERE organization_id = ? AND location_id = ?', [$org, $id]);
                $this->db->query('DELETE FROM POS_locations WHERE organization_id = ? AND id = ?', [$org, $id]);
            });
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1451) {
                throw HttpException::conflict('has_history', 'Er hangen nog toestellen, printers of andere gegevens aan deze vestiging. Verwijder die eerst, of sluit de vestiging.');
            }
            throw $e;
        }
        $this->audit->record($org, 'location.deleted', null, $ctx->userId, null, 'location', $id, ['name' => $loc['name']]);
        if ($loc['status'] === 'active') {
            $this->subscriptions->priceChanged($org, $ctx->userId, 'vestiging "' . $loc['name'] . '" verwijderd', $before);
        }
    }

    // ---------------------------------------------------------------- hulp

    /**
     * Een betalende wijziging moet bevestigd worden met het bedrag dat het scherm toonde
     * (confirm_monthly_cents): zo wordt niemand verrast door een hogere maandprijs.
     *
     * @param array<string, mixed> $data
     * @param array{active: int, qr: int} $after
     */
    private function confirmPrice(int $org, array $data, array $after): void
    {
        $q = $this->subscriptions->quote($org, $after);
        if (!$q['free'] && $q['after_cents'] !== $q['before_cents'] && ($data['confirm_monthly_cents'] ?? null) !== $q['after_cents']) {
            throw new HttpException(409, 'price_confirmation_required', 'Bevestig de nieuwe maandprijs van € ' . number_format($q['after_cents'] / 100, 2, ',', '.') . '.',
                [], null);
        }
    }

    /** @param array<string, mixed> $data @return array<string, string|null> */
    private function fields(array $data, bool $new): array
    {
        $in = new Input($data);
        $f = [
            'name' => $in->string('name', true, 150, 2),
            'street' => $in->string('street', false, 150),
            'postal_code' => $in->string('postal_code', false, 10),
            'city' => $in->string('city', false, 100),
            'establishment_number' => $in->string('establishment_number', false, 20),
        ];
        if ($f['establishment_number'] !== null && preg_match('/^[0-9.\s]{10,14}$/', $f['establishment_number']) !== 1) {
            $in->addError('establishment_number', 'Een vestigingseenheidsnummer heeft 10 cijfers (bv. 2.123.456.789).');
        }
        $in->validate();

        return $f;
    }

    private function assertUniqueName(int $org, string $name, ?int $except): void
    {
        if ($this->db->query('SELECT 1 FROM POS_locations WHERE organization_id = ? AND name = ? AND id <> ?', [$org, $name, $except ?? 0])->fetchColumn() !== false) {
            throw ValidationException::field('name', 'Er is al een vestiging met die naam.');
        }
    }

    /** @return array<string, mixed> */
    private function find(int $org, int $id): array
    {
        $l = $this->db->query('SELECT * FROM POS_locations WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();

        return $l === false ? throw HttpException::notFound() : $l;
    }

    private function owner(AuthContext $ctx): void
    {
        if (!$ctx->can(Permission::ORGANIZATION_MANAGE)) {
            throw HttpException::forbidden('Alleen de eigenaar beheert de vestigingen.');
        }
    }
}
