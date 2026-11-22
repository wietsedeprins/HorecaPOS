<?php

declare(strict_types=1);

namespace App\Modules\Orders;

use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Modules\Access\AccessRepository;
use App\Modules\Audit\AuditLogger;
use App\Modules\Users\UserRepository;
use App\Services\Security\PinHasher;
use App\Services\Security\RateLimiter;

/**
 * Goedkeuring op de kassa: wie zelf het recht heeft, keurt zelf goed; anders geeft een collega
 * met dat recht de eigen PIN in op hetzelfde toestel (approver_user_id + approver_pin).
 * Gebruikt voor annuleren (orders.void), korting (orders.discount) en terugbetalen (payments.refund).
 */
final class ManagerApproval
{
    public function __construct(
        private UserRepository $users,
        private AccessRepository $access,
        private PinHasher $pins,
        private RateLimiter $limiter,
        private AuditLogger $audit,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @return int id van wie goedkeurde
     */
    public function approve(array $device, array $staff, array $data, string $permission, string $what): int
    {
        if (in_array($permission, $staff['permissions'], true)) {
            return $staff['id'];
        }
        $in = new Input($data);
        $approverId = $in->int('approver_user_id', false, 1);
        $pin = $in->secret('approver_pin', false, 6);
        $in->validate();
        if ($approverId === null || $pin === null) {
            throw new HttpException(403, 'approval_required', ucfirst($what) . ' vraagt goedkeuring van een manager (PIN).');
        }
        $key = 'pin:' . $device['id'] . ':' . $approverId;
        $locked = $this->limiter->lockedFor($key);
        if ($locked > 0) {
            throw HttpException::tooManyAttempts($locked);
        }
        $org = $device['organization_id'];
        $user = $this->users->find($org, $approverId);
        $permissions = $user !== null ? ($this->access->locationsForUser($org, $approverId)[$device['location_id']]['permissions'] ?? []) : [];
        $ok = false;
        if ($user !== null && $user['status'] === 'active' && $user['pin_hash'] !== null && in_array($permission, $permissions, true)) {
            $ok = $this->pins->verify($pin, (string) $user['pin_hash']);
        } else {
            $this->pins->verifyDummy($pin);
        }
        if (!$ok) {
            $this->limiter->hit($key, 5, 300, 300);
            $this->audit->record($org, 'approval.failed', $device['location_id'], $staff['id'], $device['id'], 'user', $user !== null ? $approverId : null, ['permission' => $permission]);
            throw new HttpException(403, 'approval_failed', 'Goedkeuring mislukt: onjuiste PIN of geen recht voor ' . $what . '.');
        }
        $this->limiter->clear($key);

        return $approverId;
    }
}
