<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Auth\BackofficeAuth;
use App\Services\Security\Base32;
use App\Services\Security\Totp;
use Tests\Support\TestClient;

final class MfaApiTest extends ApiTestCase
{
    private function passwordOnly(string $email): TestClient
    {
        $client = $this->client();
        $client->json('POST', '/api/v1/auth/login', ['email' => $email, 'password' => self::PASSWORD]);

        return $client;
    }

    private function code(string $secret, int $offset = 0): string
    {
        return Totp::code($secret, Totp::step($this->clock->now()->getTimestamp()) + $offset);
    }

    public function testEnrollmentIsMandatoryAndHalfSignedInSessionCanDoNothing(): void
    {
        $o = $this->bootstrapOrganization();
        $client = $this->client();
        $body = $client->json('POST', '/api/v1/auth/login', ['email' => 'eigenaar@example.test', 'password' => self::PASSWORD]);
        self::assertSame('mfa_enrollment_required', $body['data']['next']);
        self::assertNotContains('auth.login.succeeded', $this->auditActions($o['org']), 'Nog niet aangemeld');

        foreach (['/api/v1/auth/me', '/api/v1/users', '/api/v1/catalog/admin'] as $path) {
            $error = $client->json('GET', $path);
            self::assertSame(401, $client->status(), $path);
            self::assertSame('mfa_enrollment_required', $error['error']['code'], $path);
        }
        $client->json('POST', '/api/v1/users', ['display_name' => 'X', 'roles' => []]);
        self::assertSame(401, $client->status());
        $client->json('POST', '/api/v1/auth/mfa/verify', ['code' => '123456']);
        self::assertSame(409, $client->status(), 'Verifiëren kan pas na instellen');

        $setup = $client->json('POST', '/api/v1/auth/mfa/enroll')['data'];
        self::assertStringStartsWith('data:image/svg+xml;base64,', $setup['qr']);
        self::assertStringStartsWith('otpauth://totp/HorecaPOS', $setup['uri']);
        $secret = (string) Base32::decode($setup['secret']);
        $stored = (string) $this->db->query('SELECT secret_encrypted FROM POS_user_mfa WHERE user_id = ?', [$o['owner']])->fetchColumn();
        self::assertStringNotContainsString($secret, $stored, 'Geheim versleuteld opgeslagen');
        self::assertStringNotContainsString(Base32::encode($secret), $stored);

        $client->json('POST', '/api/v1/auth/mfa/enroll/confirm', ['code' => '000000']);
        self::assertSame(422, $client->status());
        $done = $client->json('POST', '/api/v1/auth/mfa/enroll/confirm', ['code' => $this->code($secret)])['data'];
        self::assertSame(200, $client->status());
        self::assertCount(10, $done['recovery_codes']);
        self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{5}-[A-HJ-NP-Z2-9]{5}$/', $done['recovery_codes'][0]);
        self::assertSame(10, $client->json('GET', '/api/v1/auth/me')['data']['mfa']['recovery_codes_left']);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_user_recovery_codes WHERE code_hash LIKE ?', ['%' . substr($done['recovery_codes'][0], 0, 5) . '%'])->fetchColumn());
        self::assertContains('mfa.enabled', $this->auditActions($o['org']));
        self::assertContains('auth.login.succeeded', $this->auditActions($o['org']));
    }

    public function testSecondLoginNeedsCodeAndCodeCannotBeReused(): void
    {
        $this->bootstrapOrganization();
        $this->login('eigenaar@example.test');
        $secret = $this->mfaSecrets['eigenaar@example.test'];

        $client = $this->passwordOnly('eigenaar@example.test');
        self::assertSame('mfa_required', json_decode($client->last->content(), true)['data']['next']);
        $client->json('POST', '/api/v1/auth/mfa/verify', ['code' => $this->code($secret)]);
        self::assertSame(422, $client->status(), 'Code van de instelling (zelfde tijdstap) is al gebruikt');

        $this->clock->advance(30);
        $client->json('POST', '/api/v1/auth/mfa/verify', ['code' => $this->code($secret)]);
        self::assertSame(200, $client->status());
        $client->json('GET', '/api/v1/auth/me');
        self::assertSame(200, $client->status());

        $other = $this->passwordOnly('eigenaar@example.test');
        $other->json('POST', '/api/v1/auth/mfa/verify', ['code' => $this->code($secret)]);
        self::assertSame(422, $other->status(), 'Zelfde code op een tweede toestel: geweigerd');
    }

    public function testRecoveryCodeWorksOnceAndCanBeRegenerated(): void
    {
        $o = $this->bootstrapOrganization();
        $first = $this->client();
        $first->json('POST', '/api/v1/auth/login', ['email' => 'eigenaar@example.test', 'password' => self::PASSWORD]);
        $secret = (string) Base32::decode($first->json('POST', '/api/v1/auth/mfa/enroll')['data']['secret']);
        $codes = $first->json('POST', '/api/v1/auth/mfa/enroll/confirm', ['code' => $this->code($secret)])['data']['recovery_codes'];

        $client = $this->passwordOnly('eigenaar@example.test');
        $client->json('POST', '/api/v1/auth/mfa/verify', ['code' => strtolower($codes[3])]);
        self::assertSame(200, $client->status(), 'Herstelcode (hoofdletterongevoelig)');
        self::assertSame(9, $client->json('GET', '/api/v1/auth/me')['data']['mfa']['recovery_codes_left']);
        self::assertContains('mfa.recovery_code.used', $this->auditActions($o['org']));

        $again = $this->passwordOnly('eigenaar@example.test');
        $again->json('POST', '/api/v1/auth/mfa/verify', ['code' => $codes[3]]);
        self::assertSame(422, $again->status(), 'Herstelcode is eenmalig');

        $client->json('POST', '/api/v1/auth/mfa/recovery-codes', ['code' => '000000']);
        self::assertSame(422, $client->status());
        $this->clock->advance(30);
        $new = $client->json('POST', '/api/v1/auth/mfa/recovery-codes', ['code' => $this->code($secret)])['data']['recovery_codes'];
        self::assertCount(10, $new);
        $old = $this->passwordOnly('eigenaar@example.test');
        $old->json('POST', '/api/v1/auth/mfa/verify', ['code' => $codes[5]]);
        self::assertSame(422, $old->status(), 'Oude herstelcodes vervallen');
    }

    public function testWrongCodesAreThrottled(): void
    {
        $o = $this->bootstrapOrganization();
        $this->login('eigenaar@example.test');
        $secret = $this->mfaSecrets['eigenaar@example.test'];
        $client = $this->passwordOnly('eigenaar@example.test');
        for ($i = 0; $i < 5; $i++) {
            $client->json('POST', '/api/v1/auth/mfa/verify', ['code' => sprintf('%06d', $i)]);
        }
        $this->clock->advance(30);
        $client->json('POST', '/api/v1/auth/mfa/verify', ['code' => $this->code($secret)]);
        self::assertSame(429, $client->status(), 'Ook de juiste code is tijdelijk geblokkeerd');
        self::assertContains('mfa.locked', $this->auditActions($o['org']));
    }

    public function testHalfSignedInSessionExpiresAfterFiveMinutes(): void
    {
        $this->bootstrapOrganization();
        $this->login('eigenaar@example.test');
        $secret = $this->mfaSecrets['eigenaar@example.test'];
        $client = $this->passwordOnly('eigenaar@example.test');
        $this->clock->advance(301);
        $body = $client->json('POST', '/api/v1/auth/mfa/verify', ['code' => $this->code($secret)]);
        self::assertSame(401, $client->status());
        self::assertSame('mfa_session_expired', $body['error']['code']);
    }

    public function testSessionWithoutMfaFlagFromBeforeTheUpdateIsInvalid(): void
    {
        $o = $this->bootstrapOrganization();
        $client = $this->client();
        // Sessie zoals Sprint 1/2 ze aanmaakte (zonder MFA-vlag).
        $client->session->set(BackofficeAuth::SESSION_USER, $o['owner']);
        $client->session->set(BackofficeAuth::SESSION_ORG, $o['org']);
        $client->session->set(BackofficeAuth::SESSION_VERSION, 1);
        $client->json('GET', '/api/v1/auth/me');
        self::assertSame(401, $client->status());
    }

    public function testOwnerResetsManagerMfa(): void
    {
        $o = $this->bootstrapOrganization();
        $managerId = $this->createUser($o['org'], $o['location'], 'manager', 'Manager', 'manager@example.test', null, true);
        $manager = $this->login('manager@example.test');
        $owner = $this->login('eigenaar@example.test');

        $manager->json('POST', "/api/v1/users/{$o['owner']}/mfa/reset");
        self::assertSame(403, $manager->status(), 'Manager kan MFA van de eigenaar niet resetten');
        $owner->json('POST', "/api/v1/users/{$o['owner']}/mfa/reset");
        self::assertSame(409, $owner->status(), 'Eigen MFA niet via beheer');

        $owner->json('POST', "/api/v1/users/$managerId/mfa/reset");
        self::assertSame(200, $owner->status());
        $manager->json('GET', '/api/v1/auth/me');
        self::assertSame(401, $manager->status(), 'Sessies van de manager vervallen');
        $again = $this->passwordOnly('manager@example.test');
        self::assertSame('mfa_enrollment_required', json_decode($again->last->content(), true)['data']['next']);
        self::assertContains('mfa.reset', $this->auditActions($o['org']));
    }

    public function testDevicePinLoginDoesNotNeedMfa(): void
    {
        $o = $this->bootstrapOrganization();
        $waiter = $this->createUser($o['org'], $o['location'], 'waiter', 'Kelner', null, '4826');
        $owner = $this->login('eigenaar@example.test');
        $code = $owner->json('POST', '/api/v1/devices', ['location_id' => $o['location'], 'name' => 'Kassa', 'type' => 'pos'])['data']['pairing_code'];
        $device = $this->client('192.0.2.90');
        $device->json('POST', '/api/v1/device/pair', ['code' => $code]);
        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $waiter, 'pin' => '4826']);
        self::assertSame(200, $device->status());
    }

    public function testOfflineResetScriptRemovesMfa(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        foreach (\App\Core\Database\SqlSplitter::split(\App\Modules\Organization\OrganizationBootstrapSql::resetMfa('Eigenaar@example.test')) as $statement) {
            if (str_starts_with($statement, 'SELECT')) {
                $check = $this->db->pdo()->query($statement)->fetchAll(); // phpMyAdmin toont dit resultaat
                self::assertSame(0, (int) $check[0]['mfa']);
            } else {
                $this->db->pdo()->exec($statement);
            }
        }
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_user_mfa')->fetchColumn());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_user_recovery_codes')->fetchColumn());
        $owner->json('GET', '/api/v1/auth/me');
        self::assertSame(401, $owner->status(), 'Bestaande sessie vervalt');
        self::assertSame('mfa_enrollment_required', json_decode($this->passwordOnly('eigenaar@example.test')->last->content(), true)['data']['next']);
        self::assertContains('mfa.reset_offline', $this->auditActions($o['org']));
    }
}
