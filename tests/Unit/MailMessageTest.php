<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Mail\MailException;
use App\Services\Mail\Message;
use PHPUnit\Framework\TestCase;

/** Duidelijke fouten bij een ontbrekend of ongeldig afzenderadres (Sprint 12b). */
final class MailMessageTest extends TestCase
{
    public function testMissingFromAddressSaysWhatToFix(): void
    {
        try {
            Message::build('', 'HorecaPOS', 'an@example.test', 'Test', 'x', 'now');
            self::fail('Geen fout');
        } catch (MailException $e) {
            self::assertStringContainsString('MAIL_FROM_ADDRESS ontbreekt', $e->getMessage());
        }
        try {
            Message::build('geen-adres', 'HorecaPOS', 'an@example.test', 'Test', 'x', 'now');
            self::fail('Geen fout');
        } catch (MailException $e) {
            self::assertStringContainsString('geen geldig e-mailadres', $e->getMessage());
        }
        $m = Message::build('noreply@example.test', 'HorecaPOS', 'an@example.test', "Onderwerp\r\nBcc: x@example.test", 'x', 'now');
        self::assertStringNotContainsString("\n", $m['headers']['Subject'], 'Geen header-injectie');
    }
}
