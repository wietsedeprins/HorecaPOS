<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Http\Request;
use App\Core\Router;
use RuntimeException;
use Tests\TestCase;

final class HttpKernelTest extends TestCase
{
    public function testHomePageRendersWithSecurityHeaders(): void
    {
        $response = $this->request($this->createApp(), 'GET', '/');

        self::assertSame(200, $response->status());
        self::assertStringContainsString('<meta name="viewport"', $response->content());
        self::assertStringContainsString('Welkom bij HorecaPOS', $response->content());
        self::assertMatchesRegularExpression('#/assets/css/app\.css\?v=\d+#', $response->content(), 'Asset-URL met versie (cache-busting na updates)');
        self::assertSame('nosniff', $response->header('x-content-type-options'));
        self::assertSame('DENY', $response->header('x-frame-options'));
        self::assertStringContainsString("frame-ancestors 'none'", (string) $response->header('content-security-policy'));
        self::assertNull($response->header('strict-transport-security'), 'HSTS enkel via HTTPS');
    }

    public function testHstsOnlyOverHttps(): void
    {
        $app = $this->createApp();
        $response = $app->handle(new Request('GET', '/', [], [], [], [], ['HTTPS' => 'on']));
        self::assertSame('max-age=31536000', $response->header('strict-transport-security'));
    }

    public function testApi404IsJson(): void
    {
        $response = $this->request($this->createApp(), 'GET', '/api/v1/bestaat-niet');

        self::assertSame(404, $response->status());
        self::assertSame(['error' => ['code' => 'not_found', 'message' => 'De gevraagde resource bestaat niet.']], json_decode($response->content(), true));
    }

    public function testWeb404IsHtml(): void
    {
        $response = $this->request($this->createApp(), 'GET', '/bestaat-niet');

        self::assertSame(404, $response->status());
        self::assertStringStartsWith('text/html', (string) $response->header('content-type'));
    }

    public function testMethodNotAllowed(): void
    {
        $response = $this->request($this->createApp(), 'POST', '/api/health');

        self::assertSame(405, $response->status());
        self::assertSame('GET, HEAD', $response->header('allow'));
        self::assertSame('method_not_allowed', json_decode($response->content(), true)['error']['code']);
    }

    public function testUnexpectedErrorsAreHiddenInProductionButLogged(): void
    {
        $app = $this->createApp(['app.env' => 'production', 'app.debug' => true]); // debug moet geforceerd uit
        $app->container()->get(Router::class)->get('/api/boom', static function (): never {
            throw new RuntimeException('Interne details: /var/www/secret.php password=hunter2');
        });

        $response = $this->request($app, 'GET', '/api/boom');
        $body = json_decode($response->content(), true);

        self::assertSame(500, $response->status());
        self::assertSame('internal_error', $body['error']['code']);
        self::assertSame('Er is een interne fout opgetreden.', $body['error']['message']);
        self::assertMatchesRegularExpression('/^[A-F0-9]{12}$/', $body['error']['reference']);
        self::assertStringNotContainsString('secret.php', $response->content());
        self::assertStringNotContainsString('hunter2', $response->content());

        $log = $this->logContents();
        self::assertStringContainsString($body['error']['reference'], $log);
        self::assertStringContainsString('secret.php', $log);
        self::assertStringNotContainsString('hunter2', $log, 'Wachtwoord moet ook in de log gemaskeerd zijn');
    }

    public function testDebugModeShowsDetailsOutsideProduction(): void
    {
        $app = $this->createApp(['app.env' => 'local', 'app.debug' => true]);
        $app->container()->get(Router::class)->get('/api/boom', static function (): never {
            throw new RuntimeException('zichtbaar in debug');
        });

        $response = $this->request($app, 'GET', '/api/boom');
        self::assertStringContainsString('zichtbaar in debug', $response->content());
    }

    public function testBasePathIsStrippedFromRequestPath(): void
    {
        $backup = $_SERVER;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/kassa/api/health?x=1';
        try {
            $request = Request::fromGlobals('/kassa');
            self::assertSame('/api/health', $request->path());
            self::assertTrue($request->isApi());
        } finally {
            $_SERVER = $backup;
        }
    }
}
