<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Http\JsonResponse;
use App\Core\Http\Response;
use App\Core\View;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function testJsonResponseFormat(): void
    {
        $r = JsonResponse::data(['prijs' => 2.0, 'naam' => 'Café']);
        self::assertSame(200, $r->status());
        self::assertSame('application/json; charset=UTF-8', $r->header('content-type'));
        self::assertSame('{"data":{"prijs":2.0,"naam":"Café"}}', $r->content());

        $e = JsonResponse::error('not_found', 'Weg', 404);
        self::assertSame(['error' => ['code' => 'not_found', 'message' => 'Weg']], $e->decoded());
    }

    public function testHeaderInjectionIsStripped(): void
    {
        $r = new Response('x');
        $r->setHeader('X-Test', "a\r\nSet-Cookie: evil=1");
        self::assertSame('aSet-Cookie: evil=1', $r->header('x-test'));
    }

    public function testViewEscaping(): void
    {
        self::assertSame('&lt;script&gt;&quot;&#039;', View::escape('<script>"\''));
    }
}
