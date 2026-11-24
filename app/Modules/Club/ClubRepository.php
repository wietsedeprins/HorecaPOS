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
        // Sprint 13: evenementen uit → geen actief evenement (prijzen, kosten, "alleen tijdens evenementen").
        $row = $this->db->query('SELECT e.id, e.name FROM POS_events e JOIN POS_organizations o ON o.id = e.organization_id AND o.feature_events = 1
            WHERE e.organization_id = ? AND e.active_location_id = ?', [$org, $locationId])->fetch();

        return $row === false ? null : ['id' => (int) $row['id'], 'name' => (string) $row['name']];
    }

    /** Waarde van één vakje in de vestiging, of null als de drankkaart er niet gebruikt wordt. */
    public function tokenValue(int $org, int $locationId): ?int
    {
        // Sprint 13: drankkaart uit → geen vakjes (kassa, afrekenen, opladen).
        $v = $this->db->query('SELECT l.token_value_cents FROM POS_locations l JOIN POS_organizations o ON o.id = l.organization_id AND o.feature_tokens = 1
            WHERE l.organization_id = ? AND l.id = ?', [$org, $locationId])->fetchColumn();

        return $v === false || $v === null ? null : (int) $v;
    }

    /** De ingestelde vakjeswaarde, ook als de drankkaart uit staat (voor de instellingen in Beheer). */
    public function configuredTokenValue(int $org, int $locationId): ?int
    {
        $v = $this->db->query('SELECT token_value_cents FROM POS_locations WHERE organization_id = ? AND id = ?', [$org, $locationId])->fetchColumn();

        return $v === false || $v === null ? null : (int) $v;
    }

    public function featureOn(int $org, string $column): bool
    {
        if (!in_array($column, ['feature_tokens', 'feature_members', 'feature_events', 'feature_stock'], true)) {
            return false;
        }

        return (bool) $this->db->query("SELECT $column FROM POS_organizations WHERE id = ?", [$org])->fetchColumn();
    }

    public function memberPricesEnabled(int $org): bool
    {
        return (bool) $this->db->query('SELECT member_prices_enabled FROM POS_organizations WHERE id = ?', [$org])->fetchColumn();
    }
}
