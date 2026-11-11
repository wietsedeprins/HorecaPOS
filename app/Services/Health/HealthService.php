<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Core\Database\Database;
use App\Core\Logging\Logger;
use Throwable;

/**
 * Voert interne gezondheidscontroles uit en geeft uitsluitend "ok"/"fail" per controle terug.
 * Details van fouten gaan naar de log, nooit naar de client.
 */
final class HealthService
{
    public function __construct(
        private Database $database,
        private Logger $logger,
    ) {
    }

    /** @return array{healthy: bool, checks: array<string, string>} */
    public function run(): array
    {
        $checks = ['app' => 'ok', 'database' => $this->checkDatabase()];

        return [
            'healthy' => !in_array('fail', $checks, true),
            'checks' => $checks,
        ];
    }

    private function checkDatabase(): string
    {
        try {
            return $this->database->ping() ? 'ok' : 'fail';
        } catch (Throwable $e) {
            $this->logger->warning('Healthcheck: database onbereikbaar', ['exception' => $e]);

            return 'fail';
        }
    }
}
