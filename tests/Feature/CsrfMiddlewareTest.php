<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Config;
use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Session\SessionManager;
use App\Middleware\CsrfMiddleware;
use Tests\TestCase;

final class CsrfMiddlewareTest extends TestCase
{
    protected function tearDown(): void
    {
        $_SESSION = [];
        parent::tearDown();
    }

    public function testRejectsUnsafeRequestWithoutValidToken(): void
    {
        $_SESSION = [];
        $session = new SessionManager(new Config());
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
}
