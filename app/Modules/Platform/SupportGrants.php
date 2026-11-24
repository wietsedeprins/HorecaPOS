<?php

declare(strict_types=1);

namespace App\Modules\Platform;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Modules\Audit\AuditLogger;

/**
 * Tijdelijke toegang voor ondersteuning (Sprint 10, N8): de eigenaar van een vereniging geeft
 * platformbeheer 24 uur lang leestoegang tot een beperkt overzicht, en kan dat altijd intrekken.
 * Beide stappen staan in de audit-log van de vereniging.
 */
final class SupportGrants
{
    public const HOURS = 24;

    public function __construct(private Database $db, private ClockInterface $clock, private AuditLogger $audit)
    {
    }

    /** @return array{expires_at: string, reason: ?string}|null */
    public function active(int $org): ?array
    {
        $r = $this->db->query('SELECT expires_at, reason FROM POS_support_grants WHERE organization_id = ? AND revoked_at IS NULL AND expires_at > ? ORDER BY id DESC LIMIT 1',
            [$org, SystemClock::toDb($this->clock->now())])->fetch();

        return $r === false ? null : ['expires_at' => (string) $r['expires_at'], 'reason' => $r['reason']];
    }

    public function grant(int $org, int $userId, ?string $reason): array
    {
        $this->revoke($org, $userId, false);
        $now = $this->clock->now();
        $this->db->query('INSERT INTO POS_support_grants (organization_id, granted_by_user_id, reason, expires_at, created_at) VALUES (?, ?, ?, ?, ?)',
            [$org, $userId, $reason, SystemClock::toDb($now->modify('+' . self::HOURS . ' hours')), SystemClock::toDb($now)]);
        $this->audit->record($org, 'support.granted', null, $userId, null, 'organization', $org, ['hours' => self::HOURS, 'reason' => $reason]);

        return (array) $this->active($org);
    }

    public function revoke(int $org, int $userId, bool $log = true): void
    {
        $n = $this->db->query('UPDATE POS_support_grants SET revoked_at = ? WHERE organization_id = ? AND revoked_at IS NULL AND expires_at > ?',
            [SystemClock::toDb($this->clock->now()), $org, SystemClock::toDb($this->clock->now())])->rowCount();
        if ($log && $n > 0) {
            $this->audit->record($org, 'support.revoked', null, $userId, null, 'organization', $org);
        }
    }
}
