<?php

declare(strict_types=1);

namespace App\Modules\Devices;

use App\Core\Http\HttpException;
use App\Core\Http\ValidationException;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Organization\OrganizationRepository;
use App\Services\Security\TokenGenerator;
use PDOException;

/**
 * Toestellen beheren vanuit de back-office: aanmaken (met koppelcode), nieuwe code, intrekken.
 */
final class DeviceAdminService
{
    public const PAIRING_TTL = 600; // 10 minuten

    public function __construct(
        private DeviceRepository $devices,
        private OrganizationRepository $organizations,
        private TokenGenerator $tokens,
        private Authorizer $authz,
        private AuditLogger $audit,
        private \App\Core\Database\Database $db,
        private \App\Core\Clock\ClockInterface $clock,
        private \App\Modules\Billing\SubscriptionService $subscriptions,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(AuthContext $ctx, bool $includeArchived = false): array
    {
        $this->authz->require($ctx, Permission::DEVICES_MANAGE);

        return $this->devices->listForLocations($ctx->organizationId, $ctx->locationsWith(Permission::DEVICES_MANAGE), $includeArchived);
    }

    /**
     * Sprint 13 (R2): verwijderen. Nooit gekoppeld en nergens gebruikt: echt wissen. Anders intrekken
     * (als dat nog niet gebeurde) en verbergen; bestellingen en tickets van dit toestel blijven kloppen.
     *
     * @return string 'deleted' of 'archived'
     */
    public function remove(AuthContext $ctx, int $deviceId): string
    {
        $device = $this->manageable($ctx, $deviceId);
        $before = $device['type'] === 'kiosk' ? $this->subscriptions->locationCounts($ctx->organizationId) : null;
        $result = $this->removeDevice($ctx, $device);
        if ($before !== null) {
            $this->subscriptions->priceChanged($ctx->organizationId, $ctx->userId, 'kiosk "' . $device['name'] . '" verwijderd', $before);
        }

        return $result;
    }

    /** @param array<string, mixed> $device */
    private function removeDevice(AuthContext $ctx, array $device): string
    {
        $deviceId = (int) $device['id'];
        $used = $device['paired_at'] !== null
            || $this->db->query('SELECT 1 FROM POS_audit_log WHERE organization_id = ? AND actor_device_id = ? LIMIT 1', [$ctx->organizationId, $deviceId])->fetchColumn() !== false;
        if (!$used) {
            try {
                $this->devices->hardDelete($ctx->organizationId, $deviceId);
                if ($device['kiosk_user_id'] !== null) {
                    // De technische medewerker deed nog niets: mee weg.
                    $this->db->query('DELETE FROM POS_users WHERE organization_id = ? AND id = ? AND is_system = 1', [$ctx->organizationId, $device['kiosk_user_id']]);
                }
                $this->audit->record($ctx->organizationId, 'device.deleted', (int) $device['location_id'], $ctx->userId, null, 'device', $deviceId, ['name' => $device['name']]);

                return 'deleted';
            } catch (\PDOException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
            }
        }
        if ($device['status'] !== 'revoked') {
            $this->devices->revoke($ctx->organizationId, $deviceId);
        }
        $this->devices->setArchived($ctx->organizationId, $deviceId, \App\Core\Clock\SystemClock::toDb($this->clock->now()));
        $this->audit->record($ctx->organizationId, 'device.archived', (int) $device['location_id'], $ctx->userId, null, 'device', $deviceId);

        return 'archived';
    }

    /** Terughalen in de lijst (blijft ingetrokken; opnieuw koppelen met een nieuwe code). */
    public function restore(AuthContext $ctx, int $deviceId): void
    {
        $device = $this->manageable($ctx, $deviceId);
        $before = $device['type'] === 'kiosk' ? $this->subscriptions->locationCounts($ctx->organizationId) : null;
        $this->devices->setArchived($ctx->organizationId, $deviceId, null);
        $this->audit->record($ctx->organizationId, 'device.restored', (int) $device['location_id'], $ctx->userId, null, 'device', $deviceId);
        if ($before !== null) {
            $this->subscriptions->priceChanged($ctx->organizationId, $ctx->userId, 'kiosk "' . $device['name'] . '" teruggehaald', $before);
        }
    }

    /**
     * Sprint 25: instellingen van een kiosk (tijdelijk gesloten, maximumbedrag per bestelling).
     *
     * @param array<string, mixed> $data closed?, max_cents?
     */
    public function updateKiosk(AuthContext $ctx, int $deviceId, array $data): void
    {
        $device = $this->manageable($ctx, $deviceId);
        if ($device['type'] !== 'kiosk') {
            throw HttpException::conflict('not_kiosk', 'Dit toestel is geen kiosk.');
        }
        $in = new \App\Core\Http\Input($data);
        $max = $in->int('max_cents', false, 500, 100000);
        $pay = $in->oneOf('pay', ['card', 'qr', 'both'], false); // Sprint 26
        $language = $in->oneOf('language', ['nl', 'fr', 'en'], false);
        $in->validate();
        $closed = array_key_exists('closed', $data) ? ($data['closed'] === true) : (bool) $device['kiosk_closed'];
        $max ??= (int) $device['kiosk_max_cents'];
        $pay ??= (string) $device['kiosk_pay'];
        $language ??= (string) $device['kiosk_language'];
        $this->db->query('UPDATE POS_devices SET kiosk_closed = ?, kiosk_max_cents = ?, kiosk_pay = ?, kiosk_language = ? WHERE organization_id = ? AND id = ?',
            [(int) $closed, $max, $pay, $language, $ctx->organizationId, $deviceId]);
        $this->audit->record($ctx->organizationId, 'device.kiosk_updated', (int) $device['location_id'], $ctx->userId, null, 'device', $deviceId,
            ['closed' => $closed, 'max_cents' => $max, 'pay' => $pay, 'language' => $language]);
    }

    /** @return array{device_id: int, pairing_code: string, expires_in: int} */
    public function create(AuthContext $ctx, int $locationId, string $name, string $type): array
    {
        if ($this->organizations->findLocation($ctx->organizationId, $locationId) === null) {
            throw ValidationException::field('location_id', 'Onbekende vestiging.');
        }
        $this->authz->require($ctx, Permission::DEVICES_MANAGE, $locationId);
        if (!in_array($type, DeviceRepository::TYPES, true)) {
            throw ValidationException::field('type', 'Ongeldig type.');
        }

        $before = $type === 'kiosk' ? $this->subscriptions->locationCounts($ctx->organizationId) : null;
        for ($attempt = 0; ; $attempt++) {
            $code = $this->tokens->pairingCode();
            try {
                $id = $this->db->transaction(function () use ($ctx, $locationId, $name, $type, $code): int {
                    $id = $this->devices->createPending($ctx->organizationId, $locationId, $name, $type, $this->codeHash($code), $ctx->userId, self::PAIRING_TTL);
                    if ($type === 'kiosk') {
                        // Sprint 25: technische medewerker (geen PIN, geen wachtwoord, geen rol): journaal
                        // en audit tonen "Kiosk <naam>" als verkoper. Niet in Team, kan niet aanmelden.
                        $this->db->query("INSERT INTO POS_users (organization_id, display_name, full_name, status, is_system) VALUES (?, ?, ?, 'active', 1)",
                            [$ctx->organizationId, mb_substr('Kiosk ' . $name, 0, 50), 'Technische medewerker van kiosk ' . $name]);
                        $this->db->query('UPDATE POS_devices SET kiosk_user_id = ? WHERE organization_id = ? AND id = ?', [(int) $this->db->pdo()->lastInsertId(), $ctx->organizationId, $id]);
                    }

                    return $id;
                });
                break;
            } catch (PDOException $e) {
                if ($attempt >= 2 || $e->getCode() !== '23000') {
                    throw $e;
                }
                // Botsing op de unieke koppelcode (zeer onwaarschijnlijk): nieuwe code.
            }
        }
        $this->audit->record($ctx->organizationId, 'device.created', $locationId, $ctx->userId, null, 'device', $id, ['type' => $type]);
        if ($before !== null) {
            $this->subscriptions->priceChanged($ctx->organizationId, $ctx->userId, 'kiosk "' . $name . '" toegevoegd', $before);
        }

        return ['device_id' => $id, 'pairing_code' => $code, 'expires_in' => self::PAIRING_TTL];
    }

    /** @return array{device_id: int, pairing_code: string, expires_in: int} */
    public function newPairingCode(AuthContext $ctx, int $deviceId): array
    {
        $device = $this->manageable($ctx, $deviceId);
        if ($device['status'] === 'active') {
            throw HttpException::conflict('device_active', 'Trek het toestel eerst in voordat je het opnieuw koppelt.');
        }
        $code = $this->tokens->pairingCode();
        $this->devices->resetPairing($ctx->organizationId, $deviceId, $this->codeHash($code), $ctx->userId, self::PAIRING_TTL);
        $this->audit->record($ctx->organizationId, 'device.pairing_code.created', (int) $device['location_id'], $ctx->userId, null, 'device', $deviceId);

        return ['device_id' => $deviceId, 'pairing_code' => $code, 'expires_in' => self::PAIRING_TTL];
    }

    public function revoke(AuthContext $ctx, int $deviceId): void
    {
        $device = $this->manageable($ctx, $deviceId);
        $this->devices->revoke($ctx->organizationId, $deviceId);
        $this->audit->record($ctx->organizationId, 'device.revoked', (int) $device['location_id'], $ctx->userId, null, 'device', $deviceId);
    }

    /** @return array<string, mixed> */
    private function manageable(AuthContext $ctx, int $deviceId): array
    {
        $device = $this->devices->find($ctx->organizationId, $deviceId);
        if ($device === null) {
            throw HttpException::notFound();
        }
        $this->authz->require($ctx, Permission::DEVICES_MANAGE, (int) $device['location_id']);

        return $device;
    }

    private function codeHash(string $code): string
    {
        return TokenGenerator::hash(TokenGenerator::normalizePairingCode($code));
    }
}
