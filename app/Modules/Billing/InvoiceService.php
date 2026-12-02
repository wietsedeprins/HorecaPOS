<?php

declare(strict_types=1);

namespace App\Modules\Billing;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Config;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Modules\Audit\AuditLogger;
use App\Modules\Auth\EmailTokens;
use App\Services\Mail\MailQueue;
use DateTimeImmutable;

/**
 * Facturen voor het abonnement (Sprint 11, P3).
 *  - Alleen als de gegevens van de verkoper ingevuld zijn (config/invoicing.php); anders niets.
 *  - Eén factuur per geslaagde Mollie-betaling (idempotent), nummering zonder gaten per jaar
 *    (facturen en creditnota's in dezelfde reeks), binnen één transactie met een rijslot.
 *  - Onveranderlijk: er is geen code die een factuur wijzigt, behalve "verstuurd op". Correctie =
 *    creditnota voor het volledige bedrag (één per factuur).
 *  - Momentopname van verkoper en klant: de factuur blijft kloppen als gegevens later wijzigen of
 *    de organisatie verwijderd wordt.
 */
final class InvoiceService
{
    public function __construct(
        private Database $db,
        private Config $config,
        private ClockInterface $clock,
        private MailQueue $mail,
        private EmailTokens $links,
        private AuditLogger $audit,
    ) {
    }

    public function enabled(): bool
    {
        $c = $this->settings();

        return trim($c['seller_name']) !== '' && trim($c['seller_address']) !== '' && trim($c['seller_city']) !== '' && trim($c['seller_company_number']) !== '';
    }

    /** Factuur voor een betaalde Mollie-betaling; null als facturen uit staan. Twee keer = dezelfde factuur. */
    /** @param list<array{description: string, amount_cents: int}> $parts onderdelen (Sprint 14: abonnement en module) */
    public function forPayment(int $org, string $molliePaymentId, int $totalCents, ?DateTimeImmutable $from, ?DateTimeImmutable $to, array $parts = []): ?int
    {
        if (!$this->enabled() || $totalCents <= 0) {
            return null;
        }
        $existing = $this->db->query('SELECT id FROM POS_invoices WHERE mollie_payment_id = ?', [$molliePaymentId])->fetchColumn();
        if ($existing !== false) {
            return (int) $existing;
        }
        $period = $from !== null && $to !== null ? ' (' . $from->format('d/m/Y') . ' – ' . $to->modify('-1 day')->format('d/m/Y') . ')' : '';
        $description = 'Abonnement HorecaPOS, 1 maand' . $period;
        $id = $this->db->transaction(function () use ($org, $molliePaymentId, $totalCents, $description, $from, $to, $parts, $period): int {
            $id = $this->issue($org, 'invoice', null, $molliePaymentId, $totalCents, $description,
                $from?->format('Y-m-d'), $to?->modify('-1 day')->format('Y-m-d'), $this->customer($org), null);
            // Meerdere onderdelen (extra vestigingen, QR-module): één factuurregel per onderdeel (incl. btw).
            if (count($parts) > 1) {
                foreach ($parts as $p) {
                    $this->db->query('INSERT INTO POS_invoice_lines (invoice_id, description, quantity, unit_price_cents, total_cents) VALUES (?, ?, 1, ?, ?)',
                        [$id, mb_substr($p['description'] . ', 1 maand' . $period, 0, 200), $p['amount_cents'], $p['amount_cents']]);
                }
            }

            return $id;
        });
        $this->audit->record($org, 'billing.invoiced', null, null, null, 'invoice', $id);
        $this->send($id);

        return $id;
    }

    /**
     * Sprint 16: factuur met echte regels (hardware: verkoop, huur, schadevergoeding). Bedragen
     * incl. btw. Null als facturen uit staan (verkopersgegevens niet ingevuld). Twee keer = dezelfde.
     *
     * @param list<array{description: string, quantity: int, unit_price_cents: int}> $lines
     */
    public function withLines(int $org, ?string $molliePaymentId, string $description, array $lines): ?int
    {
        if (!$this->enabled() || $lines === []) {
            return null;
        }
        if ($molliePaymentId !== null) {
            $existing = $this->db->query('SELECT id FROM POS_invoices WHERE mollie_payment_id = ?', [$molliePaymentId])->fetchColumn();
            if ($existing !== false) {
                return (int) $existing;
            }
        }
        $total = array_sum(array_map(static fn (array $l): int => $l['quantity'] * $l['unit_price_cents'], $lines));
        $id = $this->db->transaction(function () use ($org, $molliePaymentId, $description, $lines, $total): int {
            $id = $this->issue($org, 'invoice', null, $molliePaymentId, $total, $description, null, null, $this->customer($org), null);
            foreach ($lines as $l) {
                $this->db->query('INSERT INTO POS_invoice_lines (invoice_id, description, quantity, unit_price_cents, total_cents) VALUES (?, ?, ?, ?, ?)',
                    [$id, mb_substr($l['description'], 0, 200), $l['quantity'], $l['unit_price_cents'], $l['quantity'] * $l['unit_price_cents']]);
            }

            return $id;
        });
        $this->audit->record($org, 'billing.invoiced', null, null, null, 'invoice', $id);
        $this->send($id);

        return $id;
    }

    /** Creditnota voor het volledige bedrag van een factuur (platformbeheer). */
    public function credit(int $invoiceId, string $reason): int
    {
        $inv = $this->find($invoiceId) ?? throw HttpException::notFound();
        if ($inv['kind'] !== 'invoice') {
            throw HttpException::conflict('not_an_invoice', 'Een creditnota kan niet gecrediteerd worden.');
        }
        if ($this->db->query('SELECT 1 FROM POS_invoices WHERE credits_invoice_id = ?', [$invoiceId])->fetchColumn() !== false) {
            throw HttpException::conflict('already_credited', 'Deze factuur is al gecrediteerd.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 200) {
            throw \App\Core\Http\ValidationException::field('reason', 'Geef een reden (3–200 tekens).');
        }
        $id = $this->issue($inv['organization_id'] !== null ? (int) $inv['organization_id'] : null, 'credit_note', $invoiceId, null, -(int) $inv['total_cents'],
            'Creditnota voor factuur ' . $inv['number'], $inv['period_from'], $inv['period_to'], json_decode((string) $inv['customer'], true), $reason,
            (string) $inv['vat_mode'], (int) $inv['vat_rate_bp'], -(int) $inv['net_cents'], -(int) $inv['vat_cents']);
        if ($inv['organization_id'] !== null) {
            $this->audit->record((int) $inv['organization_id'], 'billing.credited', null, null, null, 'invoice', $id, ['invoice' => $inv['number']]);
            $this->send($id);
        }

        return $id;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, ?int $org = null): ?array
    {
        $row = $this->db->query('SELECT * FROM POS_invoices WHERE id = ?' . ($org !== null ? ' AND organization_id = ?' : ''), $org !== null ? [$id, $org] : [$id])->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed> voor weergave (factuurpagina) */
    public function present(array $inv): array
    {
        $credited = $inv['kind'] === 'invoice' ? $this->db->query('SELECT number FROM POS_invoices WHERE credits_invoice_id = ?', [$inv['id']])->fetchColumn() : false;
        $credits = $inv['credits_invoice_id'] !== null ? $this->db->query('SELECT number FROM POS_invoices WHERE id = ?', [$inv['credits_invoice_id']])->fetchColumn() : false;

        return [
            'id' => (int) $inv['id'], 'kind' => $inv['kind'], 'number' => $inv['number'], 'issued_at' => $inv['issued_at'],
            'description' => $inv['description'], 'period_from' => $inv['period_from'], 'period_to' => $inv['period_to'],
            'seller' => json_decode((string) $inv['seller'], true), 'customer' => json_decode((string) $inv['customer'], true),
            'vat_mode' => $inv['vat_mode'], 'vat_rate_bp' => (int) $inv['vat_rate_bp'],
            'net_cents' => (int) $inv['net_cents'], 'vat_cents' => (int) $inv['vat_cents'], 'total_cents' => (int) $inv['total_cents'],
            'note' => $inv['note'], 'paid' => $inv['mollie_payment_id'] !== null,
            'credited_by' => $credited === false ? null : $credited, 'credits' => $credits === false ? null : $credits,
            // Sprint 16: regels (hardware); leeg = één omschrijving (abonnement).
            'lines' => array_map(static fn (array $l): array => ['description' => $l['description'], 'quantity' => (int) $l['quantity'],
                'unit_price_cents' => (int) $l['unit_price_cents'], 'total_cents' => (int) $l['total_cents']],
                $this->db->query('SELECT * FROM POS_invoice_lines WHERE invoice_id = ? ORDER BY id', [$inv['id']])->fetchAll()),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function forOrganization(int $org): array
    {
        return array_map(fn (array $r): array => $this->present($r),
            $this->db->query('SELECT * FROM POS_invoices WHERE organization_id = ? ORDER BY id DESC LIMIT 60', [$org])->fetchAll());
    }

    /** @return list<array<string, mixed>> facturen en creditnota's van een kwartaal (platformbeheer) */
    public function forQuarter(int $year, int $quarter): array
    {
        $from = sprintf('%04d-%02d-01 00:00:00', $year, ($quarter - 1) * 3 + 1);
        $to = (new DateTimeImmutable($from, new \DateTimeZone('UTC')))->modify('+3 months')->format('Y-m-d H:i:s');

        return array_map(fn (array $r): array => $this->present($r) + ['organization_id' => $r['organization_id'] !== null ? (int) $r['organization_id'] : null],
            $this->db->query('SELECT * FROM POS_invoices WHERE issued_at >= ? AND issued_at < ? ORDER BY year, sequence', [$from, $to])->fetchAll());
    }

    /** CSV voor de boekhouding (puntkomma, UTF-8 met BOM, bedragen met komma). */
    public function csv(int $year, int $quarter): string
    {
        $eur = static fn (int $c): string => ($c < 0 ? '-' : '') . number_format(abs($c) / 100, 2, ',', '');
        $lines = ["\xEF\xBB\xBF" . 'Nummer;Soort;Datum;Klant;Ondernemingsnummer;Btw-nummer;Omschrijving;Maatstaf;Btw;Totaal;Btw-regeling;Krediteert'];
        foreach ($this->forQuarter($year, $quarter) as $i) {
            $cells = [$i['number'], $i['kind'] === 'invoice' ? 'factuur' : 'creditnota', substr((string) $i['issued_at'], 0, 10), $i['customer']['name'] ?? '',
                $i['customer']['company_number'] ?? '', $i['customer']['vat_number'] ?? '', str_replace("\n", ' + ', (string) $i['description']), $eur($i['net_cents']), $eur($i['vat_cents']),
                $eur($i['total_cents']), $i['vat_mode'] === 'liable' ? '21%' : 'vrijgesteld', $i['credits'] ?? ''];
            $lines[] = implode(';', array_map(static function (string $v): string {
                $v = preg_match('/^[=+\-@]/', $v) === 1 && !is_numeric(str_replace(',', '.', $v)) ? "'" . $v : $v; // geen formules in Excel

                return str_contains($v, ';') || str_contains($v, '"') ? '"' . str_replace('"', '""', $v) . '"' : $v;
            }, array_map('strval', $cells)));
        }

        return implode("\r\n", $lines) . "\r\n";
    }

    /** Facturatiegegevens van de klant (Beheer → Instellingen → Abonnement). @param array<string, mixed> $data */
    public function updateCustomer(int $org, array $data): array
    {
        $in = new Input($data);
        $name = $in->string('billing_name', false, 150);
        $address = $in->string('billing_address', false, 200);
        $postcode = $in->string('billing_postcode', false, 12);
        $city = $in->string('billing_city', false, 100);
        $country = strtoupper((string) ($in->string('billing_country', false, 2, 2) ?? 'BE'));
        $company = self::normalizeNumber($in->string('billing_company_number', false, 20));
        $vat = $in->string('billing_vat_number', false, 20);
        $vat = $vat === null || trim($vat) === '' ? null : strtoupper((string) preg_replace('/[\s.]/', '', $vat));
        if ($company !== null && preg_match('/^[01]\d{9}$/', $company) !== 1) {
            $in->addError('billing_company_number', 'Een ondernemingsnummer heeft 10 cijfers en begint met 0 of 1 (bv. 0123.456.789).');
        }
        if ($vat !== null && preg_match('/^[A-Z]{2}[0-9A-Z]{8,12}$/', $vat) !== 1) {
            $in->addError('billing_vat_number', 'Een btw-nummer begint met de landcode, bv. BE0123456789.');
        }
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            $in->addError('billing_country', 'Landcode van 2 letters, bv. BE.');
        }
        $in->validate();
        $clean = static fn (?string $v): ?string => $v === null || trim($v) === '' ? null : trim($v);
        $this->db->query('UPDATE POS_subscriptions SET billing_name = ?, billing_address = ?, billing_postcode = ?, billing_city = ?, billing_country = ?, billing_company_number = ?, billing_vat_number = ? WHERE organization_id = ?',
            [$clean($name), $clean($address), $clean($postcode), $clean($city), $country, $company, $vat, $org]);

        return $this->customer($org);
    }

    /** @return array<string, string|null> */
    public function customer(int $org): array
    {
        $r = $this->db->query('SELECT o.name, s.billing_name, s.billing_address, s.billing_postcode, s.billing_city, s.billing_country, s.billing_company_number, s.billing_vat_number
            FROM POS_organizations o JOIN POS_subscriptions s ON s.organization_id = o.id WHERE o.id = ?', [$org])->fetch();
        if ($r === false) {
            throw HttpException::notFound();
        }

        return [
            'name' => $r['billing_name'] ?? $r['name'], 'address' => $r['billing_address'], 'postcode' => $r['billing_postcode'], 'city' => $r['billing_city'],
            'country' => $r['billing_country'], 'company_number' => $r['billing_company_number'], 'vat_number' => $r['billing_vat_number'],
        ];
    }

    /** Factuur of creditnota uitschrijven: volgend nummer en invoegen in één transactie. */
    private function issue(?int $org, string $kind, ?int $credits, ?string $payment, int $total, string $description, ?string $from, ?string $to,
        array $customer, ?string $note, ?string $vatMode = null, ?int $rate = null, ?int $net = null, ?int $vat = null): int
    {
        $c = $this->settings();
        $vatMode ??= $c['vat_mode'] === 'liable' ? 'liable' : 'exempt';
        $rate ??= $vatMode === 'liable' ? (int) $c['vat_rate_bp'] : 0;
        if ($net === null || $vat === null) {
            // De abonnementsprijs is het totaal (incl. btw als btw-plichtig).
            $net = $rate > 0 ? (int) round($total * 10000 / (10000 + $rate)) : $total;
            $vat = $total - $net;
        }
        $seller = [
            'name' => trim($c['seller_name']), 'legal_form' => trim($c['seller_legal_form']) ?: null, 'address' => trim($c['seller_address']),
            'postcode' => trim($c['seller_postcode']), 'city' => trim($c['seller_city']), 'company_number' => self::normalizeNumber($c['seller_company_number']),
            'vat_number' => trim($c['seller_vat_number']) ?: null, 'iban' => trim($c['seller_iban']) ?: null, 'email' => trim($c['seller_email']) ?: null,
            'exempt_note' => $vatMode === 'exempt' ? trim($c['exempt_note']) : null,
        ];
        $now = $this->clock->now();
        $year = (int) $now->format('Y');

        return (int) $this->db->transaction(function () use ($org, $kind, $credits, $payment, $total, $description, $from, $to, $customer, $note, $vatMode, $rate, $net, $vat, $seller, $now, $year): int {
            $this->db->query('INSERT IGNORE INTO POS_invoice_counters (year, last_number) VALUES (?, 0)', [$year]);
            $seq = (int) $this->db->query('SELECT last_number FROM POS_invoice_counters WHERE year = ? FOR UPDATE', [$year])->fetchColumn() + 1;
            $this->db->query('UPDATE POS_invoice_counters SET last_number = ? WHERE year = ?', [$seq, $year]);
            $at = SystemClock::toDb($now);
            $this->db->query(
                'INSERT INTO POS_invoices (organization_id, kind, year, sequence, number, issued_at, mollie_payment_id, credits_invoice_id, period_from, period_to, description,
                    seller, customer, vat_mode, vat_rate_bp, net_cents, vat_cents, total_cents, note, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$org, $kind, $year, $seq, sprintf('%d-%04d', $year, $seq), $at, $payment, $credits, $from, $to, $description,
                    json_encode($seller, JSON_UNESCAPED_UNICODE), json_encode($customer, JSON_UNESCAPED_UNICODE), $vatMode, $rate, $net, $vat, $total, $note, $at],
            );

            return (int) $this->db->pdo()->lastInsertId();
        });
    }

    /** E-mail naar de eigenaar(s) met een link naar de factuur in Beheer. */
    private function send(int $id): void
    {
        $inv = $this->find($id);
        if ($inv === null || $inv['organization_id'] === null) {
            return;
        }
        $what = $inv['kind'] === 'invoice' ? 'factuur' : 'creditnota';
        $amount = number_format(abs((int) $inv['total_cents']) / 100, 2, ',', '.');
        foreach ($this->db->query(
            "SELECT DISTINCT u.email FROM POS_users u JOIN POS_user_location_roles ulr ON ulr.organization_id = u.organization_id AND ulr.user_id = u.id
               JOIN POS_role_permissions rp ON rp.role_id = ulr.role_id AND rp.permission = 'organization.manage'
              WHERE u.organization_id = ? AND u.status = 'active' AND u.email IS NOT NULL",
            [(int) $inv['organization_id']],
        )->fetchAll(\PDO::FETCH_COLUMN) as $email) {
            $this->mail->enqueue((int) $inv['organization_id'], (string) $email, "HorecaPOS: $what {$inv['number']}",
                "Hallo,\n\nJe " . $what . ' ' . $inv['number'] . ' van € ' . ($inv['kind'] === 'credit_note' ? '-' : '') . $amount . " staat klaar.\n"
                . ($inv['kind'] === 'invoice' ? "Dit bedrag is al betaald via Mollie; je hoeft niets te doen.\n" : '')
                . "\nBekijken, afdrukken of als PDF bewaren:\n" . $this->links->link('/factuur?id=' . $id) . "\n(Beheer → Instellingen → Abonnement → Facturen)\n");
        }
        $this->db->query('UPDATE POS_invoices SET emailed_at = ? WHERE id = ?', [SystemClock::toDb($this->clock->now()), $id]);
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        $c = (array) $this->config->get('invoicing', []);
        foreach (['seller_name', 'seller_legal_form', 'seller_address', 'seller_postcode', 'seller_city', 'seller_company_number', 'seller_vat_number', 'seller_iban', 'seller_email', 'vat_mode', 'exempt_note'] as $k) {
            $c[$k] = (string) ($c[$k] ?? '');
        }
        $c['vat_rate_bp'] = (int) ($c['vat_rate_bp'] ?? 2100);

        return $c;
    }

    private static function normalizeNumber(?string $v): ?string
    {
        if ($v === null || trim($v) === '') {
            return null;
        }
        $d = (string) preg_replace('/\D/', '', $v);

        return strlen($d) === 9 ? '0' . $d : $d;
    }
}
