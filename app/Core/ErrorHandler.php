<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Http\HttpException;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Logging\Logger;
use ErrorException;
use Throwable;

/**
 * Centrale foutafhandeling.
 *
 * - PHP-warnings/notices worden exceptions (fouten worden niet stil genegeerd).
 * - Elke onverwachte fout krijgt een referentiecode die zowel in de log als in de response staat.
 * - In productie (debug=false) ziet de eindgebruiker nooit stacktraces, paden of SQL.
 */
final class ErrorHandler
{
    /** @var (\Closure(Throwable, ?Request, string): void)|null Sprint 20: bewaking (ErrorMonitor) */
    private ?\Closure $reporter = null;

    public function __construct(
        private Logger $logger,
        private bool $debug = false,
    ) {
    }

    /** @param callable(Throwable, ?Request, string): void $reporter */
    public function setReporter(callable $reporter): void
    {
        $this->reporter = \Closure::fromCallable($reporter);
    }

    public function register(): void
    {
        error_reporting(E_ALL);
        ini_set('display_errors', $this->debug ? '1' : '0');
        ini_set('display_startup_errors', $this->debug ? '1' : '0');
        ini_set('log_errors', '1');

        set_error_handler(function (int $severity, string $message, string $file = '', int $line = 0): bool {
            if (!(error_reporting() & $severity)) {
                return false; // onderdrukt met @
            }
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        set_exception_handler(function (Throwable $e): void {
            $this->render($e, null)->send();
        });

        register_shutdown_function(function (): void {
            $error = error_get_last();
            if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                $this->render(new ErrorException($error['message'], 0, $error['type'], $error['file'], $error['line']), null)->send();
            }
        });
    }

    public function render(Throwable $e, ?Request $request): Response
    {
        $wantsJson = $request === null ? $this->guessJsonFromGlobals() : $request->wantsJson();

        if ($e instanceof HttpException) {
            if ($e->status() >= 500) {
                $this->logger->error('HTTP-fout', ['status' => $e->status(), 'exception' => $e]);
            }
            $fields = $e instanceof Http\ValidationException ? $e->errors() : [];
            $response = $wantsJson
                ? JsonResponse::error($e->errorCode(), $e->getMessage(), $e->status(), null, $fields)
                : Response::html($this->htmlPage($e->status(), $e->getMessage(), null), $e->status());
            foreach ($e->headers() as $name => $value) {
                $response->setHeader($name, $value);
            }

            return $response;
        }

        $reference = strtoupper(bin2hex(random_bytes(6)));
        $this->logger->error('Onverwachte fout', [
            'reference' => $reference,
            'method' => $request?->method(),
            'path' => $request?->path(),
            'exception' => $e,
        ]);
        if ($this->reporter !== null) {
            try {
                ($this->reporter)($e, $request, $reference);
            } catch (Throwable) {
                // Bewaking mag de foutpagina nooit breken.
            }
        }

        $message = 'Er is een interne fout opgetreden.';
        if ($this->debug) {
            $message .= ' [' . $e::class . '] ' . Logger::maskSecrets($e->getMessage())
                . ' in ' . $e->getFile() . ':' . $e->getLine();
        }

        return $wantsJson
            ? JsonResponse::error('internal_error', $message, 500, $reference)
            : Response::html($this->htmlPage(500, $message, $reference), 500);
    }

    private function guessJsonFromGlobals(): bool
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');

        return str_contains($uri, '/api/') || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    }

    private function htmlPage(int $status, string $message, ?string $reference): string
    {
        $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $ref = $reference !== null ? '<p>Referentie: <code>' . $esc($reference) . '</code></p>' : '';

        return '<!doctype html><html lang="nl"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Fout ' . $status . '</title></head><body style="font-family:system-ui,sans-serif;padding:2rem">'
            . '<h1>Fout ' . $status . '</h1><p>' . $esc($message) . '</p>' . $ref . '</body></html>';
    }
}
