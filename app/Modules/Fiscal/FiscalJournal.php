<?php

declare(strict_types=1);

namespace App\Modules\Fiscal;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use RuntimeException;

/**
 * Financieel journaal met SHA-256-hashketen per vestiging (beslissing E12).
 *
 * Elke financiële gebeurtenis (ticket, lade, Z-rapport) krijgt een doorlopend volgnummer en
 * hash = SHA-256(prev_hash | location_id | seq | type | payload). Een stille wijziging van een
 * eerdere rij (of van de tickettabellen, zie TicketPayload) breekt de keten en wordt bij de
 * controle gemeld.
 *
 * Gebruik binnen één transactie: reserve() vergrendelt de kop van de keten van de vestiging
 * (alle financiële schrijfacties per vestiging lopen daardoor na elkaar), daarna append().
 */
final class FiscalJournal
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    public function __construct(
        private Database $db,
        private ClockInterface $clock,
    ) {
    }

    /** @return array{location_id: int, organization_id: int, seq: int, prev_hash: string} volgende positie */
    public function reserve(int $org, int $locationId): array
    {
        if (!$this->db->pdo()->inTransaction()) {
            throw new RuntimeException('FiscalJournal::reserve() vereist een lopende transactie.');
        }
        $this->db->query('INSERT IGNORE INTO POS_journal_heads (location_id, organization_id, last_seq, last_hash) VALUES (?, ?, 0, ?)', [$locationId, $org, self::GENESIS]);
        $head = $this->db->query('SELECT organization_id, last_seq, last_hash FROM POS_journal_heads WHERE location_id = ? FOR UPDATE', [$locationId])->fetch();
        if ((int) $head['organization_id'] !== $org) {
            throw new RuntimeException('Journaal hoort bij een andere organisatie.');
        }

        return ['location_id' => $locationId, 'organization_id' => $org, 'seq' => (int) $head['last_seq'] + 1, 'prev_hash' => (string) $head['last_hash']];
    }

    /**
     * @param array{location_id: int, organization_id: int, seq: int, prev_hash: string} $position uit reserve()
     * @param array<string, mixed> $payload
     */
    public function append(array $position, string $type, ?int $entityId, array $payload): string
    {
        $json = self::canonical($payload);
        $hash = self::hash($position['prev_hash'], $position['location_id'], $position['seq'], $type, $json);
        $this->db->query(
            'INSERT INTO POS_fiscal_journal (organization_id, location_id, seq, type, entity_id, payload, prev_hash, hash, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$position['organization_id'], $position['location_id'], $position['seq'], $type, $entityId, $json, $position['prev_hash'], $hash, SystemClock::toDb($this->clock->now())],
        );
        $updated = $this->db->query(
            'UPDATE POS_journal_heads SET last_seq = ?, last_hash = ? WHERE location_id = ? AND last_seq = ?',
            [$position['seq'], $hash, $position['location_id'], $position['seq'] - 1],
        )->rowCount();
        if ($updated !== 1) {
            throw new RuntimeException('Journaalpositie is niet meer geldig (reserve() vergeten?).');
        }

        return $hash;
    }

    public static function hash(string $prevHash, int $locationId, int $seq, string $type, string $payloadJson): string
    {
        return hash('sha256', $prevHash . '|' . $locationId . '|' . $seq . '|' . $type . '|' . $payloadJson);
    }

    /** Canonieke JSON: sleutels gesorteerd (recursief), geen escapes voor unicode/slashes. */
    public static function canonical(array $payload): string
    {
        return json_encode(self::sortKeys($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map([self::class, 'sortKeys'], $value);
    }

    public function lastSeq(int $locationId): int
    {
        return (int) $this->db->query('SELECT COALESCE(MAX(seq), 0) FROM POS_fiscal_journal WHERE location_id = ?', [$locationId])->fetchColumn();
    }

    /**
     * Controleert de keten vanaf $fromSeq, maximaal $limit rijen (blijft onder de 30 s van de hosting).
     * $rebuild(type, entity_id) mag de payload opnieuw opbouwen uit de brontabellen; verschilt die
     * van het journaal, dan is de brontabel gewijzigd.
     *
     * @param (callable(string, ?int): ?array<string, mixed>)|null $rebuild
     * @return array{status: string, checked: int, last_seq: int, next_from: ?int, broken_at: ?int, problem: ?string}
     */
    public function verify(int $org, int $locationId, int $fromSeq = 1, int $limit = 2000, ?callable $rebuild = null): array
    {
        $fromSeq = max(1, $fromSeq);
        $last = $this->lastSeq($locationId);
        $prev = self::GENESIS;
        if ($fromSeq > 1) {
            $prev = $this->db->query('SELECT hash FROM POS_fiscal_journal WHERE location_id = ? AND seq = ?', [$locationId, $fromSeq - 1])->fetchColumn();
            if ($prev === false) {
                return $this->result('broken', 0, $last, null, $fromSeq - 1, 'Journaalpositie ontbreekt.');
            }
        }
        $rows = $this->db->query(
            'SELECT organization_id, seq, type, entity_id, payload, prev_hash, hash FROM POS_fiscal_journal WHERE location_id = ? AND seq >= ? ORDER BY seq LIMIT ' . max(1, min($limit, 5000)),
            [$locationId, $fromSeq],
        )->fetchAll();
        $expected = $fromSeq;
        $checked = 0;
        foreach ($rows as $row) {
            $seq = (int) $row['seq'];
            if ($seq !== $expected) {
                return $this->result('broken', $checked, $last, null, $expected, 'Journaalpositie ontbreekt (gat in de nummering).');
            }
            if ((int) $row['organization_id'] !== $org) {
                return $this->result('broken', $checked, $last, null, $seq, 'Rij hoort bij een andere organisatie.');
            }
            if ($row['prev_hash'] !== $prev) {
                return $this->result('broken', $checked, $last, null, $seq, 'Koppeling met de vorige rij klopt niet.');
            }
            if (self::hash($prev, $locationId, $seq, (string) $row['type'], (string) $row['payload']) !== $row['hash']) {
                return $this->result('broken', $checked, $last, null, $seq, 'Inhoud gewijzigd na registratie.');
            }
            if ($rebuild !== null) {
                $rebuilt = $rebuild((string) $row['type'], $row['entity_id'] !== null ? (int) $row['entity_id'] : null);
                if ($rebuilt !== null && self::canonical($rebuilt) !== $row['payload']) {
                    return $this->result('broken', $checked, $last, null, $seq, 'Gegevens in de brontabel verschillen van het journaal.');
                }
            }
            $prev = (string) $row['hash'];
            $expected++;
            $checked++;
        }
        if ($expected - 1 >= $last) {
            $head = $this->db->query('SELECT last_seq, last_hash FROM POS_journal_heads WHERE location_id = ?', [$locationId])->fetch();
            if ($last > 0 && ($head === false || (int) $head['last_seq'] !== $last || $head['last_hash'] !== $prev)) {
                return $this->result('broken', $checked, $last, null, $last, 'Laatste rij ontbreekt of kop van de keten klopt niet.');
            }

            return $this->result('intact', $checked, $last, null, null, null);
        }

        return $this->result('partial', $checked, $last, $expected, null, null);
    }

    /** @return array{status: string, checked: int, last_seq: int, next_from: ?int, broken_at: ?int, problem: ?string} */
    private function result(string $status, int $checked, int $last, ?int $nextFrom, ?int $brokenAt, ?string $problem): array
    {
        return ['status' => $status, 'checked' => $checked, 'last_seq' => $last, 'next_from' => $nextFrom, 'broken_at' => $brokenAt, 'problem' => $problem];
    }
}
