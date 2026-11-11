<?php

declare(strict_types=1);

namespace App\Core\Session;

use App\Core\Config;
use App\Core\Http\Request;
use RuntimeException;

/**
 * Veilige basis voor PHP-sessies:
 * - cookies: HttpOnly, Secure (bij HTTPS), SameSite, eigen naam;
 * - strict mode (geen door de client gekozen sessie-ID's), geen sessie-ID in URL's;
 * - ID-rotatie na login (regenerate) en absolute/idle-timeouts;
 * - CSRF-token per sessie.
 *
 * Authenticatie zelf (gebruikers, PIN-login, rollen) volgt in een latere sprint.
 */
final class SessionManager
{
    private const KEY_CREATED = '_created_at';
    private const KEY_LAST = '_last_activity';
    private const KEY_CSRF = '_csrf_token';

    public function __construct(private Config $config)
    {
    }

    public function start(Request $request): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (headers_sent()) {
            throw new RuntimeException('Sessie kan niet starten: headers zijn al verzonden.');
        }

        $secure = (bool) $this->config->get('session.secure', true)
            && $request->isSecure((bool) $this->config->get('app.trust_proxy', false));

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        // session.sid_length/sid_bits_per_character bewust niet gezet: deprecated sinds PHP 8.4;
        // de standaard (128 bit entropie) volstaat.

        $savePath = (string) $this->config->get('session.save_path', '');
        if ($savePath !== '') {
            if (!is_dir($savePath)) {
                @mkdir($savePath, 0700, true);
            }
            session_save_path($savePath);
        }

        session_name((string) $this->config->get('session.name', 'horecapos_session'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => (string) $this->config->get('session.path', '/'),
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => (string) $this->config->get('session.same_site', 'Lax'),
        ]);

        session_start();
        $this->enforceTimeouts();
    }

    private function enforceTimeouts(): void
    {
        $now = time();
        $idle = (int) $this->config->get('session.idle_timeout', 1800);
        $absolute = (int) $this->config->get('session.absolute_timeout', 43200);

        $created = (int) ($_SESSION[self::KEY_CREATED] ?? $now);
        $last = (int) ($_SESSION[self::KEY_LAST] ?? $now);

        if (($now - $last) > $idle || ($now - $created) > $absolute) {
            $this->invalidate();
            session_start();
            $created = $now;
        }

        $_SESSION[self::KEY_CREATED] = $created;
        $_SESSION[self::KEY_LAST] = $now;
    }

    /** Aanroepen na elke wijziging van authenticatiestatus (login, rolwissel). */
    public function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            unset($_SESSION[self::KEY_CSRF]);
        }
    }

    public function invalidate(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $_SESSION = [];
        session_destroy();
        session_id(session_create_id() ?: '');
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public function put(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public function csrfToken(): string
    {
        if (!isset($_SESSION[self::KEY_CSRF]) || !is_string($_SESSION[self::KEY_CSRF])) {
            $_SESSION[self::KEY_CSRF] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::KEY_CSRF];
    }

    public function validateCsrfToken(string $token): bool
    {
        $expected = $_SESSION[self::KEY_CSRF] ?? null;

        return is_string($expected) && $token !== '' && hash_equals($expected, $token);
    }
}
