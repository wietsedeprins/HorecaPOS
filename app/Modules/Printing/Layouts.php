<?php

declare(strict_types=1);

namespace App\Modules\Printing;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Opmaak van keukenbonnen, annuleringen, kastickets, rapporten en testbonnen (F13: tekstkop).
 */
final class Layouts
{
    private const METHODS = ['cash' => 'Cash', 'card' => 'Kaart', 'voucher' => 'Bon', 'other' => 'Overige', 'tokens' => 'Drankkaart'];

    public function __construct(private int $columns, private bool $cutter, private string $timezone = 'Europe/Brussels')
    {
    }

    /** @param array<string, mixed> $s verzending: area, order_number, table, order_type, course, sent_at, staff, lines */
    public function kitchen(array $s, int $jobId, bool $copy): string
    {
        $p = new EscPos($this->columns);
        if ($copy) {
            $p->align('center')->bold()->text('*** KOPIE ***')->bold(false);
        }
        $p->align('center')->size(2, 2)->bold()->text($this->where($s))->size()->bold(false);
        $p->text('#' . $s['order_number'] . ' · ' . $this->time($s['sent_at']) . ($s['course'] ? ' · gang ' . $s['course'] : ''));
        $p->text(strtoupper((string) ($s['area'] ?? 'Bestelling')));
        $p->align('left')->rule('=');
        foreach ($s['lines'] as $l) {
            $p->size(1, 2)->bold()->text($l['quantity'] . 'x ' . $l['name'])->bold(false)->size();
            foreach ($l['modifiers'] as $m) {
                $p->text('   + ' . $m);
            }
            if ($l['note'] !== null && $l['note'] !== '') {
                $p->bold()->text('   ! ' . $l['note'])->bold(false);
            }
        }
        $p->rule('=');
        if (!empty($s['staff'])) {
            $p->text('Bediend door ' . $s['staff']);
        }

        return $p->text('Job ' . $jobId)->finish($this->cutter)->bytes();
    }

    /** @param array<string, mixed> $s zoals kitchen(), met reason en de geannuleerde regels */
    public function void(array $s, int $jobId): string
    {
        $p = new EscPos($this->columns);
        $p->align('center')->size(2, 2)->bold()->text('ANNULERING')->text($this->where($s))->size()->bold(false);
        $p->text('#' . $s['order_number'] . ' · ' . $this->time($s['at']));
        $p->align('left')->rule('=');
        foreach ($s['lines'] as $l) {
            $p->size(1, 2)->bold()->text('-' . $l['quantity'] . 'x ' . $l['name'])->bold(false)->size();
        }
        $p->rule('=')->text('Reden: ' . $s['reason']);
        if (!empty($s['staff'])) {
            $p->text('Door ' . $s['staff']);
        }

        return $p->text('Job ' . $jobId)->finish($this->cutter)->bytes();
    }

    /** @param array<string, mixed> $t ticket zoals TicketView::build() */
    public function receipt(array $t, int $jobId, bool $copy, bool $kickDrawer = false): string
    {
        $p = new EscPos($this->columns);
        if ($kickDrawer) {
            $p->drawer();
        }
        $h = $t['header'];
        $p->align('center');
        if ($copy) {
            $p->bold()->text('*** KOPIE ***')->bold(false);
        }
        if (isset($t['pickup'])) {
            // Sprint 25: klantenbon van de kiosk, met het afhaalnummer bovenaan (groot).
            $p->text('Je bestelnummer')->size(2, 2)->bold()->text('# ' . $t['pickup']['number'])->bold(false)->size();
            $p->bold()->text($t['pickup']['mode'] === 'take_away' ? 'MEENEMEN' : 'TER PLAATSE')->bold(false)->text('Wacht tot je nummer wordt afgeroepen.')->rule('=');
        }
        $p->size(2, 2)->bold()->text((string) $h['name'])->size()->bold(false);
        foreach ([$h['legal_name'] !== $h['name'] ? $h['legal_name'] : null, $h['street'], trim(($h['postal_code'] ?? '') . ' ' . ($h['city'] ?? '')), $h['vat_number'] ? 'Btw ' . $h['vat_number'] : null] as $line) {
            if ($line !== null && $line !== '') {
                $p->text((string) $line);
            }
        }
        $p->feed(1)->bold()->text((string) $t['title'])->bold(false);
        $p->text('#' . $t['number'] . ' · ' . $this->time($t['issued_at'], 'd/m/Y H:i'));
        if ($t['refund_of'] !== null) {
            $p->text('Terugbetaling van ticket #' . $t['refund_of']['number']);
        }
        if ($t['issued_by']) {
            $p->text('Bediend door ' . $t['issued_by']);
        }
        if (($t['member_number'] ?? null) !== null) {
            $p->text('Lid nr ' . $t['member_number']);
        }
        $p->align('left')->rule();
        foreach ($t['lines'] as $l) {
            $p->row($l['quantity'] . 'x ' . trim($l['product_name'] . ' ' . ($l['variant_name'] ?? '')) . rtrim(' ' . $l['tax_label']), self::euro($l['gross_cents']));
            if ($l['modifiers_text']) {
                $p->text('  ' . $l['modifiers_text']);
            }
            if ($l['quantity'] > 1) {
                $p->text('  à ' . self::euro($l['unit_gross_cents']));
            }
            if ($l['discount_cents']) {
                $p->row('  korting', '-' . self::euro($l['discount_cents']));
            }
        }
        $p->rule();
        if ($t['discount_cents']) {
            $p->row('Subtotaal', self::euro($t['gross_cents']))->row('Korting', '-' . self::euro($t['discount_cents']));
        }
        $p->bold()->size(1, 2)->row('TOTAAL', self::euro($t['total_cents']))->size()->bold(false);
        if ($t['rounding_cents']) {
            $p->row('Afronding cash', self::euro($t['rounding_cents']))->bold()->row('Te betalen', self::euro($t['paid_cents']))->bold(false);
        }
        foreach ($t['payments'] as $pay) {
            $p->row((($pay['from_balance'] ?? false) ? 'Saldo lid' : (self::METHODS[$pay['method']] ?? $pay['method'])) . (isset($pay['tokens']) ? ' (' . $pay['tokens'] . ' vakjes)' : ''), self::euro($pay['amount_cents']));
            if ($pay['method'] === 'cash' && $pay['tendered_cents'] !== null) {
                $p->row('  gegeven', self::euro($pay['tendered_cents']))->row('  terug', self::euro((int) $pay['change_cents']));
            }
            if ($pay['tip_cents']) {
                $p->row('  fooi', self::euro($pay['tip_cents']));
            }
        }
        if ($t['reason']) {
            $p->text('Reden: ' . $t['reason']);
        }
        if ($t['vat']) {
            $p->rule();
            foreach ($t['vat'] as $v) {
                $p->row('Btw ' . $v['tax_label'] . ' ' . self::rate($v['tax_rate_basis_points']) . ' excl. ' . self::plain($v['net_cents']), self::plain($v['vat_cents']));
            }
        }
        if ($t['disclaimer']) {
            $p->rule()->align('center')->bold()->text((string) $t['disclaimer'])->bold(false);
        }
        $p->align('center')->feed(1)->text('Bedankt en tot ziens!')->text('Job ' . $jobId);

        return $p->finish($this->cutter)->bytes();
    }

    /** @param array<string, mixed> $r X- of Z-rapport zoals ReportService */
    public function report(array $r, int $jobId): string
    {
        $p = new EscPos($this->columns);
        $p->align('center')->bold()->size(1, 2)->text($r['kind'] === 'Z' ? 'Z-RAPPORT #' . $r['number'] : 'X-RAPPORT')->size()->bold(false);
        $p->text('Bedrijfsdag ' . $r['business_date'])->text($this->time($r['generated_at'], 'd/m/Y H:i'));
        $p->align('left')->rule();
        $p->row('Verkoop bruto', self::euro($r['sales']['gross_cents']))
            ->row('Kortingen', '-' . self::euro($r['sales']['discount_cents']))
            ->row('Terugbetalingen', '-' . self::euro($r['refunds']['total_cents']))
            ->bold()->row('NETTO OMZET', self::euro($r['net_total_cents']))->bold(false)
            ->row('Afronding cash', self::euro($r['rounding_cents']))
            ->row('Fooien', self::euro($r['tips_cents']));
        if (!empty($r['prepaid_cents'])) {
            $p->row('Voorverkoop drankkaart', self::euro($r['prepaid_cents']));
        }
        if (!empty($r['deposits'])) {
            $p->row('Waarborg ontvangen', self::euro($r['deposits']['received_cents']))
                ->row('Waarborg terug (' . $r['deposits']['returned_count'] . ')', '-' . self::euro($r['deposits']['returned_cents']));
        }
        $p->rule();
        foreach (empty($r['vat_exempt']) ? $r['vat'] : [] as $v) {
            $p->row('Btw ' . $v['tax_label'] . ' ' . self::rate($v['tax_rate_basis_points']), self::euro($v['vat_cents']));
        }
        foreach ($r['payments'] as $pay) {
            $p->row((self::METHODS[$pay['method']] ?? $pay['method']) . ' (' . (isset($pay['tokens']) ? $pay['tokens'] . ' vakjes' : $pay['count']) . ')', self::euro($pay['amount_cents']));
        }
        $p->rule();
        $t = $r['tickets'];
        $p->row('Verkooptickets', (string) $t['sale']['count'])->row('Terugbetalingen', (string) $t['refund']['count'])
            ->row('Annuleringen', $r['voids']['count'] . ' / ' . self::euro($r['voids']['amount_cents']));
        foreach ($r['drawers'] as $d) {
            $p->row('Lade ' . $d['device'] . ' verschil', self::euro($d['difference_cents']));
        }

        return $p->align('center')->text('Journaal ' . $r['from_seq'] . '-' . $r['to_seq'])->text('Job ' . $jobId)->finish($this->cutter)->bytes();
    }

    public function test(string $printerName, int $jobId, bool $kickDrawer): string
    {
        $p = new EscPos($this->columns);
        if ($kickDrawer) {
            $p->drawer();
        }
        $p->align('center')->size(2, 2)->bold()->text('TESTBON')->size()->bold(false)->text($printerName)->text($this->time('now', 'd/m/Y H:i:s'));
        $p->align('left')->rule()->text('Tekens: é è ë à ç ô ü ñ ß € £')->row('Bedrag rechts', self::euro(123456));
        $p->text(str_repeat('1234567890', 5))->rule();

        return $p->align('center')->text('Werkt de printer? Dan ben je klaar.')->text('Job ' . $jobId)->finish($this->cutter)->bytes();
    }

    /** Alleen de lade openen. */
    public static function drawerOnly(): string
    {
        return (new EscPos())->drawer()->bytes();
    }

    private function where(array $s): string
    {
        $where = $s['table'] !== null ? 'TAFEL ' . $s['table'] : ($s['order_type'] === 'take_away' ? 'MEENEMEN' : 'TOOG');

        return ($s['label'] ?? null) !== null ? $where . ' · ' . $s['label'] : $where;
    }

    private function time(string $utc, string $format = 'H:i'): string
    {
        $t = $utc === 'now' ? new DateTimeImmutable('now', new DateTimeZone('UTC')) : new DateTimeImmutable(substr($utc, 0, 19), new DateTimeZone('UTC'));

        return $t->setTimezone(new DateTimeZone($this->timezone))->format($format);
    }

    public static function euro(int $cents): string
    {
        return ($cents < 0 ? '-' : '') . '€ ' . self::plain(abs($cents));
    }

    private static function plain(int $cents): string
    {
        return ($cents < 0 ? '-' : '') . intdiv(abs($cents), 100) . ',' . str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function rate(int $bp): string
    {
        return rtrim(rtrim(number_format($bp / 100, 2, ',', ''), '0'), ',') . '%';
    }
}
