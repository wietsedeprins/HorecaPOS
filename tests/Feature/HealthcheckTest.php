<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\Database;
use PDO;
use Tests\TestCase;

final class HealthcheckTest extends TestCase
{
    public function testHealthyWhenDatabaseResponds(): void
    {
        $app = $this->createApp();
        // In-memory SQLite volstaat om "SELECT 1" te beantwoorden; geen echte DB nodig.
        $app->container()->instance(Database::class, Database::fromPdo(new PDO('sqlite::memory:')));

        $response = $this->request($app, 'GET', '/api/health');

        self::assertSame(200, $response->status());
        self::assertStringStartsWith('application/json', (string) $response->header('content-type'));
        self::assertSame('no-store', $response->header('cache-control'));
        $body = json_decode($response->content(), true);
        self::assertSame('ok', $body['status']);
        self::assertSame(['app' => 'ok', 'database' => 'ok'], $body['checks']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $body['time']);
        self::assertSame(['status', 'checks', 'time'], array_keys($body));
    }

    public function testDegradedWithoutLeakingDetailsWhenDatabaseUnreachable(): void
    {
        $secretPassword = 'Zeer-Geheim-' . bin2hex(random_bytes(4));
        $app = $this->createApp([
            'database.mysql' => [
                'host' => '127.0.0.1',
                'port' => 1, // niets luistert hier
                'database' => 'secret_db_name',
                'username' => 'secret_user',
                'password' => $secretPassword,
                'timeout' => 1,
            ],
        ]);

        $response = $this->request($app, 'GET', '/api/health');
        $content = $response->content();

        self::assertSame(503, $response->status());
        self::assertSame('degraded', json_decode($content, true)['status']);
        self::assertSame('fail', json_decode($content, true)['checks']['database']);

        foreach ([$secretPassword, 'secret_user', 'secret_db_name', '127.0.0.1', dirname(__DIR__, 2), 'SQLSTATE', 'PDO'] as $needle) {
            self::assertStringNotContainsString($needle, $content, 'Healthcheck lekt: ' . $needle);
        }
        // Wachtwoord mag ook niet in de log terechtkomen.
        self::assertStringNotContainsString($secretPassword, $this->logContents());
        self::assertStringContainsString('Healthcheck: database onbereikbaar', $this->logContents());
    }

    public function testHeadRequestHasNoBody(): void
    {
        $app = $this->createApp();
        $app->container()->instance(Database::class, Database::fromPdo(new PDO('sqlite::memory:')));

        $response = $this->request($app, 'HEAD', '/api/health');
        self::assertSame(200, $response->status());
        self::assertSame('', $response->content());
    }
}
