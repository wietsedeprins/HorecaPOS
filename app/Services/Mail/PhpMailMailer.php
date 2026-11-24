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
        // Eerst met het afzenderadres als envelop (-f, beter tegen spam); sommige hostings weigeren die
        // extra parameter: dan nog eens zonder.
        if (mail($to, $subjectHeader, $m['body'], $headers, '-f' . $this->fromAddress)) {
            return;
        }
        if (!mail($to, $subjectHeader, $m['body'], $headers)) {
            throw new MailException('De server weigert e-mail via mail(). Kijk of je hostingpakket e-mail toelaat, of gebruik SMTP (MAIL_DRIVER=smtp).');
        }
    }
}
