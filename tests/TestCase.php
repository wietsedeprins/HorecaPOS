<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Application;
use App\Core\Bootstrap;
use App\Core\Http\Request;
use App\Core\Http\Response;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected string $logDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logDir = sys_get_temp_dir() . '/horecapos-test-logs-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->logDir . '/*') ?: [] as $file) {
            if (getenv('KEEP_TEST_LOGS')) { @copy($file, sys_get_temp_dir() . '/last-test-' . basename($file)); }
            @unlink($file);
        }
        @rmdir($this->logDir);
        parent::tearDown();
    }

    /** @param array<string, mixed> $overrides */
    protected function createApp(array $overrides = []): Application
    {
        return Bootstrap::createApplication(dirname(__DIR__), $overrides + [
            'logging.path' => $this->logDir,
            'app.env' => 'testing',
            'app.debug' => false,
        ]);
    }

    /** @param array<string, string> $headers */
    protected function request(Application $app, string $method, string $path, array $headers = []): Response
    {
        return $app->handle(new Request($method, $path, [], [], $headers));
    }

    protected function logContents(): string
    {
        $out = '';
        foreach (glob($this->logDir . '/*.log') ?: [] as $file) {
            $out .= (string) file_get_contents($file);
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    protected static function testDatabaseConfig(): ?array
    {
        $get = static fn (string $k): string => (string) (getenv($k) ?: ($_ENV[$k] ?? ''));
        if ($get('TEST_DB_DATABASE') === '') {
            return null;
        }

        return [
            'host' => $get('TEST_DB_HOST') ?: '127.0.0.1',
            'port' => (int) ($get('TEST_DB_PORT') ?: 3306),
            'socket' => $get('TEST_DB_SOCKET'),
            'database' => $get('TEST_DB_DATABASE'),
            'username' => $get('TEST_DB_USERNAME'),
            'password' => $get('TEST_DB_PASSWORD'),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'timeout' => 3,
        ];
    }
}
