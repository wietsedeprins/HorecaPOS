<?php

declare(strict_types=1);

namespace App\Services\Mail;

/** Verstuurt één e-mail (platte tekst, UTF-8). Gooit MailException bij een fout. */
interface Mailer
{
    public function send(string $to, string $subject, string $body): void;
}
