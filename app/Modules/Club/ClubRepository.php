<?php

declare(strict_types=1);

namespace App\Modules\Club;

use App\Core\Database\Database;

/** Sprint 9: gedeelde opzoekingen voor drankkaart, evenement en ledenprijzen. */
final class ClubRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return array{id: int, name: string}|null het evenement dat nu actief is in de vestiging */
    public function activeEvent(int $org, int $locationId): ?array
    {
        $row = $this->db->query('SELECT id, name FROM POS_events WHERE organization_id = ? AND active_location_id = ?', [$org, $locationId])->fetch();

        return $row === false ? null : ['id' => (int) $row['id'], 'name' => (string) $row['name']];
    }

    /** Waarde van één vakje in de vestiging, of null als de drankkaart er niet gebruikt wordt. */
    public function tokenValue(int $org, int $locationId): ?int
    {
        $v = $this->db->query('SELECT token_value_cents FROM POS_locations WHERE organization_id = ? AND id = ?', [$org, $locationId])->fetchColumn();

        return $v === false || $v === null ? null : (int) $v;
    }

    public function memberPricesEnabled(int $org): bool
    {
        return (bool) $this->db->query('SELECT member_prices_enabled FROM POS_organizations WHERE id = ?', [$org])->fetchColumn();
    }
}
