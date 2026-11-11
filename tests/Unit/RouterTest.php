<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private function handler(): \Closure
    {
        return static fn () => 'ok';
    }

    public function testMatchesStaticAndParameterRoutes(): void
    {
        $router = new Router();
        $router->get('/', $this->handler());
        $router->get('/tables/{id:\d+}', $this->handler());
        $router->post('/orders/{order}/lines', $this->handler());

        [$route] = $router->match(new Request('GET', '/'));
        self::assertSame('/', $route->path);

        [, $params] = $router->match(new Request('GET', '/tables/12'));
        self::assertSame(['id' => '12'], $params);

        [, $params] = $router->match(new Request('POST', '/orders/abc-1/lines/'));
        self::assertSame(['order' => 'abc-1'], $params);
    }

    public function testHeadIsAllowedForGetRoutes(): void
    {
        $router = new Router();
        $router->get('/x', $this->handler());

        [$route] = $router->match(new Request('HEAD', '/x'));
        self::assertSame('/x', $route->path);
    }

    public function testReturns404ForUnknownPathAndConstraintMismatch(): void
    {
        $router = new Router();
        $router->get('/tables/{id:\d+}', $this->handler());

        foreach (['/nope', '/tables/abc'] as $path) {
            try {
                $router->match(new Request('GET', $path));
                self::fail('Verwachtte 404 voor ' . $path);
            } catch (HttpException $e) {
                self::assertSame(404, $e->status());
            }
        }
    }

    public function testReturns405WithAllowHeader(): void
    {
        $router = new Router();
        $router->get('/items', $this->handler());
        $router->post('/items', $this->handler());

        try {
            $router->match(new Request('DELETE', '/items'));
            self::fail('Verwachtte 405');
        } catch (HttpException $e) {
            self::assertSame(405, $e->status());
            self::assertSame('GET, HEAD, POST', $e->headers()['Allow']);
        }
    }

    public function testGroupsApplyPrefixAndMiddleware(): void
    {
        $router = new Router();
        $router->group('/api/v1', ['MwA'], function (Router $r): void {
            $r->get('/products', $this->handler(), ['MwB']);
        });

        [$route] = $router->match(new Request('GET', '/api/v1/products'));
        self::assertSame('/api/v1/products', $route->path);
        self::assertSame(['MwA', 'MwB'], $route->middleware);
    }

    public function testStaticSegmentsAreEscaped(): void
    {
        $router = new Router();
        $router->get('/file.json', $this->handler());

        $this->expectException(HttpException::class);
        $router->match(new Request('GET', '/fileXjson'));
    }
}
