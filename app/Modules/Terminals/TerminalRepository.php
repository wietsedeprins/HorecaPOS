<?php

declare(strict_types=1);

namespace App\Modules\Terminals;

use App\Core\Database\Database;

/** Opslag van aanbieders, terminals en terminalbetalingen (Sprint 7). */
final class TerminalRepository
{
    private const PAYMENT_INT = ['id', 'organization_id', 'location_id', 'terminal_id', 'device_id', 'user_id', 'refund_of_id', 'amount_cents', 'tip_cents', 'ticket_id', 'resolved_by_user_id'];

    public function __construct(private Database $db)
    {
    }

    // ---------------------------------------------------------------- aanbieder

    /** @return array<string, mixed>|null de actieve aanbieder van de organisatie */
    public function activeProvider(int $org): ?array
    {
        $row = $this->db->query('SELECT * FROM POS_payment_providers WHERE organization_id = ? AND is_active = 1 ORDER BY id LIMIT 1', [$org])->fetch();

        return $row === false ? null : self::castProvider($row);
    }

    /** @return array<string, mixed>|null */
    public function provider(int $org, int $id): ?array
    {
        $row = $this->db->query('SELECT * FROM POS_payment_providers WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();

        return $row === false ? null : self::castProvider($row);
    }

    /** @return array<string, mixed>|null */
    public function providerByType(int $org, string $provider): ?array
    {
        $row = $this->db->query('SELECT * FROM POS_payment_providers WHERE organization_id = ? AND provider = ?', [$org, $provider])->fetch();

        return $row === false ? null : self::castProvider($row);
    }

    /** @return array<string, mixed>|null */
    public function providerByWebhookHash(string $hash): ?array
    {
        // Sprint 26: ook een niet-actieve Mollie (alleen voor QR op de kiosk); de dienst beslist.
        $row = $this->db->query('SELECT * FROM POS_payment_providers WHERE webhook_token_hash = ?', [$hash])->fetch();

        return $row === false ? null : self::castProvider($row);
    }

    /** @param array<string, mixed> $fields */
    public function insertProvider(int $org, string $provider, array $fields): int
    {
        $cols = array_merge(['organization_id', 'provider'], array_keys($fields));
        $this->db->query(
            'INSERT INTO POS_payment_providers (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')',
            array_merge([$org, $provider], array_values($fields)),
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @param array<string, mixed> $fields */
    public function updateProvider(int $org, int $id, array $fields): void
    {
        $this->update('POS_payment_providers', $org, $id, $fields);
    }

    public function activateOnly(int $org, int $providerId): void
    {
        $this->db->query('UPDATE POS_payment_providers SET is_active = (id = ?) WHERE organization_id = ?', [$providerId, $org]);
    }

    // ---------------------------------------------------------------- terminals

    /** @return list<array<string, mixed>> */
    public function terminals(int $org, int $locationId): array
    {
        $rows = $this->db->query(
            'SELECT t.*, p.provider FROM POS_payment_terminals t JOIN POS_payment_providers p ON p.organization_id = t.organization_id AND p.id = t.provider_id
              WHERE t.organization_id = ? AND t.location_id = ? AND t.is_active = 1 ORDER BY t.name, t.id',
            [$org, $locationId],
        )->fetchAll();

        return array_map([self::class, 'castTerminal'], $rows);
    }

    /** @return array<string, mixed>|null */
    public function terminal(int $org, int $id): ?array
    {
        $row = $this->db->query(
            'SELECT t.*, p.provider FROM POS_payment_terminals t JOIN POS_payment_providers p ON p.organization_id = t.organization_id AND p.id = t.provider_id
              WHERE t.organization_id = ? AND t.id = ?',
            [$org, $id],
        )->fetch();

        return $row === false ? null : self::castTerminal($row);
    }

    /** @return array<string, mixed>|null terminal van een kassatoestel (actief, aanbieder actief) */
    public function deviceTerminal(int $org, int $deviceId): ?array
    {
        $row = $this->db->query(
            'SELECT t.*, p.provider FROM POS_devices d
               JOIN POS_payment_terminals t ON t.organization_id = d.organization_id AND t.id = d.payment_terminal_id AND t.is_active = 1
               JOIN POS_payment_providers p ON p.organization_id = t.organization_id AND p.id = t.provider_id AND p.is_active = 1
              WHERE d.organization_id = ? AND d.id = ?',
            [$org, $deviceId],
        )->fetch();

        return $row === false ? null : self::castTerminal($row);
    }

    public function insertTerminal(int $org, int $locationId, int $providerId, string $externalId, string $name, string $status): int
    {
        $existing = $this->db->query('SELECT id FROM POS_payment_terminals WHERE provider_id = ? AND external_id = ?', [$providerId, $externalId])->fetchColumn();
        if ($existing !== false) {
            $this->db->query('UPDATE POS_payment_terminals SET name = ?, status = ?, is_active = 1, location_id = ? WHERE id = ?', [$name, $status, $locationId, $existing]);

            return (int) $existing;
        }
        $this->db->query(
            'INSERT INTO POS_payment_terminals (organization_id, location_id, provider_id, external_id, name, status) VALUES (?, ?, ?, ?, ?, ?)',
            [$org, $locationId, $providerId, $externalId, $name, $status],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @param array<string, mixed> $fields */
    public function updateTerminal(int $org, int $id, array $fields): void
    {
        $this->update('POS_payment_terminals', $org, $id, $fields);
    }

    /** @return list<array{id: int, name: string, type: string, payment_terminal_id: ?int}> kassatoestellen (en kiosken, Sprint 25) van de vestiging */
    public function posDevices(int $org, int $locationId): array
    {
        $rows = $this->db->query(
            "SELECT id, name, type, payment_terminal_id FROM POS_devices
              WHERE organization_id = ? AND location_id = ? AND type IN ('pos', 'tablet', 'handheld', 'kiosk') AND revoked_at IS NULL AND archived_at IS NULL ORDER BY name, id",
            [$org, $locationId],
        )->fetchAll();

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'name' => $r['name'], 'type' => $r['type'],
            'payment_terminal_id' => $r['payment_terminal_id'] !== null ? (int) $r['payment_terminal_id'] : null,
        ], $rows);
    }

    /** @return array<string, mixed>|null */
    public function posDevice(int $org, int $deviceId): ?array
    {
        $row = $this->db->query("SELECT id, location_id, type FROM POS_devices WHERE organization_id = ? AND id = ? AND revoked_at IS NULL", [$org, $deviceId])->fetch();

        return $row === false ? null : ['id' => (int) $row['id'], 'location_id' => (int) $row['location_id'], 'type' => $row['type']];
    }

    public function assign(int $org, int $deviceId, ?int $terminalId): void
    {
        $this->db->query('UPDATE POS_devices SET payment_terminal_id = ? WHERE organization_id = ? AND id = ?', [$terminalId, $org, $deviceId]);
    }

    public function unassignTerminal(int $org, int $terminalId): void
    {
        $this->db->query('UPDATE POS_devices SET payment_terminal_id = NULL WHERE organization_id = ? AND payment_terminal_id = ?', [$org, $terminalId]);
    }

    // ---------------------------------------------------------------- betalingen

    /** @param array<string, mixed> $fields */
    public function insertPayment(array $fields): int
    {
        $cols = array_keys($fields);
        $this->db->query(
            'INSERT INTO POS_terminal_payments (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')',
            array_values($fields),
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @param array<string, mixed> $fields */
    public function updatePayment(int $org, int $id, array $fields): void
    {
        $this->update('POS_terminal_payments', $org, $id, $fields);
    }

    /** @return array<string, mixed>|null */
    public function paymentByUuid(string $uuidBin, bool $forUpdate = false): ?array
    {
        $row = $this->db->query('SELECT * FROM POS_terminal_payments WHERE uuid = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$uuidBin])->fetch();

        return $row === false ? null : self::castPayment($row);
    }

    /** @return array<string, mixed>|null */
    public function payment(int $org, int $id, bool $forUpdate = false): ?array
    {
        $row = $this->db->query('SELECT * FROM POS_terminal_payments WHERE organization_id = ? AND id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$org, $id])->fetch();

        return $row === false ? null : self::castPayment($row);
    }

    /** @return array<string, mixed>|null */
    public function paymentByClientTxn(int $org, string $clientTxnId): ?array
    {
        $row = $this->db->query('SELECT * FROM POS_terminal_payments WHERE organization_id = ? AND provider_client_txn_id = ? ORDER BY id DESC LIMIT 1', [$org, $clientTxnId])->fetch();

        return $row === false ? null : self::castPayment($row);
    }

    /** @return array<string, mixed>|null */
    public function pendingOnTerminal(int $org, int $terminalId): ?array
    {
        $row = $this->db->query("SELECT * FROM POS_terminal_payments WHERE organization_id = ? AND open_terminal_id = ?", [$org, $terminalId])->fetch();

        return $row === false ? null : self::castPayment($row);
    }

    /**
     * Betaald, maar (nog) aan geen ticket gekoppeld en niet afgehandeld (H7).
     *
     * @return list<array<string, mixed>>
     */
    public function unattached(int $org, int $locationId): array
    {
        $rows = $this->db->query(
            "SELECT * FROM POS_terminal_payments
              WHERE organization_id = ? AND location_id = ? AND status = 'succeeded' AND ticket_id IS NULL AND resolved_at IS NULL
              ORDER BY id",
            [$org, $locationId],
        )->fetchAll();

        return array_map([self::class, 'castPayment'], $rows);
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $org, int $locationId, int $limit = 50): array
    {
        $rows = $this->db->query(
            "SELECT p.*, COALESCE(t.name, 'QR-code') AS terminal_name, u.display_name AS user_name, k.number AS ticket_number
               FROM POS_terminal_payments p
               LEFT JOIN POS_payment_terminals t ON t.organization_id = p.organization_id AND t.id = p.terminal_id
               JOIN POS_users u ON u.organization_id = p.organization_id AND u.id = p.user_id
               LEFT JOIN POS_tickets k ON k.organization_id = p.organization_id AND k.id = p.ticket_id
              WHERE p.organization_id = ? AND p.location_id = ? ORDER BY p.id DESC LIMIT " . max(1, min(200, $limit)),
            [$org, $locationId],
        )->fetchAll();

        return array_map(static fn (array $r): array => self::castPayment($r) + [
            'terminal_name' => $r['terminal_name'], 'user_name' => $r['user_name'], 'ticket_number' => $r['ticket_number'] !== null ? (int) $r['ticket_number'] : null,
        ], $rows);
    }

    public function refundedCents(int $org, int $saleId): int
    {
        return (int) $this->db->query(
            "SELECT COALESCE(SUM(amount_cents), 0) FROM POS_terminal_payments WHERE organization_id = ? AND refund_of_id = ? AND status IN ('pending', 'succeeded')",
            [$org, $saleId],
        )->fetchColumn();
    }

    /** @return list<array<string, mixed>> geslaagde terminalbetalingen van een ticket */
    public function salesOfTicket(int $org, int $ticketId): array
    {
        $rows = $this->db->query(
            "SELECT p.* FROM POS_terminal_payments p WHERE p.organization_id = ? AND p.ticket_id = ? AND p.kind = 'sale' AND p.status = 'succeeded' ORDER BY p.id",
            [$org, $ticketId],
        )->fetchAll();

        return array_map([self::class, 'castPayment'], $rows);
    }

    // ---------------------------------------------------------------- intern

    /** @param array<string, mixed> $fields */
    private function update(string $table, int $org, int $id, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        $set = implode(', ', array_map(static fn (string $c): string => "$c = ?", array_keys($fields)));
        $this->db->query("UPDATE $table SET $set WHERE organization_id = ? AND id = ?", array_merge(array_values($fields), [$org, $id]));
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function castProvider(array $r): array
    {
        $r['id'] = (int) $r['id'];
        $r['organization_id'] = (int) $r['organization_id'];
        $r['is_active'] = (bool) $r['is_active'];

        return $r;
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function castTerminal(array $r): array
    {
        foreach (['id', 'organization_id', 'location_id', 'provider_id'] as $k) {
            $r[$k] = (int) $r[$k];
        }
        $r['is_active'] = (bool) $r['is_active'];

        return $r;
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function castPayment(array $r): array
    {
        foreach (self::PAYMENT_INT as $k) {
            if (array_key_exists($k, $r) && $r[$k] !== null) {
                $r[$k] = (int) $r[$k];
            }
        }

        return $r;
    }
}
