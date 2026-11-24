<?php

declare(strict_types=1);

namespace App\Modules\Club;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Services\Security\PinHasher;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Sprint 9: instellingen van de vereniging (vakjeswaarde, ledenprijzen), kascategorieën (B5) en
 * vrijwilligers (B4: einddatum, snel toevoegen op de kassa).
 */
final class ClubService
{
    public const DIRECTIONS = ['in', 'out', 'both'];
    private const DEFAULT_CATEGORIES = [['Aankopen', 'out', 1], ['Storting naar de bank', 'out', 2], ['Wisselgeld van de bank', 'in', 3], ['Onkostenvergoeding', 'out', 4], ['Andere', 'both', 9]];

    public function __construct(
        private Database $db,
        private ClubRepository $club,
        private AuditLogger $audit,
        private ClockInterface $clock,
        private PinHasher $pins,
    ) {
    }

    // ---------------------------------------------------------------- instellingen

    /** @return array<string, mixed> */
    public function settings(int $org, int $loc): array
    {
        return [
            'token_value_cents' => $this->club->configuredTokenValue($org, $loc),
            'member_prices_enabled' => $this->club->memberPricesEnabled($org),
            'features' => ['tokens' => $this->club->featureOn($org, 'feature_tokens'), 'events' => $this->club->featureOn($org, 'feature_events'), 'members' => $this->club->featureOn($org, 'feature_members')],
            'categories' => $this->categories($org, false),
        ];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function saveSettings(int $org, int $loc, int $userId, array $data): array
    {
        $in = new Input($data);
        $token = $in->int('token_value_cents', false, 1, 100000);
        $in->validate();
        $member = $data['member_prices_enabled'] ?? null;
        if (!is_bool($member)) {
            throw ValidationException::field('member_prices_enabled', 'Moet true of false zijn.');
        }
        $before = $this->settings($org, $loc);
        $this->db->transaction(function () use ($org, $loc, $userId, $token, $member, $before): void {
            $this->db->query('UPDATE POS_locations SET token_value_cents = ? WHERE organization_id = ? AND id = ?', [$token, $org, $loc]);
            $this->db->query('UPDATE POS_organizations SET member_prices_enabled = ?, catalog_version = catalog_version + 1 WHERE id = ?', [(int) $member, $org]);
            $this->audit->record($org, 'club.settings_changed', $loc, $userId, null, 'location', $loc, [
                'token_value_cents' => [$before['token_value_cents'], $token],
                'member_prices_enabled' => [$before['member_prices_enabled'], $member],
            ]);
        });

        return $this->settings($org, $loc);
    }

    // ---------------------------------------------------------------- kascategorieën (B5)

    /** @return list<array{id: int, name: string, direction: string, is_active: bool}> */
    public function categories(int $org, bool $activeOnly): array
    {
        $this->ensureDefaults($org);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => $r['name'], 'direction' => $r['direction'], 'is_active' => (bool) $r['is_active']],
            $this->db->query('SELECT id, name, direction, is_active FROM POS_cash_categories WHERE organization_id = ?' . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY sort_order, name', [$org])->fetchAll());
    }

    /** @param array<string, mixed> $data */
    public function saveCategory(int $org, ?int $id, int $userId, array $data): int
    {
        $in = new Input($data);
        $name = trim((string) $in->string('name', true, 60, 2));
        $direction = (string) $in->oneOf('direction', self::DIRECTIONS, true);
        $in->validate();
        $active = ($data['is_active'] ?? true) !== false;
        if ($id !== null && $this->db->query('SELECT 1 FROM POS_cash_categories WHERE organization_id = ? AND id = ?', [$org, $id])->fetchColumn() === false) {
            throw HttpException::notFound();
        }
        if ($this->db->query('SELECT 1 FROM POS_cash_categories WHERE organization_id = ? AND name = ? AND id <> ?', [$org, $name, $id ?? 0])->fetchColumn() !== false) {
            throw ValidationException::field('name', 'Deze categorie bestaat al.');
        }
        if ($id === null) {
            $sort = (int) $this->db->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM POS_cash_categories WHERE organization_id = ?', [$org])->fetchColumn();
            $this->db->query('INSERT INTO POS_cash_categories (organization_id, name, direction, is_active, sort_order) VALUES (?, ?, ?, ?, ?)', [$org, $name, $direction, (int) $active, min($sort, 65535)]);
            $id = (int) $this->db->pdo()->lastInsertId();
        } else {
            $this->db->query('UPDATE POS_cash_categories SET name = ?, direction = ?, is_active = ? WHERE organization_id = ? AND id = ?', [$name, $direction, (int) $active, $org, $id]);
        }
        $this->audit->record($org, 'club.cash_category_saved', null, $userId, null, 'cash_category', $id, ['name' => $name, 'direction' => $direction, 'is_active' => $active]);

        return $id;
    }

    /** Controleert een categorie voor een beweging in of uit de lade. */
    public function categoryFor(int $org, ?int $categoryId, string $type): ?int
    {
        if ($categoryId === null || $type === 'no_sale') {
            return null;
        }
        $direction = $this->db->query('SELECT direction FROM POS_cash_categories WHERE organization_id = ? AND id = ? AND is_active = 1', [$org, $categoryId])->fetchColumn();
        $wanted = $type === 'paid_in' ? 'in' : 'out';
        if ($direction === false || ($direction !== 'both' && $direction !== $wanted)) {
            throw ValidationException::field('category_id', 'Deze categorie past niet bij deze beweging.');
        }

        return $categoryId;
    }

    /** Nieuwe organisaties (en bestaande zonder categorieën) krijgen de standaardlijst. */
    private function ensureDefaults(int $org): void
    {
        if ($this->db->query('SELECT 1 FROM POS_cash_categories WHERE organization_id = ? LIMIT 1', [$org])->fetchColumn() !== false) {
            return;
        }
        foreach (self::DEFAULT_CATEGORIES as [$name, $direction, $sort]) {
            $this->db->query('INSERT IGNORE INTO POS_cash_categories (organization_id, name, direction, sort_order) VALUES (?, ?, ?, ?)', [$org, $name, $direction, $sort]);
        }
    }

    // ---------------------------------------------------------------- vrijwilligers (B4)

    /**
     * "Geldig tot en met" dag D = tot het wisseluur van de bedrijfsdag na D (bv. zaterdag → zondag 05:00),
     * zodat een fuif die na middernacht doorloopt, niet halverwege stopt.
     */
    public function validUntilUtc(int $org, string $date): string
    {
        $loc = $this->db->query('SELECT o.timezone, l.business_day_starts_at FROM POS_locations l JOIN POS_organizations o ON o.id = l.organization_id WHERE l.organization_id = ? ORDER BY l.id LIMIT 1', [$org])->fetch();
        $tz = new DateTimeZone((string) ($loc['timezone'] ?? 'Europe/Brussels'));
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw ValidationException::field('valid_until', 'Datum als JJJJ-MM-DD.');
        }
        [$h, $m] = array_map('intval', explode(':', (string) ($loc['business_day_starts_at'] ?? '05:00:00')));
        $until = $day->modify('+1 day')->setTime($h, $m);
        if ($until <= $this->clock->now()) {
            throw ValidationException::field('valid_until', 'Die datum ligt al in het verleden.');
        }

        return SystemClock::toDb($until);
    }

    /**
     * Snel een vrijwilliger toevoegen op de kassa (door wie personeel mag beheren): naam, PIN,
     * rol "Bediening" in deze vestiging, geldig tot en met de gekozen dag (standaard vandaag).
     *
     * @param array<string, mixed> $device
     * @param array{id: int, display_name: string, permissions: list<string>} $staff
     * @param array<string, mixed> $data
     * @return array{id: int, display_name: string, valid_until: string}
     */
    public function quickVolunteer(array $device, array $staff, array $data): array
    {
        if (!in_array(Permission::USERS_MANAGE, $staff['permissions'], true)) {
            throw HttpException::forbidden('Alleen wie personeel mag beheren, kan een vrijwilliger toevoegen.');
        }
        $in = new Input($data);
        $name = trim((string) $in->string('display_name', true, 60, 2));
        $pin = (string) $in->secret('pin', true, 12);
        $date = $in->string('until', false, 10);
        $in->validate();
        PinHasher::assertAcceptable($pin);
        $org = $device['organization_id'];
        $loc = $device['location_id'];
        $date ??= $this->today($org, $loc);
        $until = $this->validUntilUtc($org, $date);
        $role = $this->db->query("SELECT id FROM POS_roles WHERE organization_id = ? AND code = 'waiter'", [$org])->fetchColumn();
        if ($role === false) {
            throw HttpException::conflict('no_role', 'De rol "Bediening" ontbreekt.');
        }

        return $this->db->transaction(function () use ($org, $loc, $device, $staff, $name, $pin, $until, $role): array {
            $now = SystemClock::toDb($this->clock->now());
            $this->db->query(
                'INSERT INTO POS_users (organization_id, display_name, pin_hash, pin_changed_at, valid_until, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$org, $name, $this->pins->hash($pin), $now, $until, $now],
            );
            $id = (int) $this->db->pdo()->lastInsertId();
            $this->db->query('INSERT INTO POS_user_location_roles (organization_id, user_id, location_id, role_id, created_by_user_id, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$org, $id, $loc, (int) $role, $staff['id'], $now]);
            $this->audit->record($org, 'user.volunteer_created', $loc, $staff['id'], $device['id'], 'user', $id, ['display_name' => $name, 'valid_until' => $until]);

            return ['id' => $id, 'display_name' => $name, 'valid_until' => $until];
        });
    }

    private function today(int $org, int $loc): string
    {
        $l = $this->db->query('SELECT o.timezone, l.business_day_starts_at FROM POS_locations l JOIN POS_organizations o ON o.id = l.organization_id WHERE l.organization_id = ? AND l.id = ?', [$org, $loc])->fetch();
        $now = $this->clock->now()->setTimezone(new DateTimeZone((string) $l['timezone']));

        return $now->format('H:i:s') < (string) $l['business_day_starts_at'] ? $now->modify('-1 day')->format('Y-m-d') : $now->format('Y-m-d');
    }
}
