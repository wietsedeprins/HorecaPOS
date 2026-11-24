<?php

declare(strict_types=1);

namespace App\Services\Mail;

/** Verstuurt niets; bewaart de berichten (lokaal en in tests). */
final class LogMailer implements Mailer
{
    /** @var list<array{to: string, subject: string, body: string}> */
    public array $sent = [];
    public bool $fail = false;

    public function send(string $to, string $subject, string $body): void
    {
        if ($this->fail) {
            throw new MailException('Testfout');
        }
        $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
    }
}
