<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Http\HttpException;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Middleware\MiddlewareInterface;
use Closure;
use RuntimeException;
use Throwable;

/**
 * Applicatiekern: laadt modules (routes), voert de middleware-pipeline uit en
 * vertaalt exceptions via de ErrorHandler naar een response.
 */
final class Application
{
    /** @var list<class-string<MiddlewareInterface>> */
    private array $globalMiddleware = [];

    public function __construct(
        private Container $container,
        private Router $router,
        private ErrorHandler $errorHandler,
    ) {
    }

    public function container(): Container
    {
        return $this->container;
    }

    public function router(): Router
    {
        return $this->router;
    }

    /** @param list<class-string<MiddlewareInterface>> $middleware */
    public function setGlobalMiddleware(array $middleware): void
    {
        $this->globalMiddleware = $middleware;
    }

    /** Laadt de routes van de opgegeven modules (app/Modules/<Naam>/routes.php). */
    public function loadModules(string $modulesDirectory, array $modules): void
    {
        foreach ($modules as $module) {
            if (!preg_match('/^[A-Z][A-Za-z0-9]*$/', (string) $module)) {
                throw new RuntimeException('Ongeldige modulenaam: ' . $module);
            }
            $file = $modulesDirectory . '/' . $module . '/routes.php';
            if (!is_file($file)) {
                continue;
            }
            $register = require $file;
            if ($register instanceof Closure) {
                $register($this->router);
            }
        }
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $this->pipeline($this->globalMiddleware, $request, function (Request $request): Response {
                if ($request->bodyTooLarge()) {
                    throw new \App\Core\Http\HttpException(413, 'payload_too_large', 'De aanvraag is te groot (maximaal ' . max(1, intdiv(\App\Core\Http\Request::maxBodyBytes(), 1048576)) . ' MB).');
                }
                [$route, $params] = $this->router->match($request);
                $request = $request->withAttribute('route_params', $params);

                return $this->pipeline($route->middleware, $request, fn (Request $r): Response => $this->dispatch($route, $r, $params));
            });
        } catch (Throwable $e) {
            $response = $this->errorHandler->render($e, $request);
        }

        // HEAD: zelfde headers, geen body.
        if ($request->method() === 'HEAD') {
            $head = new Response('', $response->status(), $response->headers());
            foreach ($response->cookies() as $name => $cookie) {
                $head->setCookie($name, $cookie['value'], $cookie['options']);
            }
            $response = $head;
        }

        return $response;
    }

    /**
     * @param list<class-string> $middleware
     * @param callable(Request): Response $core
     */
    private function pipeline(array $middleware, Request $request, callable $core): Response
    {
        $next = $core;
        foreach (array_reverse($middleware) as $class) {
            $instance = $this->container->get($class);
            if (!$instance instanceof MiddlewareInterface) {
                throw new RuntimeException($class . ' implementeert MiddlewareInterface niet.');
            }
            $next = static fn (Request $r): Response => $instance->process($r, $next);
        }

        return $next($request);
    }

    /** @param array<string, string> $params */
    private function dispatch(Route $route, Request $request, array $params): Response
    {
        $handler = $route->handler;
        if (is_array($handler)) {
            [$class, $method] = $handler;
            $handler = [$this->container->get($class), $method];
        }
        if (!is_callable($handler)) {
            throw new RuntimeException('Ongeldige route-handler voor ' . $route->path);
        }

        $result = $handler($request, ...array_values($params));

        return match (true) {
            $result instanceof Response => $result,
            is_string($result) => Response::html($result),
            is_array($result) => JsonResponse::data($result),
            default => throw new HttpException(500, 'invalid_response', 'Ongeldige response van handler.'),
        };
    }
}
