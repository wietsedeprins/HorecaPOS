<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;

/**
 * Rate limiting in de database (geen Redis beschikbaar).
 *
 * Sleutels worden gehasht opgeslagen, zodat e-mail- en IP-adressen niet leesbaar in de
 * tabel staan. Oude rijen worden opportunistisch opgeruimd (geen cron).
 */
final class RateLimiter
{
    public function __construct(
        private Database $db,
        private ClockInterface $clock,
    ) {
    }

    /** Resterende blokkeertijd in seconden, of 0 als er geen blokkade is. */
    public function lockedFor(string $key): int
    {
        $row = $this->db->query(
            'SELECT locked_until FROM POS_auth_throttle WHERE throttle_key = ?',
            [TokenGenerator::hash($key)],
        )->fetch();
        if ($row === false || $row['locked_until'] === null) {
            return 0;
        }
        $remaining = strtotime($row['locked_until'] . ' UTC') - $this->clock->now()->getTimestamp();

        return max(0, $remaining);
    }

    /**
     * Registreert een mislukte poging.
     *
     * @return bool true als de sleutel nu geblokkeerd is
     */
    public function hit(string $key, int $maxAttempts, int $windowSeconds, int $lockSeconds): bool
    {
        $hash = TokenGenerator::hash($key);
        $now = $this->clock->now();
        $nowDb = SystemClock::toDb($now);

        return $this->db->transaction(function () use ($hash, $now, $nowDb, $maxAttempts, $windowSeconds, $lockSeconds): bool {
            $this->db->query(
                'INSERT IGNORE INTO POS_auth_throttle (throttle_key, attempts, window_started_at, updated_at) VALUES (?, 0, ?, ?)',
                [$hash, $nowDb, $nowDb],
            );
            $row = $this->db->query(
                'SELECT attempts, window_started_at FROM POS_auth_throttle WHERE throttle_key = ? FOR UPDATE',
                [$hash],
            )->fetch();

            $windowStart = strtotime($row['window_started_at'] . ' UTC');
            $attempts = (int) $row['attempts'];
            if ($now->getTimestamp() - $windowStart >= $windowSeconds) {
                $attempts = 0;
                $windowStart = $now->getTimestamp();
            }
            $attempts++;
            $locked = $attempts >= $maxAttempts;

            $this->db->query(
                'UPDATE POS_auth_throttle SET attempts = ?, window_started_at = ?, locked_until = ?, updated_at = ? WHERE throttle_key = ?',
                [
                    $locked ? 0 : $attempts,
                    $locked ? $nowDb : gmdate('Y-m-d H:i:s', $windowStart) . '.000',
                    $locked ? SystemClock::toDb($now->modify('+' . $lockSeconds . ' seconds')) : null,
                    $nowDb,
                    $hash,
                ],
            );

            return $locked;
        });
    }

    public function clear(string $key): void
    {
        $this->db->query('DELETE FROM POS_auth_throttle WHERE throttle_key = ?', [TokenGenerator::hash($key)]);
    }

    /** Verwijdert rijen die langer dan 24 uur niet gewijzigd zijn. */
    public function prune(): void
    {
        $this->db->query(
            'DELETE FROM POS_auth_throttle WHERE updated_at < ? AND (locked_until IS NULL OR locked_until < ?) LIMIT 200',
            [SystemClock::toDb($this->clock->now()->modify('-1 day')), SystemClock::toDb($this->clock->now())],
        );
    }
}
