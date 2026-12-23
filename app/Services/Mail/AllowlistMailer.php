<?php

declare(strict_types=1);

namespace App\Services\Mail;

/**
 * Testomgeving (Docker): echte e-mail alleen naar adressen of domeinen op MAIL_ALLOWLIST. Alle
 * andere berichten gaan naar het log, zodat een kopie van de productiegegevens nooit leden of
 * klanten mailt. Een ingang met "@" vooraan (of zonder "@") geldt voor een heel domein.
 */
final class AllowlistMailer implements Mailer
{
    /** @var list<string> */
    private array $allow;

    /** @param list<string> $allow */
    public function __construct(private Mailer $real, private Mailer $fallback, array $allow)
    {
        $this->allow = array_values(array_filter(array_map(
            static fn (string $a): string => strtolower(trim($a)),
            $allow,
        ), static fn (string $a): bool => $a !== ''));
    }

    public function allows(string $to): bool
    {
        $to = strtolower(trim($to));
        $at = strrpos($to, '@');
        if ($at === false) {
            return false;
        }
        $domain = substr($to, $at + 1);
        foreach ($this->allow as $entry) {
            if ($entry === $to) {
                return true;
            }
            if (!str_contains(ltrim($entry, '@'), '@') && ltrim($entry, '@') === $domain) {
                return true;
            }
        }

        return false;
    }

    public function send(string $to, string $subject, string $body): void
    {
        if ($this->allows($to)) {
            $this->real->send($to, $subject, $body);

            return;
        }
        $this->fallback->send($to, '[TESTOMGEVING, niet verstuurd] ' . $subject, $body);
    }
}
