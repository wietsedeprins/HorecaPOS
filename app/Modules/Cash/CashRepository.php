<?php

declare(strict_types=1);

namespace App\Modules\Cash;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;

/** SQL voor kassalades en ladebewegingen (bewegingen zijn append-only). */
final class CashRepository
{
    public function __construct(
        private Database $db,
        private ClockInterface $clock,
    ) {
    }

    private function now(): string
    {
        return SystemClock::toDb($this->clock->now());
    }

    /** @return array<string, mixed>|null */
    public function openForDevice(int $org, int $deviceId, bool $forUpdate = false): ?array
    {
        $row = $this->db->query(
            "SELECT * FROM POS_cash_sessions WHERE organization_id = ? AND open_device_id = ?" . ($forUpdate ? ' FOR UPDATE' : ''),
            [$org, $deviceId],
        )->fetch();

        return $row === false ? null : $this->cast($row);
    }

    /** @return array<string, mixed>|null */
    public function find(int $org, int $id): ?array
    {
        $row = $this->db->query('SELECT * FROM POS_cash_sessions WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();

        return $row === false ? null : $this->cast($row);
    }

    public function insertSession(int $org, int $locationId, int $deviceId, int $floatCents, int $userId): int
    {
        $this->db->query(
            'INSERT INTO POS_cash_sessions (organization_id, location_id, device_id, opening_float_cents, opened_by_user_id, opened_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$org, $locationId, $deviceId, $floatCents, $userId, $this->now()],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function insertMovement(int $org, int $sessionId, string $type, int $amountCents, ?int $ticketId, ?string $reason, int $userId, ?int $categoryId = null, ?int $eventId = null): int
    {
        $this->db->query(
            'INSERT INTO POS_cash_movements (organization_id, cash_session_id, type, amount_cents, ticket_id, reason, user_id, created_at, category_id, event_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$org, $sessionId, $type, $amountCents, $ticketId, $reason, $userId, $this->now(), $categoryId, $eventId],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @return array<string, int> som per bewegingstype */
    public function totals(int $org, int $sessionId): array
    {
        $rows = $this->db->query('SELECT type, SUM(amount_cents) FROM POS_cash_movements WHERE organization_id = ? AND cash_session_id = ? GROUP BY type', [$org, $sessionId])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $out = ['opening_float' => 0, 'sale' => 0, 'refund' => 0, 'paid_in' => 0, 'paid_out' => 0, 'no_sale' => 0];
        foreach ($rows as $type => $sum) {
            $out[$type] = (int) $sum;
        }

        return $out;
    }

    public function close(int $org, int $sessionId, int $userId, int $expected, int $counted, ?string $counts, ?string $note): bool
    {
        return $this->db->query(
            "UPDATE POS_cash_sessions SET status = 'closed', closed_by_user_id = ?, closed_at = ?, expected_cents = ?, counted_cents = ?, difference_cents = ?, counts = ?, note = ?
              WHERE organization_id = ? AND id = ? AND status = 'open'",
            [$userId, $this->now(), $expected, $counted, $counted - $expected, $counts, $note, $org, $sessionId],
        )->rowCount() === 1;
    }

    public function openCountAtLocation(int $org, int $locationId): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM POS_cash_sessions WHERE organization_id = ? AND location_id = ? AND status = 'open'", [$org, $locationId])->fetchColumn();
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function cast(array $row): array
    {
        foreach (['id', 'organization_id', 'location_id', 'device_id', 'opening_float_cents', 'opened_by_user_id', 'closed_by_user_id', 'expected_cents', 'counted_cents', 'difference_cents'] as $k) {
            if ($row[$k] !== null) {
                $row[$k] = (int) $row[$k];
            }
        }
        unset($row['open_device_id']);

        return $row;
    }
}
