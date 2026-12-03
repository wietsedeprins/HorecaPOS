<?php

declare(strict_types=1);

namespace Tests\Integration;

final class UsersApiTest extends ApiTestCase
{
    public function testOwnerCreatesWaiterWithPin(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $body = $owner->json('POST', '/api/v1/users', [
            'display_name' => 'Sarah',
            'pin' => '4826',
            'roles' => [['location_id' => $o['location'], 'role_id' => $this->roleId($o['org'], 'waiter')]],
        ]);
        self::assertSame(201, $owner->status());
        $id = $body['data']['id'];

        $users = $owner->json('GET', '/api/v1/users')['data']['users'];
        $sarah = array_values(array_filter($users, static fn (array $u): bool => $u['id'] === $id))[0];
        self::assertTrue($sarah['has_pin']);
        self::assertFalse($sarah['has_password']);
        self::assertSame('waiter', $sarah['roles'][0]['role_code']);
        self::assertArrayNotHasKey('pin_hash', $sarah);

        $hash = (string) $this->db->query('SELECT pin_hash FROM POS_users WHERE id = ?', [$id])->fetchColumn();
        self::assertStringStartsWith('$argon2id$v=19$m=19456,t=2,p=1$', $hash, 'Argon2id met 19 MiB / t=2');
        self::assertStringNotContainsString('4826', $hash);
    }

    public function testWeakPinAndShortPasswordAreRejected(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $role = [['location_id' => $o['location'], 'role_id' => $this->roleId($o['org'], 'waiter')]];
        foreach (['1234', '0000', '98765', '12a4', '123'] as $pin) {
            $body = $owner->json('POST', '/api/v1/users', ['display_name' => 'X', 'pin' => $pin, 'roles' => $role]);
            self::assertSame(422, $owner->status(), "PIN $pin");
            self::assertArrayHasKey('pin', $body['error']['fields']);
        }
        $body = $owner->json('POST', '/api/v1/users', ['display_name' => 'X', 'email' => 'x@example.test', 'password' => 'kort', 'roles' => $role]);
        self::assertSame(422, $owner->status());
        self::assertArrayHasKey('password', $body['error']['fields']);
        $body = $owner->json('POST', '/api/v1/users', ['display_name' => 'X', 'password' => 'Lang-Genoeg-Wachtwoord', 'roles' => $role]);
        self::assertSame(422, $owner->status(), 'Wachtwoord zonder e-mail');
    }

    public function testDuplicateEmailIsRejected(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $body = $owner->json('POST', '/api/v1/users', ['display_name' => 'X', 'email' => 'EIGENAAR@example.test', 'roles' => []]);
        self::assertSame(422, $owner->status());
        self::assertArrayHasKey('email', $body['error']['fields']);
    }

    public function testManagerCannotEscalatePrivileges(): void
    {
        $o = $this->bootstrapOrganization();
        $this->createUser($o['org'], $o['location'], 'manager', 'Manager', 'manager@example.test', null, true);
        $manager = $this->login('manager@example.test');

        // Een eigenaar aanmaken of zichzelf eigenaar maken: geweigerd.
        $manager->json('POST', '/api/v1/users', ['display_name' => 'Stiekem', 'roles' => [['location_id' => $o['location'], 'role_id' => $this->roleId($o['org'], 'owner')]]]);
        self::assertSame(403, $manager->status());
        $managerId = (int) $this->db->query("SELECT id FROM POS_users WHERE email = 'manager@example.test'")->fetchColumn();
        $manager->json('PUT', "/api/v1/users/$managerId/roles", ['roles' => [['location_id' => $o['location'], 'role_id' => $this->roleId($o['org'], 'owner')]]]);
        self::assertSame(403, $manager->status());

        // De eigenaar wijzigen of uitschakelen: geweigerd.
        foreach ([['POST', "/api/v1/users/{$o['owner']}/disable", []], ['PUT', "/api/v1/users/{$o['owner']}/pin", ['pin' => '4826']],
            ['PUT', "/api/v1/users/{$o['owner']}/password", ['password' => 'Overname-Wachtwoord-1']]] as [$method, $path, $data]) {
            $manager->json($method, $path, $data);
            self::assertSame(403, $manager->status(), $path);
        }

        // Rollen beheren en organisatie beheren: geweigerd.
        $manager->json('POST', '/api/v1/roles', ['code' => 'superuser', 'name' => 'Super', 'permissions' => ['organization.manage']]);
        self::assertSame(403, $manager->status());

        // Wel: een kelner aanmaken.
        $manager->json('POST', '/api/v1/users', ['display_name' => 'Kelner', 'pin' => '4826', 'roles' => [['location_id' => $o['location'], 'role_id' => $this->roleId($o['org'], 'waiter')]]]);
        self::assertSame(201, $manager->status());
    }

    public function testCannotDisableSelfOrRemoveLastOwner(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');

        $body = $owner->json('POST', "/api/v1/users/{$o['owner']}/disable");
        self::assertSame(409, $owner->status());
        self::assertSame('self_action', $body['error']['code']);

        $body = $owner->json('PUT', "/api/v1/users/{$o['owner']}/roles", ['roles' => [['location_id' => $o['location'], 'role_id' => $this->roleId($o['org'], 'manager')]]]);
        self::assertSame(409, $owner->status());
        self::assertSame('last_owner', $body['error']['code']);
        self::assertSame('owner', $this->db->query('SELECT r.code FROM POS_user_location_roles u JOIN POS_roles r ON r.id = u.role_id WHERE u.user_id = ?', [$o['owner']])->fetchColumn(), 'Wijziging teruggedraaid');
    }

    public function testAnonymizeOnlyByOwnerAndClearsPersonalData(): void
    {
        $o = $this->bootstrapOrganization();
        $this->createUser($o['org'], $o['location'], 'manager', 'Manager', 'manager@example.test', null, true);
        $leaver = $this->createUser($o['org'], $o['location'], 'waiter', 'Jan Peeters', 'jan@example.test', '4826');

        $manager = $this->login('manager@example.test');
        $manager->json('POST', "/api/v1/users/$leaver/anonymize");
        self::assertSame(403, $manager->status());

        $owner = $this->login('eigenaar@example.test');
        $owner->json('POST', "/api/v1/users/$leaver/anonymize");
        self::assertSame(200, $owner->status());
        $row = $this->db->query('SELECT display_name, email, pin_hash, password_hash, status FROM POS_users WHERE id = ?', [$leaver])->fetch();
        self::assertSame(['display_name' => "Ex-medewerker #$leaver", 'email' => null, 'pin_hash' => null, 'password_hash' => null, 'status' => 'anonymized'], $row);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_user_location_roles WHERE user_id = ?', [$leaver])->fetchColumn());
    }

    public function testTenantIsolation(): void
    {
        $a = $this->bootstrapOrganization('Zaak A', 'a@example.test');
        $b = $this->bootstrapOrganization('Zaak B', 'b@example.test');
        $userB = $this->createUser($b['org'], $b['location'], 'waiter', 'Medewerker B', null, '4826');
        $ownerA = $this->login('a@example.test');

        $names = array_column($ownerA->json('GET', '/api/v1/users')['data']['users'], 'display_name');
        self::assertNotContains('Medewerker B', $names);
        self::assertNotContains('Eigenaar Zaak B', $names);

        foreach ([['PATCH', "/api/v1/users/$userB", ['display_name' => 'Gekaapt']], ['POST', "/api/v1/users/$userB/disable", []],
            ['PUT', "/api/v1/users/$userB/pin", ['pin' => '4826']], ['POST', "/api/v1/users/{$b['owner']}/anonymize", []]] as [$method, $path, $data]) {
            $ownerA->json($method, $path, $data);
            self::assertSame(404, $ownerA->status(), "$method $path");
        }

        // Rol of vestiging van een andere organisatie toekennen: onbekend.
        $ownerA->json('POST', '/api/v1/users', ['display_name' => 'X', 'roles' => [['location_id' => $b['location'], 'role_id' => $this->roleId($a['org'], 'waiter')]]]);
        self::assertSame(422, $ownerA->status());
        $ownerA->json('POST', '/api/v1/users', ['display_name' => 'X', 'roles' => [['location_id' => $a['location'], 'role_id' => $this->roleId($b['org'], 'waiter')]]]);
        self::assertSame(422, $ownerA->status());

        self::assertSame('Medewerker B', $this->db->query('SELECT display_name FROM POS_users WHERE id = ?', [$userB])->fetchColumn());
        self::assertNotContains('user.updated', $this->auditActions($b['org']));
    }

    public function testRolesEndpointAndOwnerRoleIsLocked(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $roles = $owner->json('GET', '/api/v1/roles')['data'];
        self::assertSame(['owner', 'manager', 'waiter', 'bar', 'kitchen'], array_column($roles['roles'], 'code'));
        self::assertArrayHasKey('pos.access', $roles['permissions']);

        $ownerRole = $this->roleId($o['org'], 'owner');
        $owner->json('PUT', "/api/v1/roles/$ownerRole", ['name' => 'Baas', 'permissions' => ['pos.access']]);
        self::assertSame(409, $owner->status());

        $owner->json('POST', '/api/v1/roles', ['code' => 'runner', 'name' => 'Runner', 'permissions' => ['pos.access', 'bestaat.niet']]);
        self::assertSame(422, $owner->status());
        $body = $owner->json('POST', '/api/v1/roles', ['code' => 'runner', 'name' => 'Runner', 'permissions' => ['pos.access']]);
        self::assertSame(201, $owner->status());

        $owner->json('PUT', '/api/v1/roles/' . $body['data']['id'], ['name' => 'Loper', 'permissions' => ['pos.access', 'kds.access']]);
        self::assertSame(200, $owner->status());
        self::assertContains('role.updated', $this->auditActions($o['org']));
    }

    public function testAuditLogContainsNoSecrets(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $owner->json('POST', '/api/v1/users', [
            'display_name' => 'Geheim', 'email' => 'geheim@example.test', 'password' => 'Super-Geheim-Wachtwoord-77', 'pin' => '482613',
            'roles' => [['location_id' => $o['location'], 'role_id' => $this->roleId($o['org'], 'manager')]],
        ]);
        self::assertSame(201, $owner->status());
        $this->login('eigenaar@example.test', 'Verkeerd-Wachtwoord-88');

        $dump = json_encode($this->db->query('SELECT * FROM POS_audit_log')->fetchAll());
        foreach (['Super-Geheim-Wachtwoord-77', '482613', 'Verkeerd-Wachtwoord-88', self::PASSWORD, 'geheim@example.test'] as $secret) {
            self::assertStringNotContainsString($secret, (string) $dump, $secret);
        }
        foreach ([self::PASSWORD, 'Super-Geheim-Wachtwoord-77', 'Verkeerd-Wachtwoord-88'] as $secret) {
            self::assertStringNotContainsString($secret, $this->logContents(), 'Log: ' . $secret);
        }

        $audit = $owner->json('GET', '/api/v1/audit')['data']['entries'];
        self::assertNotEmpty($audit);
        self::assertSame('auth.login.failed', $audit[0]['action'], 'Nieuwste eerst');
    }
}
