<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Core\Clock\ClockInterface;

/** PHP mail() van de hosting (one.com). Of de mail echt aankomt, hangt af van SPF/DKIM van het domein. */
final class PhpMailMailer implements Mailer
{
    public function __construct(private string $fromAddress, private string $fromName, private ClockInterface $clock)
    {
    }

    public function send(string $to, string $subject, string $body): void
    {
        $m = Message::build($this->fromAddress, $this->fromName, $to, $subject, $body, $this->clock->now()->format(DATE_RFC2822));
        $headers = $m['headers'];
        $subjectHeader = $headers['Subject'];
        unset($headers['To'], $headers['Subject']);
        if (!mail($to, $subjectHeader, $m['body'], $headers, '-f' . $this->fromAddress)) {
            throw new MailException('De server kon de e-mail niet versturen.');
        }
    }
}
