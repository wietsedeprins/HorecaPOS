<?php

declare(strict_types=1);

namespace App\Core\Session;

use App\Core\Clock\ClockInterface;
use App\Core\Config;
use App\Core\Http\Request;
use LogicException;

/**
 * Sessiebeheer bovenop een SessionStore:
 * - read-only by default; schrijven vereist een "writable" start (StartWritableSessionMiddleware);
 * - idle- en absolute time-out;
 * - CSRF-token per sessie;
 * - ID-regeneratie bij wijziging van authenticatiestatus.
 */
final class SessionManager
{
    private const KEY_CREATED = '_created_at';
    private const KEY_LAST = '_last_activity';
    private const KEY_CSRF = '_csrf_token';
    /** Laatste activiteit wordt maximaal één keer per minuut weggeschreven. */
    private const TOUCH_INTERVAL = 60;

    private bool $started = false;
    private bool $writable = false;

    public function __construct(
        private SessionStore $store,
        private Config $config,
        private ClockInterface $clock,
    ) {
    }

    public function start(Request $request, bool $writable = false): void
    {
        if ($this->started) {
            if ($writable && !$this->writable) {
                $this->store->reopenWritable();
                $this->writable = true;
            }
            return;
        }
        $this->store->start($request, $writable);
        $this->started = true;
        $this->writable = $writable;
        $this->enforceTimeouts();
    }

    public function isWritable(): bool
    {
        return $this->writable;
    }

    public function close(): void
    {
        if ($this->started) {
            $this->store->close();
        }
        $this->writable = false;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->store->all()[$key] ?? $default;
    }

    public function put(string $key, mixed $value): void
    {
        $this->assertWritable();
        $this->store->set($key, $value);
    }

    public function forget(string $key): void
    {
        $this->assertWritable();
        $this->store->remove($key);
    }

    /** Na login, logout of rolwissel: nieuwe sessie-ID, CSRF-token vernieuwd. */
    public function regenerate(): void
    {
        $this->assertWritable();
        $this->store->regenerateId();
        $this->store->remove(self::KEY_CSRF);
    }

    /** Wist alle sessiegegevens en geeft een nieuwe ID. */
    public function invalidate(): void
    {
        $this->assertWritable();
        $this->store->clear();
        $this->store->regenerateId();
        $now = $this->clock->now()->getTimestamp();
        $this->store->set(self::KEY_CREATED, $now);
        $this->store->set(self::KEY_LAST, $now);
    }

    public function csrfToken(): string
    {
        $token = $this->get(self::KEY_CSRF);
        if (is_string($token) && $token !== '') {
            return $token;
        }
        $this->assertWritable();
        $token = bin2hex(random_bytes(32));
        $this->store->set(self::KEY_CSRF, $token);

        return $token;
    }

    public function validateCsrfToken(string $token): bool
    {
        $expected = $this->get(self::KEY_CSRF);

        return is_string($expected) && $expected !== '' && $token !== '' && hash_equals($expected, $token);
    }

    /**
     * Sessietijden voor het scherm (verlopen sessie meteen tonen): hoe lang zonder activiteit, en
     * binnen hoeveel seconden de sessie hoe dan ook afloopt. Relatief, dus los van de klok van het toestel.
     *
     * @return array{idle_seconds: int, expires_in: int}
     */
    public function timeouts(): array
    {
        $now = $this->clock->now()->getTimestamp();
        $created = (int) ($this->store->all()[self::KEY_CREATED] ?? $now);

        return [
            'idle_seconds' => (int) $this->config->get('session.idle_timeout', 1800),
            'expires_in' => max(0, $created + (int) $this->config->get('session.absolute_timeout', 43200) - $now),
        ];
    }

    private function enforceTimeouts(): void
    {
        $data = $this->store->all();
        if ($data === [] && !$this->writable) {
            return; // geen sessie: niets te doen
        }
        $now = $this->clock->now()->getTimestamp();
        $idle = (int) $this->config->get('session.idle_timeout', 1800);
        $absolute = (int) $this->config->get('session.absolute_timeout', 43200);
        $created = (int) ($data[self::KEY_CREATED] ?? $now);
        $last = (int) ($data[self::KEY_LAST] ?? $now);

        $expired = ($now - $last) > $idle || ($now - $created) > $absolute;
        $needsTouch = !isset($data[self::KEY_CREATED]) || ($now - $last) >= self::TOUCH_INTERVAL;
        if (!$expired && !$needsTouch && !$this->writable) {
            return;
        }

        $wasWritable = $this->writable;
        if (!$wasWritable) {
            $this->store->reopenWritable();
            $this->writable = true;
        }
        if ($expired) {
            $this->invalidate();
        } else {
            if (!isset($data[self::KEY_CREATED])) {
                $this->store->set(self::KEY_CREATED, $now);
            }
            $this->store->set(self::KEY_LAST, $now);
        }
        if (!$wasWritable) {
            $this->store->close();
            $this->writable = false;
        }
    }

    private function assertWritable(): void
    {
        if (!$this->started || !$this->writable) {
            throw new LogicException('Sessie is niet schrijfbaar; gebruik StartWritableSessionMiddleware op deze route.');
        }
    }
}
