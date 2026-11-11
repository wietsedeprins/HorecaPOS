<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Logging\Logger;

/**
 * Schrijft naar POS_audit_log. Append-only: deze klasse (en de rest van de code) voert nooit
 * UPDATE of DELETE uit op de audit-log.
 *
 * details worden gesanitized: sleutels die op geheimen of persoonsgegevens wijzen
 * (password, pin, token, email, ...) worden vervangen door [REDACTED].
 */
final class AuditLogger
{
    public function __construct(
        private Database $db,
        private ClockInterface $clock,
    ) {
    }

    /** @param array<string, mixed> $details */
    public function record(
        int $organizationId,
        string $action,
        ?int $locationId = null,
        ?int $actorUserId = null,
        ?int $actorDeviceId = null,
        ?string $subjectType = null,
        ?int $subjectId = null,
        array $details = [],
    ): void {
        $this->db->query(
            'INSERT INTO POS_audit_log (organization_id, location_id, occurred_at, actor_user_id, actor_device_id, action, subject_type, subject_id, details)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $organizationId,
                $locationId,
                SystemClock::toDb($this->clock->now()),
                $actorUserId,
                $actorDeviceId,
                $action,
                $subjectType,
                $subjectId,
                $details === [] ? null : json_encode(Logger::sanitize($details), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ],
        );
    }
}
