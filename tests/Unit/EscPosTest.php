<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Printing\Cp858;
use App\Modules\Printing\EscPos;
use App\Modules\Printing\Layouts;
use App\Modules\Printing\PrintingController;
use PHPUnit\Framework\TestCase;

final class EscPosTest extends TestCase
{
    /** Tekstregels zonder stuurcodes. @return list<string> */
    private static function lines(string $bytes): array
    {
        $plain = preg_replace('/\x1B[@]|\x1Bt.|\x1Ba.|\x1BE.|\x1D!.|\x1Bd.|\x1DVB.|\x1Bp.../s', '', $bytes);

        return array_values(array_filter(explode("\n", (string) $plain), static fn (string $l): bool => $l !== ''));
    }

    private function ticket(): array
    {
        return [
            'id' => 7, 'type' => 'sale', 'number' => 12, 'title' => 'KASTICKET', 'issued_at' => '2026-11-22 18:05:00.000', 'issued_by' => 'Sarah', 'refund_of' => null,
            'header' => ['name' => 'Café De Hoek', 'legal_name' => 'Café De Hoek', 'vat_number' => 'BE0123456789', 'street' => 'Markt 1', 'postal_code' => '9000', 'city' => 'Gent'],
            'lines' => [
                ['quantity' => 2, 'product_name' => 'Pils', 'variant_name' => null, 'tax_label' => 'D', 'gross_cents' => 660, 'unit_gross_cents' => 330, 'discount_cents' => 0, 'modifiers_text' => null],
                ['quantity' => 1, 'product_name' => 'Croque monsieur met extra kaas en ham', 'variant_name' => null, 'tax_label' => 'D', 'gross_cents' => 1150, 'unit_gross_cents' => 1150, 'discount_cents' => 115, 'modifiers_text' => 'Extra kaas'],
            ],
            'gross_cents' => 1810, 'discount_cents' => 115, 'total_cents' => 1695, 'rounding_cents' => 0, 'paid_cents' => 1695, 'tip_cents' => 0, 'reason' => 'Vaste klant',
            'payments' => [['method' => 'cash', 'amount_cents' => 1695, 'tendered_cents' => 2000, 'change_cents' => 305, 'tip_cents' => 0]],
            'vat' => [['tax_label' => 'D', 'tax_rate_basis_points' => 0, 'total_cents' => 1695, 'net_cents' => 1695, 'vat_cents' => 0]],
            'disclaimer' => 'GEEN GELDIG BTW-KASTICKET — HorecaPOS is (nog) niet GKS-gecertificeerd',
        ];
    }

    public function testEncodingUsesPc858WithEuroSign(): void
    {
        self::assertSame("Caf\x82 \xD5 3,50 \"ok\" - \x9E", Cp858::encode('Café € 3,50 “ok” – ×'));
        self::assertSame("\xD5", Cp858::encode('€'));
        self::assertSame("\x82\x8A\x85\x87\x93\x81\xA4\xE1", Cp858::encode('éèàçôüñß'));
        self::assertSame('?', Cp858::encode('漢'), 'Onbekend teken');
        self::assertSame("\x1B@\x1Bt\x13", substr((new EscPos())->bytes(), 0, 5), 'Initialiseren en codetabel PC858');
    }

    public function testWrapAndRowFitTheColumns(): void
    {
        self::assertSame(['Croque monsieur', 'met extra kaas'], EscPos::wrap('Croque monsieur met extra kaas', 16));
        self::assertSame(['abcdefgh', 'ij'], EscPos::wrap('abcdefghij', 8));
        self::assertSame(['   + Pepersaus en', '   champignons'], EscPos::wrap('   + Pepersaus en champignons', 17));
        $b = (new EscPos(32))->row('Croque monsieur met extra kaas en ham D', '€ 11,50')->bytes();
        foreach (self::lines($b) as $line) {
            self::assertLessThanOrEqual(32, strlen($line), "Regel te breed: $line");
        }
        self::assertStringEndsWith("\xD5 11,50", self::lines($b)[1], 'Bedrag rechts uitgelijnd op de laatste regel');
    }

    public function testReceiptOn58mmWithoutCutterAndWithDrawer(): void
    {
        $bytes = (new Layouts(32, false))->receipt($this->ticket(), 41, false, true);
        self::assertStringStartsWith("\x1B@\x1Bt\x13\x1Bp\x00\x19\xFA", $bytes, 'Lade eerst open');
        self::assertStringEndsWith("\x1Bd\x04", $bytes, 'Geen snijder: papier doorvoeren');
        self::assertStringNotContainsString("\x1DV", $bytes);
        $lines = self::lines($bytes);
        foreach ($lines as $line) {
            self::assertLessThanOrEqual(32, strlen($line), "Regel te breed: $line");
        }
        $text = implode("\n", $lines);
        self::assertStringContainsString('KASTICKET', $text);
        self::assertStringContainsString('#12 ' . "\xFA" . ' 22/11/2026 19:05', $text, 'Lokale tijd (Brussel)');
        self::assertStringContainsString("\xD5 16,95", $text);
        self::assertStringContainsString('terug', $text);
        self::assertStringContainsString('GEEN GELDIG', $text);
        self::assertStringContainsString('Job 41', $text);
        self::assertStringNotContainsString('KOPIE', $text);
        self::assertStringContainsString('KOPIE', (new Layouts(32, true))->receipt($this->ticket(), 42, true));
        self::assertStringEndsWith("\x1DVB\x03", (new Layouts(48, true))->receipt($this->ticket(), 43, false), 'Snijder: knippen');
    }

    public function testKioskReceiptShowsPickupNumberOnTop(): void
    {
        $bytes = (new Layouts(32, true))->receipt($this->ticket() + ['pickup' => ['number' => 7, 'mode' => 'take_away']], 44, false);
        $text = implode("\n", self::lines($bytes));
        self::assertStringContainsString('# 7', $text);
        self::assertStringContainsString('MEENEMEN', $text);
        self::assertLessThan(strpos($text, 'KASTICKET'), strpos($text, '# 7'), 'Nummer boven het kasticket');
        self::assertStringNotContainsString("\x1Bp", $bytes, 'Geen lade');
        $eatIn = implode("\n", self::lines((new Layouts(48, true))->receipt($this->ticket() + ['pickup' => ['number' => 8, 'mode' => 'eat_in']], 45, false)));
        self::assertStringContainsString('TER PLAATSE', $eatIn);
        self::assertStringNotContainsString('Je bestelnummer', implode("\n", self::lines((new Layouts(32, true))->receipt($this->ticket(), 46, false))));
    }

    public function testKitchenTicketIsLargeWithModifiersAndNotes(): void
    {
        $send = ['area' => 'Keuken', 'order_number' => 3, 'table' => '12', 'order_type' => 'table', 'course' => 2, 'sent_at' => '2026-11-22 18:05:00.000', 'staff' => 'Sarah',
            'lines' => [['quantity' => 1, 'name' => 'Steak', 'modifiers' => ['Saignant', 'Pepersaus'], 'note' => 'zonder zout']]];
        $bytes = (new Layouts(32, false))->kitchen($send, 9, false);
        self::assertStringContainsString("\x1D!\x11", $bytes, 'Tafel dubbel groot');
        self::assertStringContainsString("TAFEL 12\n", $bytes);
        self::assertStringContainsString("\x1D!\x01\x1BE\x011x Steak\n", $bytes, 'Regel dubbel hoog en vet');
        self::assertStringContainsString("   + Saignant\n", $bytes);
        self::assertStringContainsString("   ! zonder zout\n", $bytes);
        self::assertStringContainsString('gang 2', $bytes);
        self::assertStringContainsString('*** KOPIE ***', (new Layouts(32, false))->kitchen($send, 10, true));
        $void = (new Layouts(32, false))->void($send + ['reason' => 'Verkeerd', 'at' => '2026-11-22 18:10:00.000'], 11);
        self::assertStringContainsString("ANNULERING\n", $void);
        self::assertStringContainsString('-1x Steak', $void);
    }

    public function testOnlyLocalPrinterAddressesAreAllowed(): void
    {
        foreach (['192.168.1.50', '192.168.1.50:9100', '10.0.0.7:80', '172.16.4.2', 'tm-p20', 'printer-bar.local', 'kassa.lan'] as $ok) {
            self::assertTrue(PrintingController::localAddress($ok), $ok);
        }
        foreach (['8.8.8.8', '8.8.8.8:9100', 'pos.omewiet.be', 'example.com', '127.0.0.1', '192.168.1.50:99999', 'http://192.168.1.50', '192.168.1.50/x', ''] as $bad) {
            self::assertFalse(PrintingController::localAddress($bad), $bad);
        }
    }
}
