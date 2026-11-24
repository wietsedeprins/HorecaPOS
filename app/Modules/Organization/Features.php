<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Database\Database;
use App\Core\Http\ValidationException;
use App\Modules\Audit\AuditLogger;

/**
 * Functies aan of uit per organisatie (Sprint 13, R1). Een uitgeschakelde functie verdwijnt in
 * Beheer, aan de kassa en in het productformulier, en de server weigert ze. De gegevens blijven
 * bewaard: aanzetten maakt alles weer zichtbaar.
 *
 *  tokens        drankkaart (papier en saldo)        POS_organizations.feature_tokens
 *  members       ledenbeheer (lijst, lidgeld, kaart)  POS_organizations.feature_members
 *  member_prices ledenprijzen (knop "Lid")            POS_organizations.member_prices_enabled
 *  events        evenementen                          POS_organizations.feature_events
 *  stock         voorraad                             POS_organizations.feature_stock
 */
final class Features
{
    public const COLUMNS = ['tokens' => 'feature_tokens', 'members' => 'feature_members', 'member_prices' => 'member_prices_enabled',
        'events' => 'feature_events', 'stock' => 'feature_stock'];

    public function __construct(private Database $db, private AuditLogger $audit)
    {
    }

    /** @return array{tokens: bool, members: bool, member_prices: bool, events: bool, stock: bool} */
    public function get(int $org): array
    {
        $r = $this->db->query('SELECT ' . implode(', ', self::COLUMNS) . ' FROM POS_organizations WHERE id = ?', [$org])->fetch();
        $out = [];
        foreach (self::COLUMNS as $key => $col) {
            $out[$key] = (bool) ($r[$col] ?? false);
        }

        return $out;
    }

    public function on(int $org, string $feature): bool
    {
        return $this->get($org)[$feature] ?? false;
    }

    /** @param array<string, mixed> $data @return array<string, bool> */
    public function save(int $org, int $userId, array $data): array
    {
        $before = $this->get($org);
        $after = $before;
        foreach (self::COLUMNS as $key => $col) {
            if (array_key_exists($key, $data)) {
                if (!is_bool($data[$key])) {
                    throw ValidationException::field($key, 'Moet aan of uit zijn.');
                }
                $after[$key] = $data[$key];
            }
        }
        $sets = implode(', ', array_map(static fn (string $c): string => "$c = ?", self::COLUMNS));
        $this->db->query("UPDATE POS_organizations SET $sets, catalog_version = catalog_version + 1 WHERE id = ?",
            array_merge(array_map(static fn (bool $v): int => (int) $v, array_values($after)), [$org]));
        $changed = array_filter($after, static fn (bool $v, string $k): bool => $before[$k] !== $v, ARRAY_FILTER_USE_BOTH);
        if ($changed !== []) {
            $this->audit->record($org, 'organization.features_changed', null, $userId, null, 'organization', $org, ['changed' => $changed]);
        }

        return $after;
    }
}
