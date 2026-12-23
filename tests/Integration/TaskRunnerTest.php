<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\Tasks\TaskRunner;

/**
 * Sprint 10: periodieke taken zonder cron (e-mailwachtrij, herinneringen, opruimen), met een slot
 * en een minimale tijd tussen twee runs.
 */
final class TaskRunnerTest extends ApiTestCase
{
    private function runner(): TaskRunner
    {
        return $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(TaskRunner::class);
    }

    public function testTasksRunOnlyWhenDueAndNotTwiceAtOnce(): void
    {
        $this->bootstrapOrganization();
        self::assertSame(['mail.flush', 'billing.reminders', 'cleanup', 'demo.reset', 'hardware', 'db.analyze', 'security.digest', 'daily.sales', 'backup', 'monitor.digest', 'kiosk'], array_keys($this->runner()->runDue()));
        self::assertSame([], $this->runner()->runDue(), 'Net gelopen');
        $this->clock->advance(121);
        self::assertSame(['mail.flush', 'backup', 'kiosk'], array_keys($this->runner()->runDue()));

        // Een slot van een andere aanvraag die nog loopt: niet nog eens starten.
        $this->clock->advance(3600);
        $this->db->query("UPDATE POS_task_runs SET locked_until = '2027-01-01 00:00:00' WHERE task IN ('billing.reminders', 'hardware', 'daily.sales', 'backup', 'monitor.digest', 'kiosk')");
        self::assertSame(['mail.flush'], array_keys($this->runner()->runDue()));
        $this->db->query("UPDATE POS_task_runs SET locked_until = '2026-01-01 00:00:00' WHERE task IN ('billing.reminders', 'hardware', 'daily.sales')");
        self::assertSame(['billing.reminders', 'hardware', 'daily.sales'], array_keys($this->runner()->runDue()), 'Verlopen slot (gecrasht): wel');
    }

    public function testRemindersAreSentOnceAndCleanupRemovesOldData(): void
    {
        $o = $this->bootstrapOrganization('VC Proef');
        // Proef eindigt over 2 dagen, nog geen abonnement.
        $this->db->query("UPDATE POS_subscriptions SET complimentary = 0, trial_ends_at = '2026-11-13 12:00:00'");
        $this->runner()->runDue();
        self::assertSame(['HorecaPOS: je proefperiode loopt bijna af'], array_column($this->mailer->sent, 'subject'));
        self::assertSame('eigenaar@example.test', $this->mailer->sent[0]['to']);
        $this->clock->advance(3601);
        $this->runner()->runDue();
        self::assertCount(1, $this->mailer->sent, 'Eén keer');

        // Proef + respijt voorbij: alleen lezen.
        $this->clock->advance(20 * 86400);
        $this->runner()->runDue();
        self::assertSame('HorecaPOS: je account staat op alleen lezen', end($this->mailer->sent)['subject']);
        self::assertContains('billing.reminder.read_only', $this->auditActions($o['org']));

        // Opgezegd: 14 dagen vóór het verwijderen een laatste waarschuwing.
        $this->db->query("UPDATE POS_subscriptions SET cancelled_at = '2026-11-01 00:00:00', delete_after = '2026-12-10 12:00:00'");
        $this->clock->advance(3601);
        $this->runner()->runDue();
        self::assertSame('HorecaPOS: je gegevens worden binnenkort verwijderd', end($this->mailer->sent)['subject']);
        self::assertStringContainsString('10/12/2026', end($this->mailer->sent)['body']);

        // Opruimen: verlopen links en oude e-mails weg; verstuurde e-mails bewaren geen tekst (eenmalige links).
        self::assertSame([''], array_unique($this->db->query("SELECT body FROM POS_mail_outbox WHERE status = 'sent'")->fetchAll(\PDO::FETCH_COLUMN)));
        $this->db->query("INSERT INTO POS_email_tokens (purpose, token_hash, email, expires_at, created_at) VALUES ('reset', REPEAT('a', 64), 'x@example.test', '2026-11-01 00:00:00', '2026-11-01 00:00:00')");
        $this->clock->advance(86400);
        $this->runner()->runDue();
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_email_tokens')->fetchColumn());
        $this->clock->advance(31 * 86400);
        $this->runner()->runDue();
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM POS_mail_outbox WHERE created_at < '2026-12-01'")->fetchColumn());
    }

    public function testFreeOrganizationsGetNoReminders(): void
    {
        $this->bootstrapOrganization();
        $this->clock->advance(400 * 86400);
        $this->runner()->runDue();
        self::assertSame([], $this->mailer->sent);
    }
}
