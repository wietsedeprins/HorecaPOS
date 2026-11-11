<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use Closure;

/**
 * Eenvoudige router met padparameters ({id}) en route-specifieke middleware.
 *
 * Handlers zijn een Closure of [ControllerClass::class, 'methode'].
 */
final class Router
{
    /** @var list<Route> */
    private array $routes = [];

    /** @var list<string> */
    private array $groupPrefix = [];

    /** @var list<list<class-string>> */
    private array $groupMiddleware = [];

    /** @param list<class-string> $middleware */
    public function get(string $path, Closure|array $handler, array $middleware = []): Route
    {
        return $this->add(['GET', 'HEAD'], $path, $handler, $middleware);
    }

    /** @param list<class-string> $middleware */
    public function post(string $path, Closure|array $handler, array $middleware = []): Route
    {
        return $this->add(['POST'], $path, $handler, $middleware);
    }

    /** @param list<class-string> $middleware */
    public function put(string $path, Closure|array $handler, array $middleware = []): Route
    {
        return $this->add(['PUT'], $path, $handler, $middleware);
    }

    /** @param list<class-string> $middleware */
    public function patch(string $path, Closure|array $handler, array $middleware = []): Route
    {
        return $this->add(['PATCH'], $path, $handler, $middleware);
    }

    /** @param list<class-string> $middleware */
    public function delete(string $path, Closure|array $handler, array $middleware = []): Route
    {
        return $this->add(['DELETE'], $path, $handler, $middleware);
    }

    /**
     * @param list<class-string>     $middleware
     * @param Closure(Router): void  $routes
     */
    public function group(string $prefix, array $middleware, Closure $routes): void
    {
        $this->groupPrefix[] = '/' . trim($prefix, '/');
        $this->groupMiddleware[] = $middleware;
        try {
            $routes($this);
        } finally {
            array_pop($this->groupPrefix);
            array_pop($this->groupMiddleware);
        }
    }

    /**
     * @param list<string>       $methods
     * @param list<class-string> $middleware
     */
    public function add(array $methods, string $path, Closure|array $handler, array $middleware = []): Route
    {
        $fullPath = Http\Request::normalizePath(implode('', $this->groupPrefix) . '/' . trim($path, '/'));
        $allMiddleware = array_merge(...$this->groupMiddleware, ...[$middleware]);

        $route = new Route(array_map('strtoupper', $methods), $fullPath, $handler, array_values($allMiddleware));
        $this->routes[] = $route;

        return $route;
    }

    /**
     * @return array{0: Route, 1: array<string, string>}
     * @throws HttpException bij 404 of 405
     */
    public function match(Request $request): array
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            $params = $route->matches($request->path());
            if ($params === null) {
                continue;
            }
            if (in_array($request->method(), $route->methods, true)) {
                return [$route, $params];
            }
            array_push($allowed, ...$route->methods);
        }

        if ($allowed !== []) {
            throw HttpException::methodNotAllowed(array_values(array_unique($allowed)));
        }

        throw HttpException::notFound();
    }

    /** @return list<Route> */
    public function routes(): array
    {
        return $this->routes;
    }
}
