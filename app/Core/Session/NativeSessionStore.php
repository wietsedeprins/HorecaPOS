<?php

declare(strict_types=1);

namespace App\Core\Session;

use App\Core\Config;
use App\Core\Http\Request;
use RuntimeException;

/**
 * PHP-bestandssessies met veilige cookie-instellingen.
 *
 * - Read-only start via `read_and_close`: geen sessielock, zodat parallelle requests van
 *   hetzelfde toestel elkaar niet blokkeren (belangrijk met 4 PHP-processen).
 * - Zonder sessiecookie wordt bij read-only geen sessie aangemaakt.
 * - Opruimen van oude sessies via PHP's eigen garbage collection (geen cron nodig).
 */
final class NativeSessionStore implements SessionStore
{
    private bool $loaded = false;

    /** @var array<string, mixed> */
    private array $data = [];

    private bool $open = false;

    public function __construct(private Config $config)
    {
    }

    public function start(Request $request, bool $writable): void
    {
        if ($this->loaded) {
            if ($writable && !$this->open) {
                $this->reopenWritable();
            }
            return;
        }
        $this->configure($request);
        $this->loaded = true;

        $hasCookie = $request->cookie(session_name()) !== null;
        if (!$writable && !$hasCookie) {
            $this->data = [];
            return;
        }
        if (!$writable) {
            $this->sessionStart(['read_and_close' => true]);
            $this->data = $_SESSION ?? [];
            return;
        }
        $this->sessionStart();
        $this->open = true;
        $this->data = &$_SESSION;
    }

    public function reopenWritable(): void
    {
        if ($this->open) {
            return;
        }
        $this->sessionStart();
        $this->open = true;
        // Eventuele wijzigingen van een parallel request worden ingelezen.
        $this->data = &$_SESSION;
    }

    public function all(): array
    {
        return $this->data;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($this->data[$key]);
    }

    public function clear(): void
    {
        foreach (array_keys($this->data) as $key) {
            unset($this->data[$key]);
        }
    }

    public function regenerateId(): void
    {
        if ($this->open) {
            session_regenerate_id(true);
        }
    }

    public function close(): void
    {
        if ($this->open && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $this->open = false;
    }

    /** @param array<string, mixed> $options */
    private function sessionStart(array $options = []): void
    {
        if (headers_sent()) {
            throw new RuntimeException('Sessie kan niet starten: headers zijn al verzonden.');
        }
        if (!session_start($options)) {
            throw new RuntimeException('Sessie kon niet gestart worden.');
        }
    }

    private function configure(Request $request): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = (bool) $this->config->get('session.secure', true)
            && $request->isSecure((bool) $this->config->get('app.trust_proxy', false));

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        // Geen cron: PHP ruimt zelf verlopen sessiebestanden op (1 op 100 requests).
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        ini_set('session.gc_maxlifetime', (string) (int) $this->config->get('session.absolute_timeout', 43200));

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
    }
}
