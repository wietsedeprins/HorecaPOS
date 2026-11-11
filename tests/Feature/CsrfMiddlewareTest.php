<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Clock\FixedClock;
use App\Core\Config;
use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Session\ArraySessionStore;
use App\Core\Session\SessionManager;
use App\Middleware\CsrfMiddleware;
use LogicException;
use Tests\TestCase;

final class CsrfMiddlewareTest extends TestCase
{
    public function testRejectsUnsafeRequestWithoutValidToken(): void
    {
        $session = new SessionManager(new ArraySessionStore(), new Config(), new FixedClock());
        $session->start(new Request('GET', '/'), true);
        $token = $session->csrfToken();
        $middleware = new CsrfMiddleware($session);
        $next = static fn (): Response => new Response('ok');

        self::assertSame('ok', $middleware->process(new Request('GET', '/x'), $next)->content());
        self::assertSame('ok', $middleware->process(new Request('POST', '/x', [], [], ['X-CSRF-Token' => $token]), $next)->content());
        self::assertSame('ok', $middleware->process(new Request('POST', '/x', [], ['_token' => $token]), $next)->content());

        try {
            $middleware->process(new Request('POST', '/x', [], ['_token' => 'fout']), $next);
            self::fail('Verwachtte 419');
        } catch (HttpException $e) {
            self::assertSame(419, $e->status());
        }
    }

    public function testReadOnlySessionRefusesWrites(): void
    {
        $session = new SessionManager(new ArraySessionStore(), new Config(), new FixedClock());
        $session->start(new Request('GET', '/'), false);

        $this->expectException(LogicException::class);
        $session->put('x', 1);
    }

    public function testIdleTimeoutInvalidatesSession(): void
    {
        $clock = new FixedClock();
        $store = new ArraySessionStore();
        $config = new Config(['session' => ['idle_timeout' => 1800, 'absolute_timeout' => 43200]]);

        $first = new SessionManager($store, $config, $clock);
        $first->start(new Request('GET', '/'), true);
        $first->put('auth.user_id', 5);

        $clock->advance(1801);
        $second = new SessionManager($store, $config, $clock);
        $second->start(new Request('GET', '/'), false);
        self::assertNull($second->get('auth.user_id'));
    }
}
