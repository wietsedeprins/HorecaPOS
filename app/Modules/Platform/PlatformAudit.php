<?php

declare(strict_types=1);

namespace App\Modules\Platform;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;

/** Eigen audit-log van platformbeheer (wie, welke vereniging, wat). */
final class PlatformAudit
{
    public function __construct(private Database $db, private ClockInterface $clock)
    {
    }

    /** @param array<string, mixed> $details */
    public function record(?int $platformUserId, ?int $organizationId, string $action, array $details = []): void
    {
        $this->db->query('INSERT INTO POS_platform_audit (platform_user_id, organization_id, action, details, occurred_at) VALUES (?, ?, ?, ?, ?)',
            [$platformUserId, $organizationId, $action, $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE), SystemClock::toDb($this->clock->now())]);
    }
}
