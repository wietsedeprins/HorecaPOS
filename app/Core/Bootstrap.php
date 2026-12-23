<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Database\Database;
use App\Core\Logging\Logger;
use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Session\NativeSessionStore;
use App\Core\Session\SessionManager;
use App\Core\Session\SessionStore;
use RuntimeException;

/**
 * Bouwt de applicatie op. Gedeeld door public/index.php, CLI-scripts en tests.
 */
final class Bootstrap
{
    /**
     * @param array<string, mixed> $overrides config-sleutels in "bestand.sleutel"-notatie (voor tests)
     */
    public static function createApplication(string $basePath, array $overrides = [], bool $registerGlobalHandlers = false): Application
    {
        $basePath = rtrim($basePath, '/');
        Env::load($basePath . '/.env');

        $config = Config::fromDirectory($basePath . '/config');
        foreach ($overrides as $key => $value) {
            $config->set($key, $value);
        }

        $env = (string) $config->get('app.env', 'production');
        $debug = (bool) $config->get('app.debug', false);
        if ($env === 'production' && $debug) {
            // Faalveilig: nooit debugoutput in productie, ook niet bij een configuratiefout.
            $debug = false;
            $config->set('app.debug', false);
        }

        date_default_timezone_set((string) $config->get('app.timezone', 'Europe/Brussels'));

        $container = new Container();
        $container->instance(Config::class, $config);
        $container->instance('path.base', $basePath);

        $logger = new Logger(
            (string) $config->get('logging.path', $basePath . '/storage/logs'),
            (string) $config->get('logging.level', 'info'),
            'app',
            (int) $config->get('logging.retention_days', 30),
        );
        $container->instance(Logger::class, $logger);

        $errorHandler = new ErrorHandler($logger, $debug);
        if ($registerGlobalHandlers) {
            $errorHandler->register();
        }
        $container->instance(ErrorHandler::class, $errorHandler);
        // Sprint 20 (B): onverwachte fouten ook tellen in de databank (zonder foutboodschap).
        $errorHandler->setReporter(static function (\Throwable $e, ?\App\Core\Http\Request $request, string $reference) use ($container): void {
            $container->get(\App\Services\Monitoring\ErrorMonitor::class)->record($e, 'request', $request?->method(), $request?->path(), $reference);
        });

        $container->set(Database::class, static function (Container $c): Database {
            $connections = (array) $c->get(Config::class)->get('database', []);

            return new Database((array) ($connections['mysql'] ?? throw new RuntimeException('Databaseconfiguratie ontbreekt.')));
        });
        $container->set(ClockInterface::class, static fn (): ClockInterface => new SystemClock());
        // Tot HorecaPOS GKS 2.0-gecertificeerd is: geen fiscale module (beslissing E1).
        $container->set(\App\Modules\Fiscal\FiscalDevice::class, static fn (): \App\Modules\Fiscal\FiscalDevice => new \App\Modules\Fiscal\NoFiscalDevice());
        // Uitgaande HTTP naar de betaalaanbieder (Sprint 7); tests zetten hier een nep-transport.
        $container->set(\App\Services\Http\HttpTransport::class, static fn (): \App\Services\Http\HttpTransport => new \App\Services\Http\CurlTransport());
        // E-mail (Sprint 10): mail() van de hosting, SMTP of log (lokaal/tests).
        $container->set(\App\Services\Mail\Mailer::class, static function (Container $c) use ($basePath): \App\Services\Mail\Mailer {
            $m = (array) $c->get(Config::class)->get('mail', []);
            $from = (string) ($m['from_address'] ?? '');
            $name = (string) ($m['from_name'] ?? 'HorecaPOS');
            $clock = $c->get(ClockInterface::class);

            $mailer = match ((string) ($m['driver'] ?? 'mail')) {
                'smtp' => new \App\Services\Mail\SmtpMailer((string) $m['smtp_host'], (int) $m['smtp_port'], (string) $m['smtp_username'], (string) $m['smtp_password'], $from, $name, $clock),
                'log' => $c->get(Config::class)->get('app.env', 'production') === 'production'
                    ? new \App\Services\Mail\LogMailer(null, $c->get(\App\Core\Logging\Logger::class))
                    : new \App\Services\Mail\LogMailer($basePath . '/storage/logs/mail.log'),
                default => new \App\Services\Mail\PhpMailMailer($from, $name, $clock),
            };
            // Docker-testomgeving: alleen naar MAIL_ALLOWLIST echt versturen, de rest loggen. In
            // staging altijd (lege lijst = niets versturen), elders alleen als de lijst ingevuld is.
            $allow = (array) ($m['allowlist'] ?? []);
            if ($allow !== [] || $c->get(Config::class)->get('app.env', 'production') === 'staging') {
                $mailer = new \App\Services\Mail\AllowlistMailer($mailer, new \App\Services\Mail\LogMailer($basePath . '/storage/logs/mail.log'), $allow);
            }

            return $mailer;
        });
        $container->set(SessionStore::class, static fn (Container $c): SessionStore => new NativeSessionStore($c->get(Config::class)));
        $container->set(SessionManager::class, static fn (Container $c): SessionManager => new SessionManager(
            $c->get(SessionStore::class),
            $c->get(Config::class),
            $c->get(ClockInterface::class),
        ));
        $container->set(View::class, static fn (Container $c): View => new View($basePath . '/app/Views', $basePath . '/public', (string) $c->get(Config::class)->get('app.env', 'production')));

        $router = new Router();
        $container->instance(Router::class, $router);

        $app = new Application($container, $router, $errorHandler);
        $container->instance(Application::class, $app);
        $app->setGlobalMiddleware((array) $config->get('app.middleware', []));
        $app->loadModules($basePath . '/app/Modules', (array) $config->get('modules', []));

        return $app;
    }
}
