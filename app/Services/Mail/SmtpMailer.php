<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Core\Clock\ClockInterface;

/**
 * Eenvoudige SMTP-client: poort 465 (SSL) of 587 (STARTTLS, verplicht), AUTH LOGIN, één ontvanger.
 * Het certificaat van de server wordt altijd gecontroleerd.
 */
final class SmtpMailer implements Mailer
{
    /** @var resource|null */
    private $socket = null;

    public function __construct(
        private string $host,
        private int $port,
        private string $username,
        private string $password,
        private string $fromAddress,
        private string $fromName,
        private ClockInterface $clock,
        private int $timeout = 10,
    ) {
    }

    public function send(string $to, string $subject, string $body): void
    {
        $m = Message::build($this->fromAddress, $this->fromName, $to, $subject, $body, $this->clock->now()->format(DATE_RFC2822));
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $this->host]]);
        $remote = ($this->port === 465 ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port;
        $socket = @stream_socket_client($remote, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new MailException('Geen verbinding met de mailserver.');
        }
        $this->socket = $socket;
        stream_set_timeout($socket, $this->timeout);
        try {
            $this->expect(220);
            $this->command('EHLO ' . gethostname(), 250);
            if ($this->port !== 465) {
                $this->command('STARTTLS', 220);
                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    throw new MailException('Kon geen beveiligde verbinding opzetten met de mailserver.');
                }
                $this->command('EHLO ' . gethostname(), 250);
            }
            if ($this->username !== '') {
                $this->command('AUTH LOGIN', 334);
                $this->command(base64_encode($this->username), 334);
                $this->command(base64_encode($this->password), 235, 'De mailserver weigert de gebruikersnaam of het wachtwoord.');
            }
            $this->command('MAIL FROM:<' . $this->fromAddress . '>', 250);
            $this->command('RCPT TO:<' . $to . '>', [250, 251]);
            $this->command('DATA', 354);
            $data = '';
            foreach ($m['headers'] as $k => $v) {
                $data .= $k . ': ' . $v . "\r\n";
            }
            $this->command($data . "\r\n" . $m['body'] . "\r\n.", 250);
            $this->command('QUIT', 221);
        } finally {
            fclose($socket);
            $this->socket = null;
        }
    }

    /** @param int|list<int> $expected */
    private function command(string $line, int|array $expected, ?string $error = null): void
    {
        fwrite($this->socket, $line . "\r\n");
        $this->expect($expected, $error);
    }

    /** @param int|list<int> $expected */
    private function expect(int|array $expected, ?string $error = null): void
    {
        $response = '';
        while (($line = fgets($this->socket, 515)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        $code = (int) substr($response, 0, 3);
        if (!in_array($code, (array) $expected, true)) {
            throw new MailException($error ?? 'De mailserver weigert het bericht (' . ($code ?: 'geen antwoord') . ').');
        }
    }
}
