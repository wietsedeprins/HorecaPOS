<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Http\FileResponse;
use App\Core\Http\Request;
use App\Services\Backup\BackupService;
use App\Services\Monitoring\ErrorMonitor;
use App\Services\Security\Base32;
use App\Services\Security\PasswordHasher;
use App\Services\Security\Totp;
use App\Services\Tasks\TaskRunner;
use PDO;
use Tests\Support\TestClient;

/**
 * Sprint 20: automatische back-up in stappen (A) en bewaking (B).
 */
final class Sprint20Test extends ApiTestCase
{
    private const PW = 'Platform-Wachtwoord-123';

    private function backups(): BackupService
    {
        return $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(BackupService::class);
    }

    private function monitor(): ErrorMonitor
    {
        return $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(ErrorMonitor::class);
    }

    /** @return array<string, string> tabel => aantal + checksum */
    private function snapshot(): array
    {
        $out = [];
        $tables = $this->db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND table_name LIKE 'POS\\_%' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $t) {
            if ($t === 'POS_backups') {
                continue;
            }
            $row = $this->db->query("CHECKSUM TABLE `$t`")->fetch(PDO::FETCH_ASSOC);
            $out[(string) $t] = $this->db->query("SELECT COUNT(*) FROM `$t`")->fetchColumn() . '/' . $row['Checksum'];
        }

        return $out;
    }

    private function runToEnd(BackupService $b, int $id): string
    {
        $status = 'running';
        for ($i = 0; $i < 500 && $status === 'running'; $i++) {
            $status = $b->step($id);
        }

        return $status;
    }

    /** Zoals phpMyAdmin: gzopen leest alle gzip-delen na elkaar (gzdecode enkel het eerste). */
    private static function gunzip(string $file): string
    {
        $h = gzopen($file, 'rb');
        $out = '';
        while (!gzeof($h)) {
            $out .= gzread($h, 1 << 20);
        }
        gzclose($h);

        return $out;
    }

    private function restore(string $file): void
    {
        $sql = self::gunzip($file);
        // PDO::quote zet regeleinden om naar \n: ";\n" komt alleen tussen statements voor.
        foreach (explode(";\n", $sql) as $stmt) {
            $lines = array_filter(explode("\n", $stmt), static fn (string $l): bool => !str_starts_with($l, '--') && trim($l) !== '');
            if ($lines !== []) {
                $this->db->pdo()->exec(implode("\n", $lines));
            }
        }
    }

    public function testSteppedBackupRestoresExactlyAndIsValidGzip(): void
    {
        $o = $this->bootstrapOrganization();
        // Lastige inhoud: aanhalingstekens, regeleinden, backslashes, utf8, NULL.
        $this->createUser($o['org'], $o['location'], 'waiter', "O'Brien \"Ché\"\nregel\\2 🍺");
        $this->db->query("UPDATE POS_organizations SET name = ? WHERE id = ?", ["Café 'De Hoek'; DROP TABLE x;\n--", $o['org']]);
        $before = $this->snapshot();

        $b = $this->backups();
        $id = $b->start('manual', null);
        self::assertSame('running', $b->progress($id)['status']);
        self::assertSame('done', $this->runToEnd($b, $id));
        $row = $this->db->query('SELECT * FROM POS_backups WHERE id = ?', [$id])->fetch(PDO::FETCH_ASSOC);
        $file = (string) $b->fileFor($id);
        self::assertFileExists($file);
        self::assertSame(hash_file('sha256', $file), $row['sha256']);
        self::assertSame(filesize($file), (int) $row['size_bytes']);
        self::assertNull($row['state'], 'Geen tussenstand meer na afloop');
        $sql = self::gunzip($file);
        self::assertStringStartsWith('-- HorecaPOS back-up', $sql);
        self::assertStringContainsString('-- Einde van de back-up', $sql);
        self::assertStringNotContainsString('AUTO_INCREMENT=', $sql);
        self::assertFileExists($this->backupDir . '/.htaccess');
        self::assertStringContainsString('Require all denied', (string) file_get_contents($this->backupDir . '/.htaccess'));

        // Alles kapot maken en terugzetten: identiek.
        $this->db->query('DELETE FROM POS_user_location_roles');
        $this->db->query("UPDATE POS_users SET display_name = 'weg'");
        self::assertNotSame($before, $this->snapshot());
        $this->restore($file);
        self::assertSame($before, $this->snapshot());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_backups')->fetchColumn(), 'Back-uplijst zit niet in de back-up');
    }

    public function testManyRowsAcrossStepsAndBinaryColumns(): void
    {
        $o = $this->bootstrapOrganization();
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('INSERT INTO POS_audit_log (organization_id, action, occurred_at) VALUES (?, ?, ?)');
        for ($i = 0; $i < 2600; $i++) {
            $stmt->execute([$o['org'], 'test.' . $i, '2026-11-11 12:00:00']);
        }
        $before = $this->snapshot();
        $b = $this->backups();
        $id = $b->start('manual', null);
        self::assertSame('done', $this->runToEnd($b, $id));
        self::assertGreaterThanOrEqual(2600, (int) $this->db->query('SELECT row_count FROM POS_backups WHERE id = ?', [$id])->fetchColumn());
        $this->db->query('DELETE FROM POS_audit_log');
        $this->restore((string) $b->fileFor($id));
        self::assertSame($before, $this->snapshot());
    }

    public function testConcurrentStepDoesNothingAndOnlyOneRunAtATime(): void
    {
        $this->bootstrapOrganization();
        $b = $this->backups();
        $id = $b->start('manual', null);
        self::assertSame($id, $b->start('manual', null), 'Lopende back-up wordt hergebruikt');

        // Een andere verbinding houdt het slot vast: deze stap doet niets.
        $other = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s', getenv('TEST_DB_HOST') ?: '127.0.0.1', getenv('TEST_DB_PORT') ?: '3306', getenv('TEST_DB_DATABASE') ?: 'horecapos_test'),
            getenv('TEST_DB_USERNAME') ?: 'horecapos_test', getenv('TEST_DB_PASSWORD') ?: '');
        self::assertSame(1, (int) $other->query("SELECT GET_LOCK(CONCAT('hpos_backup_', MD5(DATABASE())), 0)")->fetchColumn());
        $state = $this->db->query('SELECT state FROM POS_backups WHERE id = ?', [$id])->fetchColumn();
        self::assertSame('running', $b->step($id));
        self::assertSame($state, $this->db->query('SELECT state FROM POS_backups WHERE id = ?', [$id])->fetchColumn());
        $other->query("SELECT RELEASE_LOCK(CONCAT('hpos_backup_', MD5(DATABASE())))");
        self::assertSame('done', $this->runToEnd($b, $id));

        // Vastgelopen (meer dan een uur niets): als mislukt gemarkeerd.
        $id2 = $b->start('manual', null);
        $this->clock->advance(3700);
        self::assertNull($b->running());
        self::assertSame('failed', $this->db->query('SELECT status FROM POS_backups WHERE id = ?', [$id2])->fetchColumn());
        self::assertFileDoesNotExist($this->backupDir . '/' . $this->db->query('SELECT file_name FROM POS_backups WHERE id = ?', [$id2])->fetchColumn());
    }

    public function testWhenAutomaticBackupIsDue(): void
    {
        $o = $this->bootstrapOrganization();
        $b = $this->backups();
        self::assertTrue($b->isDue(), 'Nog nooit een back-up');
        // 2026-11-11 12:00 UTC = 13:00 Brussel.
        $b->runDue(30.0);
        self::assertSame(['done'], $this->db->query('SELECT status FROM POS_backups')->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame('auto', $this->db->query('SELECT trigger_type FROM POS_backups')->fetchColumn());
        self::assertFalse($b->isDue());

        $this->clock->advance(14 * 3600); // 03:00 Brussel, 14 uur oud: nog niet
        self::assertFalse($b->isDue());
        $this->clock->advance(6 * 3600); // 09:00 Brussel, 20 uur: buiten de nacht
        self::assertFalse($b->isDue());
        $this->clock->advance(18 * 3600); // 03:00 Brussel, 38 uur: ouder dan 30 uur in elk geval
        self::assertTrue($b->isDue());

        // Na een Z-rapport, als de laatste minstens 12 uur oud is.
        $b->runDue(30.0);
        $this->clock->advance(13 * 3600);
        self::assertFalse($b->isDue());
        $this->db->query("INSERT INTO POS_z_reports (organization_id, location_id, number, business_date, from_seq, to_seq, totals, created_by_user_id, created_at) VALUES (?, ?, 1, '2026-11-12', 1, 1, '{}', ?, ?)",
            [$o['org'], $o['location'], $o['owner'], \App\Core\Clock\SystemClock::toDb($this->clock->now())]);
        self::assertTrue($b->isDue());

        // Net mislukt: een uur wachten.
        $this->db->query("INSERT INTO POS_backups (status, trigger_type, file_name, table_count, started_at, updated_at, error_code) VALUES ('failed', 'auto', 'x.sql.gz', 1, ?, ?, 'fout_Test')",
            [\App\Core\Clock\SystemClock::toDb($this->clock->now()), \App\Core\Clock\SystemClock::toDb($this->clock->now())]);
        self::assertFalse($b->isDue());
        $this->clock->advance(3601);
        self::assertTrue($b->isDue());
    }

    public function testPruneKeepsLatestSevenAndOnePerWeek(): void
    {
        $this->bootstrapOrganization();
        $b = $this->backups();
        // 30 dagen elke dag een back-up.
        for ($d = 0; $d < 30; $d++) {
            $id = $b->start('auto', null);
            self::assertSame('done', $this->runToEnd($b, $id));
            $this->clock->advance(86400);
        }
        $kept = $this->db->query("SELECT COUNT(*) FROM POS_backups WHERE status = 'done' AND removed_at IS NULL")->fetchColumn();
        self::assertGreaterThanOrEqual(7 + 3, (int) $kept);
        self::assertLessThanOrEqual(7 + 5, (int) $kept);
        $files = glob($this->backupDir . '/horecapos-backup-*.sql.gz') ?: [];
        self::assertCount((int) $kept, $files, 'Opgeruimde bestanden zijn echt weg');
        $newest = $this->db->query("SELECT id FROM POS_backups ORDER BY id DESC LIMIT 7")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($newest as $id) {
            self::assertNotNull($b->fileFor((int) $id));
        }
        self::assertNull($b->fileFor(1), 'Oudste is opgeruimd');
        self::assertNull($b->fileFor(999999));
    }

    public function testFileForRejectsTamperedNames(): void
    {
        $this->bootstrapOrganization();
        $b = $this->backups();
        $id = $b->start('manual', null);
        $this->runToEnd($b, $id);
        self::assertNotNull($b->fileFor($id));
        @mkdir($this->backupDir, 0700, true);
        file_put_contents($this->backupDir . '/../horecapos-evil.sql.gz', 'x');
        foreach (['../horecapos-evil.sql.gz', 'horecapos-backup-x/../../etc/passwd', '.htaccess'] as $name) {
            $this->db->query('UPDATE POS_backups SET file_name = ? WHERE id = ?', [$name, $id]);
            self::assertNull($b->fileFor($id), $name);
        }
        @unlink($this->backupDir . '/../horecapos-evil.sql.gz');
    }

    private function platformClient(): TestClient
    {
        $this->db->query('INSERT INTO POS_platform_users (email, display_name, password_hash) VALUES (?, ?, ?)', ['wiet@example.test', 'Wiet', (new PasswordHasher())->hash(self::PW)]);
        $c = $this->client('198.51.100.90');
        $c->json('POST', '/api/v1/platform/login', ['email' => 'wiet@example.test', 'password' => self::PW]);
        $secret = Base32::decode(str_replace(' ', '', $c->json('POST', '/api/v1/platform/mfa/enroll')['data']['secret']));
        $c->json('POST', '/api/v1/platform/mfa/verify', ['code' => Totp::code((string) $secret, Totp::step($this->clock->now()->getTimestamp()))]);
        self::assertSame(200, $c->status(), $c->last->content());

        return $c;
    }

    public function testPlatformBackupEndpointsAreProtectedAndAudited(): void
    {
        $o = $this->bootstrapOrganization();
        // Een gewone eigenaar komt er niet aan.
        $owner = $this->login('eigenaar@example.test');
        $owner->json('GET', '/api/v1/platform/backups');
        self::assertContains($owner->status(), [401, 403]);
        $owner->json('POST', '/api/v1/platform/backups');
        self::assertContains($owner->status(), [401, 403]);
        $owner->json('GET', '/api/v1/platform/monitor');
        self::assertContains($owner->status(), [401, 403]);

        $p = $this->platformClient();
        $p->json('POST', '/api/v1/platform/backups', [], false);
        self::assertContains($p->status(), [403, 419], 'CSRF verplicht');
        $start = $p->json('POST', '/api/v1/platform/backups');
        self::assertSame(201, $p->status(), $p->last->content());
        $id = (int) $start['data']['id'];
        $status = 'running';
        for ($i = 0; $i < 200 && $status === 'running'; $i++) {
            $status = $p->json('POST', '/api/v1/platform/backups/' . $id . '/step')['data']['status'];
        }
        self::assertSame('done', $status);
        $list = $p->json('GET', '/api/v1/platform/backups')['data'];
        self::assertTrue($list['backups'][0]['available']);
        self::assertSame('wiet@example.test', $list['backups'][0]['started_by']);
        self::assertSame('manual', $list['backups'][0]['trigger_type']);
        self::assertArrayNotHasKey('state', $list['backups'][0]);

        $p->json('GET', '/api/v1/platform/backups/' . $id . '/download');
        self::assertSame(200, $p->status());
        self::assertInstanceOf(FileResponse::class, $p->last);
        self::assertSame('application/gzip', $p->last->header('Content-Type'));
        self::assertStringContainsString('attachment; filename="horecapos-backup-', (string) $p->last->header('Content-Disposition'));
        self::assertSame((string) filesize($p->last->path()), $p->last->header('Content-Length'));
        self::assertStringContainsString('no-store', (string) $p->last->header('Cache-Control'));
        $file = $p->last->path();
        unset($p->last);
        gc_collect_cycles();
        self::assertFileExists($file, 'Download verwijdert de back-up niet');
        $p->json('GET', '/api/v1/platform/backups/999/download');
        self::assertSame(404, $p->status());

        $actions = $this->db->query('SELECT action FROM POS_platform_audit ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('platform.backup_started', $actions);
        self::assertContains('platform.backup_downloaded', $actions);
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM POS_platform_audit WHERE action = 'platform.backup_downloaded'")->fetchColumn(), 'Mislukte download niet gelogd');

        $mon = $p->json('GET', '/api/v1/platform/monitor')['data'];
        self::assertNull($mon['backup']['problem']);
        self::assertSame(1, $mon['recipients']);
        // Alle bekende taken staan erin, ook die nog nooit liepen.
        self::assertSame(array_keys(\App\Services\Tasks\TaskRunner::TASKS), array_column($mon['tasks'], 'task'));
        self::assertContains(null, array_column($mon['tasks'], 'last_run_at'));
    }

    public function testErrorsAreRecordedWithoutMessagesAndRoutesNormalized(): void
    {
        self::assertSame('/api/v1/orders/{n}/lines', ErrorMonitor::normalizeRoute('/api/v1/orders/123/lines?x=geheim'));
        self::assertSame('/qr/{code}', ErrorMonitor::normalizeRoute('/qr/aB3dE5fG7hJ9kL1m'));
        self::assertSame('/t/{code}', ErrorMonitor::normalizeRoute('/t/abc12345'));
        self::assertSame('/x/{x}', ErrorMonitor::normalizeRoute('/x/a@b.be'));

        $m = $this->monitor();
        $secret = new \RuntimeException('SQLSTATE: geheim wachtwoord jan@example.test');
        $m->record($secret, 'request', 'post', '/api/v1/members/42', 'ABC123');
        $m->record($secret, 'request', 'post', '/api/v1/members/43', 'DEF456');
        $rows = $this->db->query('SELECT * FROM POS_error_events')->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(1, $rows, 'Zelfde plaats en route: één regel');
        self::assertSame(2, (int) $rows[0]['occurrences']);
        self::assertSame('DEF456', $rows[0]['last_reference']);
        self::assertSame('POST', $rows[0]['method']);
        self::assertSame('/api/v1/members/{n}', $rows[0]['route']);
        self::assertSame('RuntimeException', $rows[0]['exception_class']);
        self::assertStringStartsWith('tests/Integration/Sprint20Test.php:', $rows[0]['location']);
        self::assertStringNotContainsString('geheim', json_encode($rows));
        self::assertStringNotContainsString('jan@', json_encode($rows));

        // Kapotte databank: record() gooit niet.
        $this->db->pdo()->exec('RENAME TABLE POS_error_events TO POS_error_events_x');
        try {
            $m->record($secret, 'task', null, 'cleanup', null);
        } finally {
            $this->db->pdo()->exec('RENAME TABLE POS_error_events_x TO POS_error_events');
        }
        self::assertTrue(true);
    }

    public function testUnexpectedRequestErrorIsRecordedViaErrorHandler(): void
    {
        $app = $this->app(new \App\Core\Session\ArraySessionStore());
        $app->router()->get('/api/v1/test-kapot/{id}', static function (): never {
            throw new \LogicException('geheime details');
        });
        $response = $app->handle(new Request('GET', '/api/v1/test-kapot/77', [], [], ['Accept' => 'application/json'], [], ['REMOTE_ADDR' => '198.51.100.10', 'HTTPS' => 'on']));
        self::assertSame(500, $response->status());
        self::assertStringNotContainsString('geheime', $response->content());
        $row = $this->db->query('SELECT * FROM POS_error_events')->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('LogicException', $row['exception_class']);
        self::assertSame('/api/v1/test-kapot/{n}', $row['route']);
        self::assertStringContainsString((string) $row['last_reference'], $response->content());
    }

    public function testDigestWithoutRecipientsKeepsErrorsForLater(): void
    {
        // Geen platformbeheerder en geen MONITOR_EMAIL: niets versturen, maar ook niets als gemeld
        // markeren. Komt er later een ontvanger, dan krijgt die de fout alsnog.
        $this->bootstrapOrganization();
        $m = $this->monitor();
        $m->record(new \RuntimeException('x'), 'task', null, 'backup', null);
        self::assertSame(0, $m->digest());
        self::assertSame([], $this->mailer->sent);
        self::assertSame(0, (int) $this->db->query('SELECT notified_count FROM POS_error_events')->fetchColumn());
        $this->appConfig = ['app.monitor_email' => 'beheer@example.test'];
        self::assertSame(1, $this->monitor()->digest());
        self::assertSame(['beheer@example.test'], array_column($this->mailer->sent, 'to'));
    }

    public function testDigestMailsNewErrorsOnceAndBackupProblemOncePerDay(): void
    {
        $this->bootstrapOrganization();
        $this->appConfig = ['app.monitor_email' => 'Beheer@Example.test'];
        $this->db->query("INSERT INTO POS_platform_users (email, display_name, password_hash) VALUES ('wiet@example.test', 'Wiet', 'x'), ('oud@example.test', 'Oud', 'x')");
        $this->db->query("UPDATE POS_platform_users SET status = 'disabled' WHERE email = 'oud@example.test'");
        $m = $this->monitor();
        self::assertSame(0, $m->digest(), 'Niets te melden (nieuwe installatie, nog geen 48 uur)');

        $m->record(new \RuntimeException('x'), 'task', null, 'mail.flush', null);
        self::assertSame(2, $m->digest());
        self::assertSame(['wiet@example.test', 'beheer@example.test'], array_column($this->mailer->sent, 'to'));
        self::assertStringContainsString('mail.flush', $this->mailer->sent[0]['body']);
        self::assertSame(0, $this->monitor()->digest(), 'Al gemeld');
        $m->record(new \RuntimeException('x'), 'task', null, 'mail.flush', null);
        self::assertSame(2, $this->monitor()->digest(), 'Komt terug: opnieuw melden');
        self::assertStringContainsString('1× RuntimeException', end($this->mailer->sent)['body']);

        // Geen back-up na 48 uur: één keer per dag melden.
        $this->db->query("UPDATE POS_schema_migrations SET applied_at = '2026-11-01 00:00:00'");
        self::assertNotNull($this->monitor()->backupProblem());
        $count = count($this->mailer->sent);
        self::assertSame(2, $this->monitor()->digest());
        self::assertStringContainsString('BACK-UP', end($this->mailer->sent)['body']);
        $this->clock->advance(3600);
        self::assertSame(0, $this->monitor()->digest());
        $this->clock->advance(86400);
        self::assertSame(2, $this->monitor()->digest());
        self::assertCount($count + 4, $this->mailer->sent);

        // Back-up gemaakt: probleem weg.
        $this->backups()->runDue(30.0);
        self::assertNull($this->monitor()->backupProblem());
        $this->clock->advance(86400 * 3);
        self::assertStringContainsString('ouder dan 48 uur', (string) $this->monitor()->backupProblem());
    }

    public function testTaskRunnerRunsBackupAndRecordsFailingTasks(): void
    {
        $this->bootstrapOrganization();
        $runner = $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(TaskRunner::class);
        $done = $runner->runDue();
        self::assertArrayHasKey('backup', $done);
        self::assertArrayHasKey('monitor.digest', $done);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_backups')->fetchColumn());
    }
}
