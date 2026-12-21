<?php

/**
 * Vergelijkt het schema van de database met een verse opbouw uit de migratiebestanden, op dezelfde
 * versie. Nodig na het terugzetten van een export uit phpMyAdmin: die laat de CHECK-regels weg.
 *
 *   php scripts/schema-check.php --reference=horecapos_ref            alleen controleren
 *   php scripts/schema-check.php --reference=horecapos_ref --repair   ontbrekende CHECK-regels toevoegen
 *
 * De referentiedatabase moet bestaan, leeg zijn en bereikbaar met dezelfde gebruiker (docker/restore.sh
 * maakt en verwijdert ze). Er worden geen gegevens gelezen of gewijzigd, alleen het schema.
 *
 * Exitcodes: 0 = gelijk (eventueel na herstel), 1 = fout, 2 = verschillen die niet automatisch
 * hersteld worden (zie de lijst).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Database\Database;
use App\Core\Database\Migrator;
use App\Core\Database\SqlSplitter;

$options = array_slice($argv, 1);
$reference = null;
foreach ($options as $o) {
    if (str_starts_with($o, '--reference=')) {
        $reference = substr($o, 12);
    }
}
$repair = in_array('--repair', $options, true);
if ($reference === null || !preg_match('/^[A-Za-z0-9_]+$/', $reference)) {
    fwrite(STDERR, "Gebruik: php scripts/schema-check.php --reference=DATABASE [--repair]\n");
    exit(1);
}

$app = Bootstrap::createApplication($basePath);
$config = $app->container()->get(Config::class);
$target = $app->container()->get(Database::class)->pdo();
$targetName = (string) $target->query('SELECT DATABASE()')->fetchColumn();
if ($targetName === $reference) {
    fwrite(STDERR, "De referentie mag niet de database zelf zijn.\n");
    exit(1);
}

$c = (array) $config->get('database.mysql', []);
$dsn = !empty($c['socket'])
    ? sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', $c['socket'], $reference)
    : sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'] ?? '127.0.0.1', (int) ($c['port'] ?? 3306), $reference);
$ref = new PDO($dsn, (string) ($c['username'] ?? ''), (string) ($c['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$ref->exec("SET time_zone = '+00:00'");

$count = static fn (PDO $pdo, string $db): int => (int) $pdo->query(
    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ' . $pdo->quote($db)
)->fetchColumn();
if ($count($ref, $reference) > 0) {
    fwrite(STDERR, "De referentiedatabase $reference is niet leeg.\n");
    exit(1);
}

// 1. Referentie opbouwen met precies de migraties die in de database staan.
$applied = array_column($target->query('SELECT version FROM ' . Migrator::TABLE . ' ORDER BY version')->fetchAll(PDO::FETCH_ASSOC), 'version');
$files = Migrator::discover($basePath . '/database/migrations');
foreach ($applied as $version) {
    if (!isset($files[$version])) {
        fwrite(STDERR, "Migratie $version staat in de database maar niet in deze versie van HorecaPOS.\n");
        exit(1);
    }
    foreach (SqlSplitter::split((string) file_get_contents($files[$version])) as $statement) {
        $ref->exec($statement);
    }
}
echo 'Referentie opgebouwd: ' . count($applied) . " migraties.\n";

// 2. Vergelijken.
$schema = static function (PDO $pdo, string $db): array {
    $q = $pdo->quote($db);
    $out = ['tables' => [], 'columns' => [], 'checks' => [], 'indexes' => [], 'fks' => []];
    foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = $q AND table_type = 'BASE TABLE'", PDO::FETCH_NUM) as $r) {
        $out['tables'][$r[0]] = true;
    }
    foreach ($pdo->query("SELECT table_name, column_name, column_type, is_nullable, column_default FROM information_schema.columns WHERE table_schema = $q", PDO::FETCH_NUM) as $r) {
        $out['columns'][$r[0] . '.' . $r[1]] = $r[2] . ($r[3] === 'YES' ? ' NULL' : ' NOT NULL') . ' DEFAULT ' . ($r[4] ?? 'none');
    }
    foreach ($pdo->query("SELECT table_name, constraint_name, check_clause FROM information_schema.check_constraints WHERE constraint_schema = $q AND level = 'Table'", PDO::FETCH_NUM) as $r) {
        $out['checks'][$r[0] . '.' . $r[1]] = ['table' => $r[0], 'name' => $r[1], 'clause' => $r[2]];
    }
    foreach ($pdo->query("SELECT table_name, index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index), MIN(non_unique) FROM information_schema.statistics WHERE table_schema = $q GROUP BY table_name, index_name", PDO::FETCH_NUM) as $r) {
        $out['indexes'][$r[0] . '.' . $r[1]] = $r[2] . ($r[3] ? '' : ' UNIQUE');
    }
    foreach ($pdo->query("SELECT k.table_name, k.constraint_name, GROUP_CONCAT(k.column_name ORDER BY k.ordinal_position), k.referenced_table_name, GROUP_CONCAT(k.referenced_column_name ORDER BY k.ordinal_position), r.delete_rule, r.update_rule
        FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r ON r.constraint_schema = k.constraint_schema AND r.constraint_name = k.constraint_name AND r.table_name = k.table_name
        WHERE k.constraint_schema = $q AND k.referenced_table_name IS NOT NULL GROUP BY k.table_name, k.constraint_name", PDO::FETCH_NUM) as $r) {
        $out['fks'][$r[0] . '.' . $r[1]] = "($r[2]) -> $r[3]($r[4]) ON DELETE $r[5] ON UPDATE $r[6]";
    }

    return $out;
};

$compare = static function (array $want, array $have): array {
    $problems = [];
    foreach (array_diff_key($want['tables'], $have['tables']) as $t => $_) {
        $problems[] = "tabel ontbreekt: $t";
    }
    foreach (['columns' => 'kolom', 'indexes' => 'index', 'fks' => 'externe sleutel'] as $k => $label) {
        foreach ($want[$k] as $key => $def) {
            if (!isset($have[$k][$key])) {
                $problems[] = "$label ontbreekt: $key ($def)";
            } elseif ($have[$k][$key] !== $def) {
                $problems[] = "$label anders: $key is \"{$have[$k][$key]}\", verwacht \"$def\"";
            }
        }
        foreach (array_diff_key($have[$k], $want[$k]) as $key => $def) {
            $problems[] = "$label extra: $key ($def)";
        }
    }
    foreach ($want['checks'] as $key => $chk) {
        if (isset($have['checks'][$key]) && $have['checks'][$key]['clause'] !== $chk['clause']) {
            $problems[] = "CHECK-regel anders: $key";
        }
    }

    return $problems;
};

$want = $schema($ref, $reference);
$have = $schema($target, $targetName);
$missing = array_diff_key($want['checks'], $have['checks']);
echo 'CHECK-regels: ' . count($want['checks']) . ' verwacht, ' . count($have['checks']) . ' aanwezig, ' . count($missing) . " ontbreken.\n";

if ($missing !== [] && $repair) {
    foreach ($missing as $chk) {
        $sql = sprintf('ALTER TABLE `%s` ADD CONSTRAINT `%s` CHECK (%s)', $chk['table'], $chk['name'], $chk['clause']);
        try {
            $target->exec($sql);
        } catch (PDOException $e) {
            fwrite(STDERR, "FOUT bij {$chk['table']}.{$chk['name']}: gegevens voldoen niet aan de regel ({$e->getMessage()}).\n");
            exit(1);
        }
    }
    echo count($missing) . " CHECK-regels toegevoegd.\n";
    $have = $schema($target, $targetName);
    $missing = array_diff_key($want['checks'], $have['checks']);
}

$problems = $compare($want, $have);
foreach ($missing as $key => $_) {
    $problems[] = "CHECK-regel ontbreekt: $key";
}
if ($problems === []) {
    echo "Schema gelijk aan een verse installatie.\n";
    exit(0);
}
echo "Verschillen:\n";
foreach ($problems as $p) {
    echo "  - $p\n";
}
exit(2);
