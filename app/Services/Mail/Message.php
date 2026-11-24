<?php

declare(strict_types=1);

namespace App\Services\Mail;

/** Kopregels en inhoud van een e-mail in platte tekst (UTF-8, base64), zonder header-injectie. */
final class Message
{
    /** @return array{headers: array<string, string>, body: string} */
    public static function build(string $fromAddress, string $fromName, string $to, string $subject, string $body, string $now): array
    {
        if (filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\r\n]/', $fromAddress)) {
            throw new MailException($fromAddress === '' ? 'MAIL_FROM_ADDRESS ontbreekt in .env (bv. noreply@jouwdomein.be).' : 'MAIL_FROM_ADDRESS in .env is geen geldig e-mailadres.');
        }
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\r\n]/', $to)) {
            throw new MailException('Ongeldig e-mailadres van de ontvanger.');
        }
        $domain = substr((string) strrchr($fromAddress, '@'), 1);

        return [
            'headers' => [
                'Date' => $now,
                'From' => self::encode(str_replace(['"', "\r", "\n"], '', $fromName)) . ' <' . $fromAddress . '>',
                'To' => $to,
                'Subject' => self::encode(str_replace(["\r", "\n"], ' ', $subject)),
                'Message-ID' => '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
                'MIME-Version' => '1.0',
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Content-Transfer-Encoding' => 'base64',
                'Auto-Submitted' => 'auto-generated',
            ],
            'body' => rtrim(chunk_split(base64_encode(str_replace(["\r\n", "\r"], "\n", $body)), 76, "\r\n")),
        ];
    }

    public static function encode(string $text): string
    {
        return preg_match('/[^\x20-\x7E]/', $text) ? '=?UTF-8?B?' . base64_encode($text) . '?=' : $text;
    }
}
