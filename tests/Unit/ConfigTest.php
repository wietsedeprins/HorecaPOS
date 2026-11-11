<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testDotNotationGetAndSet(): void
    {
        $config = new Config(['app' => ['name' => 'X', 'nested' => ['a' => 1]]]);

        self::assertSame('X', $config->get('app.name'));
        self::assertSame(1, $config->get('app.nested.a'));
        self::assertSame('d', $config->get('app.missing', 'd'));

        $config->set('database.mysql.host', 'db');
        self::assertSame('db', $config->get('database.mysql.host'));
    }

    public function testLoadsProjectConfigDirectory(): void
    {
        $config = Config::fromDirectory(dirname(__DIR__, 2) . '/config');

        self::assertSame('utf8mb4', $config->get('database.mysql.charset'));
        self::assertContains('System', $config->get('modules'));
    }
}
