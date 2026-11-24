<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Core\Logging\Logger;

/**
 * Verstuurt niets (MAIL_DRIVER=log). Lokaal (APP_ENV ≠ production) komt de volledige e-mail in
 * storage/logs/mail.log, zodat je links kunt volgen; in productie alleen aan wie en het onderwerp in
 * het gewone log, want de tekst kan een eenmalige link bevatten. Tests lezen $sent.
 */
final class LogMailer implements Mailer
{
    /** @var list<array{to: string, subject: string, body: string}> */
    public array $sent = [];
    public bool $fail = false;

    public function __construct(private ?string $file = null, private ?Logger $logger = null)
    {
    }

    public function send(string $to, string $subject, string $body): void
    {
        if ($this->fail) {
            throw new MailException('Testfout');
        }
        $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
        if ($this->file !== null) {
            @file_put_contents($this->file, '=== ' . gmdate('Y-m-d H:i:s') . " UTC\nAan: $to\nOnderwerp: $subject\n\n$body\n\n", FILE_APPEND | LOCK_EX);
        } elseif ($this->logger !== null) {
            $this->logger->info('E-mail niet verstuurd (MAIL_DRIVER=log)', ['to' => $to, 'subject' => $subject]);
        }
    }
}
