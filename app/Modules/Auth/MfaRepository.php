<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;

final class MfaRepository
{
    public function __construct(
        private Database $db,
        private ClockInterface $clock,
    ) {
    }

    /** @return array{secret_encrypted: string, confirmed_at: ?string, last_used_step: ?int}|null */
    public function find(int $organizationId, int $userId): ?array
    {
        $row = $this->db->query('SELECT secret_encrypted, confirmed_at, last_used_step FROM POS_user_mfa WHERE organization_id = ? AND user_id = ?', [$organizationId, $userId])->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'secret_encrypted' => (string) $row['secret_encrypted'],
            'confirmed_at' => $row['confirmed_at'],
            'last_used_step' => $row['last_used_step'] !== null ? (int) $row['last_used_step'] : null,
        ];
    }

    public function saveUnconfirmed(int $organizationId, int $userId, string $secretEncrypted): void
    {
        $this->db->query(
            'INSERT INTO POS_user_mfa (user_id, organization_id, secret_encrypted, confirmed_at, last_used_step) VALUES (?, ?, ?, NULL, NULL)
             ON DUPLICATE KEY UPDATE secret_encrypted = VALUES(secret_encrypted), confirmed_at = NULL, last_used_step = NULL',
            [$userId, $organizationId, $secretEncrypted],
        );
    }

    public function confirm(int $organizationId, int $userId, int $step): void
    {
        $this->db->query('UPDATE POS_user_mfa SET confirmed_at = ?, last_used_step = ? WHERE organization_id = ? AND user_id = ?', [SystemClock::toDb($this->clock->now()), $step, $organizationId, $userId]);
    }

    /** Zet de laatst gebruikte stap, alleen als die hoger is (atomair: twee gelijktijdige logins met dezelfde code → één wint). */
    public function useStep(int $organizationId, int $userId, int $step): bool
    {
        return $this->db->query(
            'UPDATE POS_user_mfa SET last_used_step = ? WHERE organization_id = ? AND user_id = ? AND (last_used_step IS NULL OR last_used_step < ?)',
            [$step, $organizationId, $userId, $step],
        )->rowCount() === 1;
    }

    /** @param list<string> $hashes */
    public function replaceRecoveryCodes(int $organizationId, int $userId, array $hashes): void
    {
        $this->db->query('DELETE FROM POS_user_recovery_codes WHERE organization_id = ? AND user_id = ?', [$organizationId, $userId]);
        foreach ($hashes as $hash) {
            $this->db->query('INSERT INTO POS_user_recovery_codes (organization_id, user_id, code_hash) VALUES (?, ?, ?)', [$organizationId, $userId, $hash]);
        }
    }

    /** Markeert een ongebruikte herstelcode als gebruikt; false als ze niet (meer) geldig is. */
    public function useRecoveryCode(int $organizationId, int $userId, string $hash): bool
    {
        return $this->db->query(
            'UPDATE POS_user_recovery_codes SET used_at = ? WHERE organization_id = ? AND user_id = ? AND code_hash = ? AND used_at IS NULL',
            [SystemClock::toDb($this->clock->now()), $organizationId, $userId, $hash],
        )->rowCount() === 1;
    }

    public function recoveryCodesLeft(int $organizationId, int $userId): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM POS_user_recovery_codes WHERE organization_id = ? AND user_id = ? AND used_at IS NULL', [$organizationId, $userId])->fetchColumn();
    }

    public function delete(int $organizationId, int $userId): void
    {
        $this->db->query('DELETE FROM POS_user_recovery_codes WHERE organization_id = ? AND user_id = ?', [$organizationId, $userId]);
        $this->db->query('DELETE FROM POS_user_mfa WHERE organization_id = ? AND user_id = ?', [$organizationId, $userId]);
    }
}
