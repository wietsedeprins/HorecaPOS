<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Logging\Logger;

/**
 * Wachtrij voor e-mail (Sprint 10). Een bericht wordt bewaard en meteen een poging gedaan; mislukt dat,
 * dan probeert de achtergrondtaak het later opnieuw (max. 5 pogingen). Geen cron nodig.
 */
final class MailQueue
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private Database $db,
        private Mailer $mailer,
        private ClockInterface $clock,
        private Logger $logger,
    ) {
    }

    public function enqueue(?int $org, string $to, string $subject, string $body, bool $sendNow = true): int
    {
        $this->db->query('INSERT INTO POS_mail_outbox (organization_id, to_email, subject, body, created_at) VALUES (?, ?, ?, ?, ?)',
            [$org, $to, mb_substr($subject, 0, 200), $body, SystemClock::toDb($this->clock->now())]);
        $id = (int) $this->db->pdo()->lastInsertId();
        if ($sendNow) {
            $this->sendOne($id);
        }

        return $id;
    }

    /** Verstuurt wat nog in de wachtrij staat. @return int aantal verstuurd */
    public function flush(int $max = 10): int
    {
        $sent = 0;
        foreach ($this->db->query("SELECT id FROM POS_mail_outbox WHERE status = 'queued' ORDER BY id LIMIT " . max(1, min($max, 50)))->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $sent += $this->sendOne((int) $id) ? 1 : 0;
        }

        return $sent;
    }

    private function sendOne(int $id): bool
    {
        $m = $this->db->query("SELECT id, to_email, subject, body, attempts FROM POS_mail_outbox WHERE id = ? AND status = 'queued'", [$id])->fetch();
        if ($m === false) {
            return false;
        }
        try {
            $this->mailer->send((string) $m['to_email'], (string) $m['subject'], (string) $m['body']);
            $this->db->query("UPDATE POS_mail_outbox SET status = 'sent', sent_at = ?, attempts = attempts + 1, body = '' WHERE id = ?", [SystemClock::toDb($this->clock->now()), $id]);

            return true;
        } catch (MailException $e) {
            $attempts = (int) $m['attempts'] + 1;
            $this->db->query('UPDATE POS_mail_outbox SET attempts = ?, last_error = ?, status = ? WHERE id = ?',
                [$attempts, mb_substr($e->getMessage(), 0, 200), $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'queued', $id]);
            $this->logger->warning('E-mail niet verstuurd', ['outbox_id' => $id, 'attempt' => $attempts]);

            return false;
        }
    }
}
