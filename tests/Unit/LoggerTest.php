<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Logging\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LoggerTest extends TestCase
{
    public function testRedactsSensitiveContextKeys(): void
    {
        $clean = Logger::sanitize([
            'password' => 'geheim',
            'DB_PASSWORD' => 'geheim',
            'api_token' => 'abc',
            'customer_email' => 'jan@example.be',
            'nested' => ['pin' => '1234', 'table' => 5],
            'table' => 7,
        ]);

        self::assertSame('[REDACTED]', $clean['password']);
        self::assertSame('[REDACTED]', $clean['DB_PASSWORD']);
        self::assertSame('[REDACTED]', $clean['api_token']);
        self::assertSame('[REDACTED]', $clean['customer_email']);
        self::assertSame(['pin' => '[REDACTED]', 'table' => 5], $clean['nested']);
        self::assertSame(7, $clean['table']);
    }

    public function testMasksSecretsInsideStrings(): void
    {
        self::assertSame('mysql://user:[REDACTED]@host/db', Logger::maskSecrets('mysql://user:s3cret@host/db'));
        self::assertSame('host=x;password=[REDACTED];db=y', Logger::maskSecrets('host=x;password=s3cret;db=y'));
    }

    public function testExceptionTraceContainsNoArguments(): void
    {
        $fn = static function (string $secret): never {
            throw new RuntimeException('mislukt');
        };
        try {
            $fn('SUPERGEHEIM');
        } catch (RuntimeException $e) {
            $encoded = json_encode(Logger::describeException($e));
            self::assertIsString($encoded);
            self::assertStringNotContainsString('SUPERGEHEIM', $encoded);
            self::assertStringContainsString('mislukt', $encoded);
        }
    }

    public function testWritesJsonLinesAndRespectsLevel(): void
    {
        $dir = sys_get_temp_dir() . '/horecapos-logger-' . bin2hex(random_bytes(4));
        $logger = new Logger($dir, 'warning');
        $logger->info('niet gelogd');
        $logger->error('wel gelogd', ['password' => 'x']);

        $files = glob($dir . '/*.log') ?: [];
        self::assertCount(1, $files);
        $lines = file($files[0], FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(1, $lines);
        $entry = json_decode($lines[0], true);
        self::assertSame('error', $entry['level']);
        self::assertSame('[REDACTED]', $entry['context']['password']);

        array_map('unlink', $files);
        rmdir($dir);
    }
}
