#!/usr/bin/env php
<?php

/**
 * Migratietool (alleen CLI).
 *
 *   php scripts/migrate.php status            Toon status van alle migraties
 *   php scripts/migrate.php up                Voer openstaande migraties uit (vraagt bevestiging)
 *   php scripts/migrate.php up --force        Idem, zonder bevestiging (bv. CI)
 *   php scripts/migrate.php sql               SQL-script voor openstaande migraties (vereist DB-verbinding)
 *   php scripts/migrate.php sql --all         SQL-script voor alle migraties (zonder DB-verbinding)
 *   php scripts/migrate.php sql --after=VERSIE  SQL-script voor migraties na VERSIE (zonder DB-verbinding)
 *
 * Het SQL-script is bedoeld voor productie zonder SSH: uitvoeren via phpMyAdmin > SQL.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Database\Database;
use App\Core\Database\Migrator;

$app = Bootstrap::createApplication($basePath);
$container = $app->container();
$config = $container->get(Config::class);
$directory = $basePath . '/database/migrations';

$command = $argv[1] ?? 'status';
$options = array_slice($argv, 2);
$hasOption = static fn (string $name): bool => in_array('--' . $name, $options, true);
$optionValue = static function (string $name) use ($options): ?string {
    foreach ($options as $option) {
        if (str_starts_with($option, '--' . $name . '=')) {
            return substr($option, strlen($name) + 3);
        }
    }
    return null;
};

$migrator = static fn (): Migrator => new Migrator($container->get(Database::class)->pdo(), $directory);

try {
    switch ($command) {
        case 'status':
            $rows = $migrator()->status();
            if ($rows === []) {
                echo "Geen migraties gevonden.\n";
                break;
            }
            foreach ($rows as $row) {
                printf("  %-14s %s%s\n", '[' . $row['status'] . ']', $row['version'], $row['batch'] !== null ? '  (batch ' . $row['batch'] . ', ' . $row['applied_at'] . ')' : '');
            }
            break;

        case 'up':
            $m = $migrator();
            $pending = $m->pending();
            if ($pending === []) {
                echo "Niets te migreren.\n";
                break;
            }
            echo "Omgeving: " . $config->get('app.env') . "\n";
            echo "Database: " . $config->get('database.mysql.database') . "\n";
            echo "Openstaande migraties:\n";
            foreach (array_keys($pending) as $version) {
                echo "  - $version\n";
            }
            if (!$hasOption('force')) {
                if ($config->get('app.env') === 'production') {
                    echo "\nPRODUCTIE: heb je een back-up gemaakt? ";
                }
                echo "Typ 'ja' om door te gaan: ";
                $answer = trim((string) fgets(STDIN));
                if (strtolower($answer) !== 'ja') {
                    echo "Afgebroken.\n";
                    exit(1);
                }
            }
            $m->migrate(static function (string $version, int $ms): void {
                printf("  OK  %s (%d ms)\n", $version, $ms);
            });
            echo "Klaar.\n";
            break;

        case 'sql':
            $all = Migrator::discover($directory);

            if ($hasOption('all')) {
                $selection = $all;
            } elseif (($after = $optionValue('after')) !== null) {
                $selection = array_filter($all, static fn (string $v): bool => strcmp($v, $after) > 0, ARRAY_FILTER_USE_KEY);
            } else {
                $selection = $migrator()->pending();
            }
            if ($selection === []) {
                fwrite(STDERR, "Geen migraties geselecteerd.\n");
                exit(0);
            }
            echo Migrator::buildManualScript($selection);
            break;

        default:
            fwrite(STDERR, "Onbekend commando. Gebruik: status | up [--force] | sql [--all|--after=VERSIE]\n");
            exit(2);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'FOUT: ' . App\Core\Logging\Logger::maskSecrets($e->getMessage()) . "\n");
    exit(1);
}
