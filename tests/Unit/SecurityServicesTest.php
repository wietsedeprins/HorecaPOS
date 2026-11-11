<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Config;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Organization\OrganizationBootstrapSql;
use App\Services\Security\PasswordHasher;
use App\Services\Security\PinHasher;
use App\Services\Security\TokenGenerator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SecurityServicesTest extends TestCase
{
    private const KEY_A = 'base64:dGVzdC1zbGV1dGVsLXZvb3ItcGluLXBlcHBlci0zMmI=';
    private const KEY_B = 'base64:YW5kZXJlLXNsZXV0ZWwtdm9vci1waW4tcGVwcGVyLTMy';

    private function pins(string $key): PinHasher
    {
        return new PinHasher(new PasswordHasher(), new Config(['app' => ['key' => $key]]));
    }

    public function testPinIsPepperedWithAppKey(): void
    {
        $hash = $this->pins(self::KEY_A)->hash('4826');
        self::assertTrue($this->pins(self::KEY_A)->verify('4826', $hash));
        self::assertFalse($this->pins(self::KEY_A)->verify('4827', $hash));
        self::assertFalse($this->pins(self::KEY_B)->verify('4826', $hash), 'Zonder de juiste APP_KEY is de hash waardeloos');
        self::assertFalse(password_verify('4826', $hash), 'Kale PIN past niet op de hash');
    }

    public function testMissingAppKeyFailsLoudly(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_KEY');
        $this->pins('')->hash('4826');
    }

    /** @return array<string, array{string, bool}> */
    public static function pinCases(): array
    {
        return [
            'ok 4' => ['4826', true], 'ok 6' => ['482613', true], 'te kort' => ['482', false], 'te lang' => ['4826131', false],
            'letters' => ['48a6', false], 'gelijk' => ['7777', false], 'oplopend' => ['3456', false], 'aflopend' => ['654321', false],
        ];
    }

    #[DataProvider('pinCases')]
    public function testPinRules(string $pin, bool $acceptable): void
    {
        try {
            PinHasher::assertAcceptable($pin);
            self::assertTrue($acceptable);
        } catch (ValidationException) {
            self::assertFalse($acceptable);
        }
    }

    public function testPasswordHasherUsesTunedArgon2(): void
    {
        $hasher = new PasswordHasher();
        $hash = $hasher->hash('Correct-Horse-Battery-9');
        self::assertStringStartsWith('$argon2id$v=19$m=19456,t=2,p=1$', $hash);
        self::assertFalse($hasher->needsRehash($hash));
        self::assertTrue($hasher->needsRehash(password_hash('x', PASSWORD_ARGON2ID)), 'PHP-standaard wordt herhasht naar de lichtere parameters');
    }

    public function testTokensAndPairingCodes(): void
    {
        $gen = new TokenGenerator();
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $gen->token());
        self::assertNotSame($gen->token(), $gen->token());
        self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/', $gen->pairingCode());
        self::assertSame('ABCD2345', TokenGenerator::normalizePairingCode(' abcd-2345 '));
    }

    public function testGeneratedScriptsForceUtf8mb4(): void
    {
        self::assertStringContainsString('SET NAMES utf8mb4', OrganizationBootstrapSql::build('Café', 'Café', 'Zoë', 'z@example.test', 'hash'));
        self::assertStringContainsString('SET NAMES utf8mb4', OrganizationBootstrapSql::resetPassword('z@example.test', 'hash'));
    }

    public function testSqlLiteralRejectsBackslashesAndDoublesQuotes(): void
    {
        self::assertSame("'Café ''t Hoekje'", OrganizationBootstrapSql::literal("Café 't Hoekje"));
        $this->expectException(InvalidArgumentException::class);
        OrganizationBootstrapSql::literal("x\\'; DROP TABLE POS_users; --");
    }

    public function testInputValidation(): void
    {
        $in = new Input(['name' => '  Sarah ', 'email' => 'SARAH@Example.TEST', 'n' => '12', 'bad' => "a\x00b", 'list' => ['a' => 1]]);
        self::assertSame('Sarah', $in->string('name', true, 50));
        self::assertSame('sarah@example.test', $in->email('email'));
        self::assertSame(12, $in->int('n', true, 1));
        self::assertNull($in->string('bad'));
        self::assertNull($in->list('list'));
        self::assertNull($in->string('missing', true));
        try {
            $in->validate();
            self::fail('Verwachtte validatiefout');
        } catch (ValidationException $e) {
            self::assertSame(['bad', 'list', 'missing'], array_keys($e->errors()));
        }
    }

    public function testAuthorizerPreventsEscalation(): void
    {
        $manager = new AuthContext(1, 1, 'M', null, [
            10 => ['role_id' => 2, 'role_code' => 'manager', 'role_name' => 'Manager', 'permissions' => Permission::roleTemplates()['manager']['permissions']],
        ]);
        $authz = new Authorizer();

        self::assertTrue($authz->canAssignRole($manager, 10, Permission::roleTemplates()['waiter']['permissions']));
        self::assertFalse($authz->canAssignRole($manager, 10, Permission::roleTemplates()['owner']['permissions']));
        self::assertFalse($authz->canAssignRole($manager, 11, Permission::roleTemplates()['waiter']['permissions']), 'Andere vestiging');
        self::assertTrue($authz->canManageUser($manager, 5, [10 => Permission::roleTemplates()['bar']['permissions']]));
        self::assertFalse($authz->canManageUser($manager, 5, [10 => Permission::roleTemplates()['owner']['permissions']]));
        self::assertFalse($authz->canManageUser($manager, 5, [10 => ['pos.access'], 11 => ['pos.access']]), 'Ook rol op andere vestiging');
    }
}
