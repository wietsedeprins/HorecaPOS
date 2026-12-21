<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Application;
use App\Core\Clock\ClockInterface;
use App\Core\Clock\FixedClock;
use App\Core\Database\Database;
use App\Core\Database\SqlSplitter;
use App\Core\Session\ArraySessionStore;
use App\Core\Session\SessionStore;
use App\Modules\Access\AccessRepository;
use App\Modules\Organization\OrganizationBootstrapSql;
use App\Services\Security\PasswordHasher;
use App\Core\Config;
use App\Services\Security\PinHasher;
use Tests\Support\TestClient;

/**
 * Basis voor API-tests tegen een echte (lokale) testdatabase.
 * Schema één keer per testklasse; data wordt per test leeggemaakt.
 */
abstract class ApiTestCase extends DatabaseTestCase
{
    protected const PASSWORD = 'Correct-Horse-Battery-9';
    protected const APP_KEY = 'base64:dGVzdC1zbGV1dGVsLXZvb3ItcGluLXBlcHBlci0zMmI=';

    private static bool $migrated = false;

    protected FixedClock $clock;
    protected \Tests\Support\FakeSumUp $sumup;
    protected \Tests\Support\FakeMollie $mollie;
    protected \App\Services\Mail\LogMailer $mailer;
    /** @var array<string, mixed> extra configuratie voor de app (bv. app.url) */
    protected array $appConfig = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$migrated) {
            $this->migrateFresh();
            self::$migrated = true;
        }
        $this->truncateData();
        $this->clock = new FixedClock('2026-11-11 12:00:00');
        // Nooit echte uitgaande verzoeken in tests: nagebootste SumUp.
        $this->sumup = new \Tests\Support\FakeSumUp();
        $this->mollie = new \Tests\Support\FakeMollie();
        $this->sumup->mollie = $this->mollie;
        $this->mailer = new \App\Services\Mail\LogMailer();
        // Sprint 20: back-ups nooit in storage/ van de repo schrijven.
        $this->backupDir = sys_get_temp_dir() . '/horecapos-test-backups-' . getmypid();
        self::removeDir($this->backupDir);
    }

    protected function tearDown(): void
    {
        self::removeDir($this->backupDir);
        parent::tearDown();
    }

    protected string $backupDir = '';

    protected static function removeDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $f) {
            @unlink($dir . '/' . $f);
        }
        @rmdir($dir);
    }

    public static function tearDownAfterClass(): void
    {
        self::$migrated = false; // volgende klasse begint met een vers schema
        parent::tearDownAfterClass();
    }

    protected function truncateData(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['POS_hw_rental_units', 'POS_hw_rentals', 'POS_hw_order_lines', 'POS_hw_orders', 'POS_hw_requests', 'POS_hw_units', 'POS_hw_bundle_items', 'POS_hw_bundles', 'POS_hw_products',
            'POS_deposit_return_lines', 'POS_deposit_returns', 'POS_supplier_empties', 'POS_suppliers', 'POS_offline_issues', 'POS_backups', 'POS_error_events', 'POS_invoice_lines', 'POS_member_token_movements', 'POS_member_fees', 'POS_invoices', 'POS_invoice_counters', 'POS_subscriptions', 'POS_billing_payments', 'POS_email_tokens', 'POS_mail_outbox', 'POS_platform_users', 'POS_platform_audit', 'POS_support_grants', 'POS_task_runs', 'POS_event_prices', 'POS_event_costs', 'POS_qr_points', 'POS_events', 'POS_cash_categories', 'POS_stock_movements', 'POS_stock_items', 'POS_terminal_payments', 'POS_payment_terminals', 'POS_payment_providers', 'POS_print_jobs', 'POS_print_routes', 'POS_printers', 'POS_fiscal_journal', 'POS_journal_heads', 'POS_z_reports', 'POS_ticket_payments', 'POS_ticket_vat', 'POS_ticket_lines', 'POS_tickets', 'POS_ticket_counters',
            'POS_cash_movements', 'POS_cash_sessions', 'POS_guest_order_lines', 'POS_guest_orders', 'POS_order_events', 'POS_order_line_modifiers', 'POS_order_lines', 'POS_order_sends', 'POS_order_batches', 'POS_orders', 'POS_order_counters', 'POS_members',
            'POS_device_production_areas', 'POS_tables', 'POS_floor_areas', 'POS_user_recovery_codes', 'POS_user_mfa', 'POS_modifier_allergens', 'POS_product_allergens', 'POS_product_modifier_groups', 'POS_modifiers', 'POS_modifier_groups',
            'POS_variant_location_settings', 'POS_product_variants', 'POS_products', 'POS_categories', 'POS_production_areas',
            'POS_audit_log', 'POS_auth_throttle', 'POS_devices', 'POS_user_location_roles', 'POS_role_permissions', 'POS_roles', 'POS_users', 'POS_locations', 'POS_organizations'] as $table) {
            $pdo->exec("TRUNCATE TABLE $table");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    protected function app(SessionStore $session): Application
    {
        $app = $this->createApp(['app.key' => self::APP_KEY] + $this->appConfig);
        $app->container()->instance(\App\Services\Http\HttpTransport::class, $this->sumup);
        $app->container()->instance(\App\Services\Mail\Mailer::class, $this->mailer);
        $app->container()->instance(Database::class, $this->db);
        $app->container()->instance(ClockInterface::class, $this->clock);
        $app->container()->instance(SessionStore::class, $session);
        $app->container()->instance(\App\Services\Backup\BackupService::class, new \App\Services\Backup\BackupService($this->db, $this->clock, $this->backupDir));

        return $app;
    }

    protected function client(string $ip = '198.51.100.10'): TestClient
    {
        return new TestClient(fn (ArraySessionStore $s): Application => $this->app($s), $ip);
    }

    /**
     * Maakt een organisatie aan via het bootstrap-script (zoals in productie via phpMyAdmin).
     *
     * @return array{org: int, location: int, owner: int}
     */
    protected function bootstrapOrganization(string $name = 'Café De Hoek', string $ownerEmail = 'eigenaar@example.test'): array
    {
        $sql = OrganizationBootstrapSql::build($name, $name, 'Eigenaar ' . $name, $ownerEmail, (new PasswordHasher())->hash(self::PASSWORD));
        foreach (SqlSplitter::split($sql) as $statement) {
            $this->db->pdo()->exec($statement);
        }
        $org = (int) $this->db->query('SELECT id FROM POS_organizations WHERE name = ?', [$name])->fetchColumn();
        // De tests van Sprint 2–8 controleren het btw-plichtige gedrag; de live-sprinttests zetten zelf 'exempt'.
        $this->db->query("UPDATE POS_organizations SET vat_regime = 'liable' WHERE id = ?", [$org]);

        return [
            'org' => $org,
            'location' => (int) $this->db->query('SELECT id FROM POS_locations WHERE organization_id = ?', [$org])->fetchColumn(),
            'owner' => (int) $this->db->query('SELECT id FROM POS_users WHERE email = ?', [$ownerEmail])->fetchColumn(),
        ];
    }

    protected function roleId(int $org, string $code): int
    {
        return (int) (new AccessRepository($this->db))->findRoleIdByCode($org, $code);
    }

    /** Maakt rechtstreeks een gebruiker aan (testdata), met optioneel wachtwoord/PIN. */
    protected function createUser(int $org, int $location, string $roleCode, string $name, ?string $email = null, ?string $pin = null, bool $withPassword = false): int
    {
        $pinHash = $pin !== null ? (new PinHasher(new PasswordHasher(), new Config(['app' => ['key' => self::APP_KEY]])))->hash($pin) : null;
        $this->db->query(
            'INSERT INTO POS_users (organization_id, display_name, email, password_hash, pin_hash) VALUES (?, ?, ?, ?, ?)',
            [$org, $name, $email, $withPassword ? (new PasswordHasher())->hash(self::PASSWORD) : null, $pinHash],
        );
        $id = (int) $this->db->pdo()->lastInsertId();
        $this->db->query(
            'INSERT INTO POS_user_location_roles (organization_id, user_id, location_id, role_id) VALUES (?, ?, ?, ?)',
            [$org, $id, $location, $this->roleId($org, $roleCode)],
        );

        return $id;
    }

    /** @var array<string, string> e-mail => TOTP-geheim (ruwe bytes), per test */
    protected array $mfaSecrets = [];

    /**
     * Volledige aanmelding zoals een echte gebruiker: wachtwoord, daarna tweestapsverificatie
     * instellen (eerste keer) of een code ingeven. Bij een fout (401/403/429) stopt de helper.
     */
    protected function login(string $email, string $password = self::PASSWORD, string $ip = '198.51.100.10'): TestClient
    {
        $client = $this->client($ip);
        $body = $client->json('POST', '/api/v1/auth/login', ['email' => $email, 'password' => $password]);
        if ($client->status() !== 200) {
            return $client;
        }
        $key = mb_strtolower($email);
        if (($body['data']['next'] ?? null) === 'mfa_enrollment_required') {
            $setup = $client->json('POST', '/api/v1/auth/mfa/enroll')['data'];
            $this->mfaSecrets[$key] = (string) \App\Services\Security\Base32::decode($setup['secret']);
            $client->json('POST', '/api/v1/auth/mfa/enroll/confirm', ['code' => $this->totpNow($key)]);
        } elseif (($body['data']['next'] ?? null) === 'mfa_required') {
            $this->clock->advance(30); // elke code mag maar één keer gebruikt worden
            $client->json('POST', '/api/v1/auth/mfa/verify', ['code' => $this->totpNow($key)]);
        }

        return $client;
    }

    protected function totpNow(string $email): string
    {
        return \App\Services\Security\Totp::code($this->mfaSecrets[mb_strtolower($email)], \App\Services\Security\Totp::step($this->clock->now()->getTimestamp()));
    }

    /** @return list<string> acties in de audit-log van een organisatie */
    protected function auditActions(int $org): array
    {
        return array_map('strval', $this->db->query('SELECT action FROM POS_audit_log WHERE organization_id = ? ORDER BY id', [$org])->fetchAll(\PDO::FETCH_COLUMN));
    }
}
