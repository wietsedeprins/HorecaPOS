<?php

declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

/**
 * Lazy PDO-verbinding met veilige standaardinstellingen:
 * - echte prepared statements (ATTR_EMULATE_PREPARES = false);
 * - exceptions bij fouten;
 * - utf8mb4 en een strikte sql_mode;
 * - sessietijdzone UTC (tijden worden in UTC opgeslagen, weergave in Europe/Brussels).
 *
 * De verbinding wordt pas geopend bij het eerste gebruik, zodat pagina's zonder database
 * (statische pagina's) niet afhangen van de database.
 */
final class Database
{
    private ?PDO $pdo = null;

    /** @param array<string, mixed> $config */
    public function __construct(private array $config)
    {
    }

    /** Hulpconstructor voor tests of bestaande verbindingen. */
    public static function fromPdo(PDO $pdo): self
    {
        $db = new self([]);
        $db->pdo = $pdo;

        return $db;
    }

    public function pdo(): PDO
    {
        return $this->pdo ??= $this->connect();
    }

    public function isConnected(): bool
    {
        return $this->pdo !== null;
    }

    /** @param array<int|string, mixed> $params */
    public function query(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $statement->bindValue(
                is_int($key) ? $key + 1 : (str_starts_with($key, ':') ? $key : ':' . $key),
                $value,
                match (true) {
                    is_int($value) => PDO::PARAM_INT,
                    is_bool($value) => PDO::PARAM_BOOL,
                    $value === null => PDO::PARAM_NULL,
                    default => PDO::PARAM_STR,
                },
            );
        }
        $statement->execute();

        return $statement;
    }

    /**
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    public function transaction(callable $callback, int $retries = 0): mixed
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            // Geneste aanroep: maakt deel uit van de buitenste transactie.
            return $callback($pdo);
        }
        for ($attempt = 0; ; $attempt++) {
            $pdo->beginTransaction();
            try {
                $result = $callback($pdo);
                $pdo->commit();

                return $result;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                // Stresstest: bij veel gelijktijdige kassa's kiest MariaDB soms een transactie als
                // slachtoffer van een deadlock. Die is dan volledig teruggedraaid en mag opnieuw.
                // Alleen voor callbacks die niets buiten de database doen ($retries > 0).
                if ($attempt >= $retries || !self::isRetryable($e)) {
                    throw $e;
                }
                usleep(random_int(10_000, 40_000) * ($attempt + 1));
            }
        }
    }

    /** Deadlock (1213) of wachttijd op een vergrendeling verlopen (1205). */
    public static function isRetryable(\Throwable $e): bool
    {
        return $e instanceof PDOException && in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true);
    }

    /**
     * Controleert of de database antwoordt.
     *
     * @throws DatabaseConnectionException als er geen verbinding kan worden gemaakt
     */
    public function ping(): bool
    {
        $result = $this->pdo()->query('SELECT 1');

        return $result !== false && (int) $result->fetchColumn() === 1;
    }

    private function connect(): PDO
    {
        $c = $this->config;
        $charset = (string) ($c['charset'] ?? 'utf8mb4');
        $collation = (string) ($c['collation'] ?? 'utf8mb4_unicode_ci');

        if (!empty($c['socket'])) {
            $dsn = sprintf('mysql:unix_socket=%s;dbname=%s;charset=%s', $c['socket'], $c['database'] ?? '', $charset);
        } else {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'] ?? '127.0.0.1', (int) ($c['port'] ?? 3306), $c['database'] ?? '', $charset);
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT => (int) ($c['timeout'] ?? 5),
        ];

        try {
            $pdo = new PDO($dsn, (string) ($c['username'] ?? ''), (string) ($c['password'] ?? ''), $options);
        } catch (PDOException $e) {
            // Nooit de oorspronkelijke boodschap doorgeven: die kan host/gebruiker bevatten.
            throw new DatabaseConnectionException('Databaseverbinding mislukt (SQLSTATE ' . $e->getCode() . ').', 0, $e);
        }

        $sqlMode = (string) ($c['sql_mode'] ?? 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,NO_ZERO_DATE,NO_ZERO_IN_DATE');
        // Sprint 18: één rondreis naar de (aparte) databaseserver in plaats van drie.
        $pdo->exec(sprintf("SET NAMES %s COLLATE %s, time_zone = '+00:00', SESSION sql_mode = %s", $this->ident($charset), $this->ident($collation), $pdo->quote($sqlMode)));

        return $pdo;
    }

    private function ident(string $value): string
    {
        if (!preg_match('/^[a-z0-9_]+$/i', $value)) {
            throw new RuntimeException('Ongeldige charset/collation in configuratie.');
        }

        return $value;
    }
}
