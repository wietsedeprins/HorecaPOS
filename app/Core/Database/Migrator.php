<?php

declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use RuntimeException;

/**
 * Migratiesysteem op basis van genummerde .sql-bestanden.
 *
 * Waarom SQL-bestanden (en geen PHP-migraties)? Op gedeelde hosting zonder SSH moeten
 * dezelfde migraties ook via phpMyAdmin uitvoerbaar zijn. Eén bron van waarheid.
 *
 * - Versie = bestandsnaam zonder .sql, bv. "2026_11_11_000001_create_schema_migrations".
 * - Elke uitgevoerde migratie wordt geregistreerd in `POS_schema_migrations` met SHA-256-checksum.
 * - Gewijzigde, reeds uitgevoerde migraties worden gedetecteerd en blokkeren verdere uitvoering.
 * - Een named lock (GET_LOCK) voorkomt dat twee processen tegelijk migreren.
 * - Er is geen automatische rollback: MySQL/MariaDB voert DDL niet transactioneel uit.
 *   Herstel gebeurt via een nieuwe, voorwaartse migratie en een vooraf genomen back-up.
 */
final class Migrator
{
    public const TABLE = 'POS_schema_migrations';
    private const LOCK = 'horecapos_migrations';

    public function __construct(
        private PDO $pdo,
        private string $directory,
    ) {
    }

    /** @return array<string, string> versie => absoluut pad, gesorteerd */
    public function available(): array
    {
        return self::discover($this->directory);
    }

    /**
     * Zoekt migratiebestanden zonder databaseverbinding (bv. voor het phpMyAdmin-script).
     *
     * @return array<string, string> versie => absoluut pad, gesorteerd
     */
    public static function discover(string $directory): array
    {
        $files = glob(rtrim($directory, '/') . '/*.sql') ?: [];
        $result = [];
        foreach ($files as $file) {
            $version = basename($file, '.sql');
            if (!preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+$/', $version)) {
                throw new RuntimeException('Ongeldige migratienaam: ' . basename($file) . ' (verwacht: YYYY_MM_DD_NNNNNN_omschrijving.sql)');
            }
            $result[$version] = $file;
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    public function registryExists(): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([self::TABLE]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /** @return array<string, array{checksum: string, batch: int, applied_at: string}> */
    public function applied(): array
    {
        if (!$this->registryExists()) {
            return [];
        }
        $rows = $this->pdo->query('SELECT version, checksum, batch, applied_at FROM ' . self::TABLE . ' ORDER BY version')
            ->fetchAll(PDO::FETCH_ASSOC);
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['version']] = [
                'checksum' => (string) $row['checksum'],
                'batch' => (int) $row['batch'],
                'applied_at' => (string) $row['applied_at'],
            ];
        }

        return $result;
    }

    /**
     * @return list<array{version: string, status: string, batch: ?int, applied_at: ?string}>
     *         status: applied | pending | modified | missing_file
     */
    public function status(): array
    {
        $available = $this->available();
        $applied = $this->applied();
        $rows = [];

        foreach ($available as $version => $file) {
            if (!isset($applied[$version])) {
                $rows[] = ['version' => $version, 'status' => 'pending', 'batch' => null, 'applied_at' => null];
                continue;
            }
            $status = hash_equals($applied[$version]['checksum'], self::checksum($file)) ? 'applied' : 'modified';
            $rows[] = ['version' => $version, 'status' => $status, 'batch' => $applied[$version]['batch'], 'applied_at' => $applied[$version]['applied_at']];
        }
        foreach ($applied as $version => $info) {
            if (!isset($available[$version])) {
                $rows[] = ['version' => $version, 'status' => 'missing_file', 'batch' => $info['batch'], 'applied_at' => $info['applied_at']];
            }
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['version'], $b['version']));

        return $rows;
    }

    /** @return array<string, string> versie => pad */
    public function pending(): array
    {
        $applied = $this->applied();

        return array_filter($this->available(), static fn (string $v): bool => !isset($applied[$v]), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Voert alle openstaande migraties uit.
     *
     * @param callable(string $version, int $ms): void|null $onMigrated
     * @return list<string> uitgevoerde versies
     */
    public function migrate(?callable $onMigrated = null): array
    {
        $this->acquireLock();
        try {
            $this->assertIntegrity();
            $pending = $this->pending();
            if ($pending === []) {
                return [];
            }
            $batch = $this->nextBatch();
            $done = [];

            foreach ($pending as $version => $file) {
                $start = hrtime(true);
                foreach (SqlSplitter::split((string) file_get_contents($file)) as $statement) {
                    $this->pdo->exec($statement);
                }
                $ms = (int) ((hrtime(true) - $start) / 1_000_000);

                $stmt = $this->pdo->prepare(
                    'INSERT INTO ' . self::TABLE . ' (version, checksum, batch, execution_ms, applied_by) VALUES (?, ?, ?, ?, ?)'
                );
                $stmt->execute([$version, self::checksum($file), $batch, $ms, 'cli']);

                $done[] = $version;
                if ($onMigrated !== null) {
                    $onMigrated($version, $ms);
                }
            }

            return $done;
        } finally {
            $this->releaseLock();
        }
    }

    /**
     * Genereert een SQL-script voor handmatige uitvoering (bv. phpMyAdmin) inclusief registratie.
     *
     * @param array<string, string> $migrations versie => pad
     */
    public static function buildManualScript(array $migrations): string
    {
        $out = "-- HorecaPOS migratiescript voor handmatige uitvoering (phpMyAdmin)\n"
            . '-- Gegenereerd: ' . gmdate('Y-m-d H:i:s') . " UTC\n"
            . "-- Maak VOOR uitvoering een back-up (phpMyAdmin > Exporteren).\n"
            . "-- Voer het script uit in de juiste database. Stop bij de eerste fout.\n\n"
            // Tekenset en tijdzone vastleggen, ongeacht de instellingen van de client.
            . "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;\n"
            . "SET time_zone = '+00:00';\n\n";

        foreach ($migrations as $version => $file) {
            $out .= "-- ---------------------------------------------------------------\n"
                . '-- Migratie: ' . $version . "\n"
                . "-- ---------------------------------------------------------------\n";
            foreach (SqlSplitter::split((string) file_get_contents($file)) as $statement) {
                $out .= $statement . ";\n\n";
            }
            $out .= sprintf(
                "INSERT INTO %s (version, checksum, batch, execution_ms, applied_by)\n"
                . "SELECT '%s', '%s', COALESCE(MAX(batch), 0) + 1, 0, 'manual' FROM %s;\n\n",
                self::TABLE,
                $version,
                self::checksum($file),
                self::TABLE,
            );
        }

        return $out;
    }

    public static function checksum(string $file): string
    {
        // Normaliseer regeleinden zodat Windows/Unix-checkouts dezelfde checksum geven.
        return hash('sha256', str_replace("\r\n", "\n", (string) file_get_contents($file)));
    }

    private function assertIntegrity(): void
    {
        $problems = array_filter($this->status(), static fn (array $r): bool => in_array($r['status'], ['modified', 'missing_file'], true));
        if ($problems !== []) {
            $list = implode(', ', array_map(static fn (array $r): string => $r['version'] . ' (' . $r['status'] . ')', $problems));
            throw new RuntimeException('Migratie-integriteit geschonden, uitvoering gestopt: ' . $list);
        }
    }

    private function nextBatch(): int
    {
        if (!$this->registryExists()) {
            return 1;
        }

        return (int) $this->pdo->query('SELECT COALESCE(MAX(batch), 0) + 1 FROM ' . self::TABLE)->fetchColumn();
    }

    private function acquireLock(): void
    {
        $stmt = $this->pdo->prepare('SELECT GET_LOCK(?, 10)');
        $stmt->execute([self::LOCK]);
        if ((int) $stmt->fetchColumn() !== 1) {
            throw new RuntimeException('Een ander migratieproces is actief (lock niet verkregen).');
        }
    }

    private function releaseLock(): void
    {
        $stmt = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute([self::LOCK]);
    }
}
