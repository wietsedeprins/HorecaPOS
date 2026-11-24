<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Config;
use App\Core\Database\Database;
use App\Services\Security\TokenGenerator;

/**
 * Eenmalige links per e-mail (Sprint 10): wachtwoord vergeten (1 uur) en aanmelden (24 uur).
 * In de database staat alleen de SHA-256-hash van het geheim; gebruiken kan één keer.
 */
final class EmailTokens
{
    public function __construct(
        private Database $db,
        private ClockInterface $clock,
        private Config $config,
    ) {
    }

    public function create(string $purpose, string $email, ?int $userId, ?string $payload, int $ttlSeconds): string
    {
        $token = (new TokenGenerator())->token();
        $now = $this->clock->now();
        $this->db->query('INSERT INTO POS_email_tokens (purpose, token_hash, email, user_id, payload, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$purpose, hash('sha256', $token), mb_strtolower($email), $userId, $payload, SystemClock::toDb($now->modify('+' . $ttlSeconds . ' seconds')), SystemClock::toDb($now)]);

        return $token;
    }

    /** Geldig, ongebruikt en niet verlopen? Markeert als gebruikt (atomair). @return array<string, mixed>|null */
    public function consume(string $purpose, string $token): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{20,100}$/', $token)) {
            return null;
        }
        $now = SystemClock::toDb($this->clock->now());
        $row = $this->db->query('SELECT id, email, user_id, payload FROM POS_email_tokens WHERE purpose = ? AND token_hash = ? AND used_at IS NULL AND expires_at > ?',
            [$purpose, hash('sha256', $token), $now])->fetch();
        if ($row === false) {
            return null;
        }
        $done = $this->db->query('UPDATE POS_email_tokens SET used_at = ? WHERE id = ? AND used_at IS NULL', [$now, $row['id']])->rowCount();

        return $done === 1 ? $row : null;
    }

    /** Bestaat de link nog (zonder te gebruiken)? */
    public function isValid(string $purpose, string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{20,100}$/', $token) === 1 && $this->db->query(
            'SELECT 1 FROM POS_email_tokens WHERE purpose = ? AND token_hash = ? AND used_at IS NULL AND expires_at > ?',
            [$purpose, hash('sha256', $token), SystemClock::toDb($this->clock->now())],
        )->fetchColumn() !== false;
    }

    /** Volledige link naar een pagina van de app (APP_URL + basispad), of relatief zonder APP_URL. */
    public function link(string $path): string
    {
        $url = rtrim((string) $this->config->get('app.url', ''), '/');
        $base = trim((string) $this->config->get('app.base_path', ''), '/');

        return $url . ($base !== '' && !str_ends_with($url, '/' . $base) ? '/' . $base : '') . $path;
    }
}
