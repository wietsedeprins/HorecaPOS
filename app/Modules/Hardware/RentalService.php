<?php

declare(strict_types=1);

namespace App\Modules\Hardware;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Modules\Audit\AuditLogger;
use App\Modules\Billing\InvoiceService;
use App\Modules\Printing\DirectPrintService;
use App\Modules\Printing\PrintRepository;

/**
 * Sprint 16 (C): evenementenkoffers huren, altijd van donderdag tot maandag.
 *
 *  - Beschikbaarheid per stuk (serienummer): een stuk is bezet als het bij een huur hoort die
 *    betaald of buiten is, of gereserveerd en nog geen uur oud (dan loopt de betaling nog).
 *    Twee boekingen tegelijk: de stuks worden vergrendeld (FOR UPDATE), nooit dubbel verhuurd.
 *  - Eén betaling: huur + borg + verzending. De factuur is voor huur en verzending (de borg is
 *    geen verkoop). Na het terugbrengen: borg terug min eventuele schade (aparte factuur).
 *  - Bij "meegegeven" zet platformbeheer de printers zonder pc klaar bij de vereniging (met het
 *    adres om in de printer te zetten); bij het afsluiten worden ze uitgeschakeld.
 */
final class RentalService
{
    public const DAYS = 4;          // donderdag → maandag
    public const LEAD_DAYS = 2;     // minstens 2 dagen op voorhand boeken
    public const HORIZON_DAYS = 180;
    public const RESERVE_MINUTES = 60;
    public const FREE_CANCEL_DAYS = 7;

    public function __construct(
        private Database $db,
        private HardwareRepository $repo,
        private HardwareService $hardware,
        private HardwarePayments $payments,
        private InvoiceService $invoices,
        private PrintRepository $printers,
        private AuditLogger $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * De volgende donderdagen met beschikbaarheid voor een pakket.
     *
     * @return list<array{starts_on: string, ends_on: string, available: bool}>
     */
    public function periods(int $bundleId, int $count = 8): array
    {
        $bundle = $this->rentalBundle($bundleId);
        $d = $this->today()->modify('+' . self::LEAD_DAYS . ' days');
        while ((int) $d->format('N') !== 4) {
            $d = $d->modify('+1 day');
        }
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $end = $d->modify('+' . self::DAYS . ' days');
            $out[] = ['starts_on' => $d->format('Y-m-d'), 'ends_on' => $end->format('Y-m-d'), 'available' => $this->freeUnits($bundle, $d->format('Y-m-d'), $end->format('Y-m-d'), false) !== null];
            $d = $d->modify('+7 days');
        }

        return $out;
    }

    /**
     * Reserveren en de betaalpagina openen.
     *
     * @param array<string, mixed> $data bundle_id, starts_on (donderdag), delivery, address, phone
     * @return array{id: int, checkout_url: string}
     */
    public function book(int $org, int $userId, array $data): array
    {
        if (!$this->hardware->rentalEnabled()) {
            throw HttpException::conflict('rental_disabled', 'Hardware huren is nog niet beschikbaar.');
        }
        $in = new Input($data);
        $bundleId = (int) $in->int('bundle_id', true, 1);
        $start = (string) $in->string('starts_on', true, 10);
        $delivery = (string) $in->oneOf('delivery', ['ship', 'pickup'], true);
        $address = $in->string('address', false, 400, 10);
        $phone = $in->string('phone', false, 30);
        $in->validate();
        $bundle = $this->rentalBundle($bundleId);
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $start, new \DateTimeZone('Europe/Brussels'));
        if ($d === false || $d->format('Y-m-d') !== $start || (int) $d->format('N') !== 4) {
            throw \App\Core\Http\ValidationException::field('starts_on', 'Een huur begint altijd op een donderdag.');
        }
        if ($d < $this->today()->modify('+' . self::LEAD_DAYS . ' days') || $d > $this->today()->modify('+' . self::HORIZON_DAYS . ' days')) {
            throw \App\Core\Http\ValidationException::field('starts_on', 'Boek minstens ' . self::LEAD_DAYS . ' dagen en hoogstens een half jaar op voorhand.');
        }
        if ($delivery === 'ship' && (!$bundle['can_ship'] || $address === null)) {
            throw \App\Core\Http\ValidationException::field('address', $bundle['can_ship'] ? 'Het leveradres is verplicht.' : 'Dit pakket kan alleen afgehaald worden.');
        }
        if ($delivery === 'pickup' && !$bundle['can_pickup']) {
            throw \App\Core\Http\ValidationException::field('delivery', 'Dit pakket kan niet afgehaald worden.');
        }
        $end = $d->modify('+' . self::DAYS . ' days')->format('Y-m-d');
        $shipping = $delivery === 'ship' ? $bundle['shipping_cents'] : 0;
        $now = SystemClock::toDb($this->clock->now());

        $id = $this->db->transaction(function () use ($org, $userId, $bundle, $start, $end, $delivery, $address, $phone, $shipping, $now): int {
            $units = $this->freeUnits($bundle, $start, $end, true);
            if ($units === null) {
                throw HttpException::conflict('not_available', 'Dit pakket is in die periode al verhuurd. Kies een andere week.');
            }
            $this->db->query(
                'INSERT INTO POS_hw_rentals (organization_id, bundle_id, starts_on, ends_on, status, delivery, address, phone, price_cents, deposit_cents, shipping_cents, created_by_user_id, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$org, $bundle['id'], $start, $end, 'reserved', $delivery, $delivery === 'ship' ? $address : null, $phone, $bundle['price_cents'], $bundle['deposit_cents'], $shipping, $userId, $now],
            );
            $id = (int) $this->db->pdo()->lastInsertId();
            foreach ($units as $unitId) {
                $this->db->query('INSERT INTO POS_hw_rental_units (organization_id, rental_id, unit_id) VALUES (?, ?, ?)', [$org, $id, $unitId]);
            }

            return $id;
        });
        $total = $bundle['price_cents'] + $bundle['deposit_cents'] + $shipping;
        try {
            $p = $this->payments->checkout($total, 'HorecaPOS huur ' . $bundle['name'] . ' ' . self::period($start, $end) . ' (incl. borg)',
                ['organization_id' => $org, 'kind' => 'hw_rental', 'id' => $id], 'hw-rental-' . $org . '-' . $id);
        } catch (HttpException $e) {
            $this->db->query("UPDATE POS_hw_rentals SET status = 'cancelled', cancelled_at = ? WHERE organization_id = ? AND id = ?", [$now, $org, $id]);
            throw $e;
        }
        $this->db->query('UPDATE POS_hw_rentals SET mollie_payment_id = ? WHERE organization_id = ? AND id = ?', [$p['id'], $org, $id]);
        $this->audit->record($org, 'hardware.rental_reserved', null, $userId, null, 'hw_rental', $id, ['starts_on' => $start, 'total_cents' => $total]);

        return ['id' => $id, 'checkout_url' => $p['checkout_url']];
    }

    /** @param array<string, mixed> $p betaling zoals Mollie ze kent */
    public function paymentChanged(array $p): void
    {
        $r = $this->db->query('SELECT r.*, b.name AS bundle FROM POS_hw_rentals r JOIN POS_hw_bundles b ON b.id = r.bundle_id WHERE r.mollie_payment_id = ?', [(string) $p['id']])->fetch();
        if ($r === false) {
            return;
        }
        $org = (int) $r['organization_id'];
        $id = (int) $r['id'];
        $status = (string) ($p['status'] ?? 'open');
        $now = SystemClock::toDb($this->clock->now());
        if ($status === 'paid') {
            // Ook als de reservering intussen verlopen was: betaald is betaald (de stuks blijven aan de huur gekoppeld).
            if ($this->db->query("UPDATE POS_hw_rentals SET status = 'paid', paid_at = ?, cancelled_at = NULL WHERE id = ? AND status IN ('reserved', 'cancelled') AND paid_at IS NULL", [$now, $id])->rowCount() !== 1) {
                return;
            }
            $this->audit->record($org, 'hardware.rental_paid', null, null, null, 'hw_rental', $id, ['payment' => $p['id']]);
            $period = self::period((string) $r['starts_on'], (string) $r['ends_on']);
            $lines = [['description' => 'Huur ' . $r['bundle'] . ' ' . $period, 'quantity' => 1, 'unit_price_cents' => (int) $r['price_cents']]];
            if ((int) $r['shipping_cents'] > 0) {
                $lines[] = ['description' => 'Verzendkosten (heen en terug)', 'quantity' => 1, 'unit_price_cents' => (int) $r['shipping_cents']];
            }
            $this->invoices->withLines($org, (string) $p['id'], 'Huur hardware ' . $period, $lines);
            $this->payments->notifyOwners($org, 'HorecaPOS: huur ' . $period . ' bevestigd',
                "Bedankt! Je huur van \"{$r['bundle']}\" is bevestigd: $period.\n\n"
                . 'Betaald: ' . HardwarePayments::eur((int) $r['price_cents'] + (int) $r['deposit_cents'] + (int) $r['shipping_cents'])
                . ', waarvan ' . HardwarePayments::eur((int) $r['deposit_cents']) . " borg. De borg krijg je terug nadat alles terug is en nagekeken.\n\n"
                . ($r['delivery'] === 'ship' ? "We leveren op donderdag. Verstuur alles op maandag terug met het meegeleverde retouretiket.\n" : "Afhalen op donderdag, terugbrengen op maandag.\n")
                . "\nDe printers zetten we vooraf klaar in je kassa. De tablets koppel je zelf bij Toestellen (zoals altijd).\n");
            $this->payments->notifyPlatform('HorecaPOS: verhuur ' . $id . ' betaald',
                $this->payments->organizationName($org) . " huurt \"{$r['bundle']}\" $period (" . ($r['delivery'] === 'ship' ? 'verzenden' : 'afhalen') . ").\n\nPlatformbeheer → Hardware → Verhuur.\n");
        } elseif (in_array($status, ['failed', 'expired', 'canceled'], true)) {
            $this->db->query("UPDATE POS_hw_rentals SET status = 'cancelled', cancelled_at = ? WHERE id = ? AND status = 'reserved'", [$now, $id]);
        }
    }

    /**
     * Platformbeheer: meegegeven of verzonden. Printers zonder pc worden klaargezet bij de
     * vereniging; het adres (met sleutel) wordt één keer getoond om in de printer te zetten.
     *
     * @return array{printers: list<array{name: string, serial: string, sdp_url: string}>}
     */
    public function out(int $id, callable $link): array
    {
        $r = $this->findAny($id);
        if ($r['status'] !== 'paid') {
            throw HttpException::conflict('not_paid', 'Alleen een betaalde huur kan meegegeven worden.');
        }
        $org = (int) $r['organization_id'];
        $location = $this->db->query('SELECT id FROM POS_locations WHERE organization_id = ? ORDER BY id LIMIT 1', [$org])->fetchColumn();
        $made = [];
        $urls = [];
        $this->db->transaction(function () use ($org, $id, $location, $link, &$made, &$urls): void {
            foreach ($this->units($org, $id) as $u) {
                if (!$u['direct_print'] || $location === false) {
                    continue;
                }
                $printerId = $this->printers->savePrinter($org, null, [
                    'location_id' => (int) $location, 'name' => mb_substr('Huur ' . $u['product'] . ' ' . $u['serial'], 0, 60), 'driver' => 'epson_sdp', 'transport' => 'epos',
                    'address' => null, 'bridge_device_id' => null, 'paper_width_mm' => $u['category'] === 'mobile_printer' ? 58 : 80, 'has_cutter' => $u['category'] !== 'mobile_printer',
                    'has_drawer' => false, 'fallback_printer_id' => null, 'is_active' => true,
                ]);
                $token = DirectPrintService::newToken();
                $this->printers->setDirectToken($org, $printerId, hash('sha256', $token));
                $made[] = $printerId;
                $urls[] = ['name' => $u['product'], 'serial' => $u['serial'], 'sdp_url' => $link('/api/v1/print/sdp/' . $token)];
            }
            $this->db->query("UPDATE POS_hw_rentals SET status = 'out', out_at = ?, prepared = ? WHERE id = ?",
                [SystemClock::toDb($this->clock->now()), json_encode(['printers' => $made]), $id]);
        });
        $this->audit->record($org, 'hardware.rental_out', null, null, null, 'hw_rental', $id, ['printers' => $made]);
        $this->payments->notifyOwners($org, 'HorecaPOS: je huurpakket ' . ($r['delivery'] === 'ship' ? 'is onderweg' : 'ligt klaar'),
            ($made !== [] ? 'De printers staan al in je kassa (Beheer → Toestellen → Printers, naam begint met "Huur"). Zet ze aan en verbind ze met internet; ze halen de bonnen zelf op.' . "\n\n" : '')
            . "Tablets koppelen: Beheer → Toestellen → Toestel toevoegen, en de koppelcode op de tablet ingeven.\n\nTerugbrengen of terugsturen op " . (new \DateTimeImmutable((string) $r['ends_on']))->format('d/m/Y') . ".\n");

        return ['printers' => $urls];
    }

    /** Platformbeheer: terug ontvangen, met de controlelijst per stuk. @param array<string, mixed> $data */
    public function returned(int $id, array $data): void
    {
        $r = $this->findAny($id);
        if ($r['status'] !== 'out') {
            throw HttpException::conflict('not_out', 'Deze huur is niet meegegeven.');
        }
        $units = array_column($this->units((int) $r['organization_id'], $id), null, 'unit_id');
        $check = [];
        foreach (is_array($data['checklist'] ?? null) ? $data['checklist'] : [] as $c) {
            if (is_array($c) && is_int($c['unit_id'] ?? null) && isset($units[$c['unit_id']])) {
                $check[] = ['unit_id' => $c['unit_id'], 'ok' => ($c['ok'] ?? false) === true, 'note' => mb_substr(is_string($c['note'] ?? null) ? $c['note'] : '', 0, 200)];
            }
        }
        $this->db->query("UPDATE POS_hw_rentals SET status = 'returned', returned_at = ?, checklist = ? WHERE id = ? AND status = 'out'",
            [SystemClock::toDb($this->clock->now()), json_encode($check), $id]);
        $this->audit->record((int) $r['organization_id'], 'hardware.rental_returned', null, null, null, 'hw_rental', $id);
    }

    /** Platformbeheer: afsluiten. Borg terug min schade (schade: aparte factuur); klaargezette printers uit. */
    public function close(int $id, int $damageCents, ?string $damageNote): void
    {
        $r = $this->findAny($id);
        if ($r['status'] !== 'returned') {
            throw HttpException::conflict('not_returned', 'Eerst "terug ontvangen" aanduiden.');
        }
        $org = (int) $r['organization_id'];
        $damage = max(0, min($damageCents, (int) $r['deposit_cents']));
        if ($damage > 0 && ($damageNote === null || trim($damageNote) === '')) {
            throw \App\Core\Http\ValidationException::field('damage_note', 'Beschrijf de schade.');
        }
        $refund = (int) $r['deposit_cents'] - $damage;
        if ($this->db->query("UPDATE POS_hw_rentals SET status = 'closed', closed_at = ?, damage_cents = ?, damage_note = ?, deposit_refunded_cents = ? WHERE id = ? AND status = 'returned'",
            [SystemClock::toDb($this->clock->now()), $damage, $damage > 0 ? $damageNote : null, $refund, $id])->rowCount() !== 1) {
            throw HttpException::conflict('not_returned', 'Deze huur is net gewijzigd.');
        }
        $this->unprepare($org, $r);
        if ($refund > 0 && $r['mollie_payment_id'] !== null) {
            $this->payments->refund((string) $r['mollie_payment_id'], $refund, 'HorecaPOS borg huur ' . $id);
        }
        if ($damage > 0) {
            $this->invoices->withLines($org, null, 'Schadevergoeding huur ' . $id, [['description' => 'Schadevergoeding huur ' . $id . ': ' . $damageNote, 'quantity' => 1, 'unit_price_cents' => $damage]]);
        }
        $this->audit->record($org, 'hardware.rental_closed', null, null, null, 'hw_rental', $id, ['damage_cents' => $damage, 'refund_cents' => $refund]);
        $this->payments->notifyOwners($org, 'HorecaPOS: huur afgesloten, borg terug',
            'Alles is terug en nagekeken. ' . ($refund > 0 ? 'We storten ' . HardwarePayments::eur($refund) . ' borg terug; dat duurt enkele werkdagen.' : '')
            . ($damage > 0 ? "\nVoor schade houden we " . HardwarePayments::eur($damage) . ' in: ' . $damageNote . '.' : '')
            . "\n\nDe gehuurde printers zijn uitgeschakeld in je kassa. Gekoppelde huurtablets kun je bij Toestellen verwijderen.\n");
    }

    /**
     * Annuleren: een reservering altijd; betaald tot een week voor de start (alles terug, creditnota);
     * platformbeheer altijd zolang niets meegegeven is.
     */
    public function cancel(int $org, int $id, ?int $userId, bool $platform = false): void
    {
        $r = $this->find($org, $id);
        if (!in_array($r['status'], ['reserved', 'paid'], true)) {
            throw HttpException::conflict('not_cancellable', 'Deze huur kan niet meer geannuleerd worden.');
        }
        if ($r['status'] === 'paid' && !$platform && new \DateTimeImmutable((string) $r['starts_on'], new \DateTimeZone('Europe/Brussels')) < $this->today()->modify('+' . self::FREE_CANCEL_DAYS . ' days')) {
            throw HttpException::conflict('too_late', 'Kosteloos annuleren kan tot een week voor de start. Neem contact op.');
        }
        if ($this->db->query("UPDATE POS_hw_rentals SET status = 'cancelled', cancelled_at = ? WHERE organization_id = ? AND id = ? AND status = ?",
            [SystemClock::toDb($this->clock->now()), $org, $id, $r['status']])->rowCount() !== 1) {
            throw HttpException::conflict('not_cancellable', 'Deze huur is net gewijzigd. Vernieuw het scherm.');
        }
        if ($r['status'] === 'paid' && $r['mollie_payment_id'] !== null) {
            $total = (int) $r['price_cents'] + (int) $r['deposit_cents'] + (int) $r['shipping_cents'];
            $this->payments->refund((string) $r['mollie_payment_id'], $total, 'HorecaPOS huur ' . $id . ' geannuleerd');
            $this->payments->creditFor((string) $r['mollie_payment_id'], 'Huur ' . $id . ' geannuleerd');
            $this->payments->notifyOwners($org, 'HorecaPOS: huur geannuleerd', 'De huur is geannuleerd. We storten ' . HardwarePayments::eur($total) . " terug; dat duurt enkele werkdagen.\n");
        }
        $this->audit->record($org, 'hardware.rental_cancelled', null, $userId, null, 'hw_rental', $id);
    }

    /** Periodiek (TaskRunner): verlopen reserveringen vrijgeven en een dag voor het terugbrengen herinneren. */
    public function housekeeping(): int
    {
        $n = $this->db->query("UPDATE POS_hw_rentals SET status = 'cancelled', cancelled_at = ? WHERE status = 'reserved' AND created_at < ?",
            [SystemClock::toDb($this->clock->now()), $this->reserveCutoff()])->rowCount();
        $tomorrow = $this->today()->modify('+1 day')->format('Y-m-d');
        foreach ($this->db->query("SELECT r.id, r.organization_id, r.ends_on, r.delivery, b.name FROM POS_hw_rentals r JOIN POS_hw_bundles b ON b.id = r.bundle_id
                                    WHERE r.status = 'out' AND r.ends_on = ? AND r.reminded_at IS NULL", [$tomorrow])->fetchAll() as $r) {
            if ($this->db->query('UPDATE POS_hw_rentals SET reminded_at = ? WHERE id = ? AND reminded_at IS NULL', [SystemClock::toDb($this->clock->now()), $r['id']])->rowCount() === 1) {
                $this->payments->notifyOwners((int) $r['organization_id'], 'HorecaPOS: morgen huurmateriaal terug',
                    "Herinnering: \"{$r['name']}\" gaat morgen (" . (new \DateTimeImmutable((string) $r['ends_on']))->format('d/m/Y') . ') terug.'
                    . ($r['delivery'] === 'ship' ? ' Gebruik het meegeleverde retouretiket.' : '') . "\n\nControleer of alles erbij is: toestellen, laders, kabels en standaards.\n");
                $n++;
            }
        }

        return $n;
    }

    /** @return list<array<string, mixed>> */
    public function forOrganization(int $org): array
    {
        return array_map(fn (array $r): array => $this->present($r),
            $this->db->query("SELECT r.*, b.name AS bundle FROM POS_hw_rentals r JOIN POS_hw_bundles b ON b.id = r.bundle_id
                               WHERE r.organization_id = ? AND NOT (r.status = 'cancelled' AND r.paid_at IS NULL) ORDER BY r.starts_on DESC LIMIT 50", [$org])->fetchAll());
    }

    /** @return list<array<string, mixed>> platformbeheer */
    public function all(): array
    {
        return array_map(fn (array $r): array => $this->present($r) + ['organization' => $r['org_name'], 'organization_id' => (int) $r['organization_id'],
            'address' => $r['address'], 'phone' => $r['phone'], 'units' => $this->units((int) $r['organization_id'], (int) $r['id']),
            'checklist' => $r['checklist'] !== null ? json_decode((string) $r['checklist'], true) : null],
            $this->db->query("SELECT r.*, b.name AS bundle, o.name AS org_name FROM POS_hw_rentals r JOIN POS_hw_bundles b ON b.id = r.bundle_id JOIN POS_organizations o ON o.id = r.organization_id
                               WHERE NOT (r.status = 'cancelled' AND r.paid_at IS NULL) ORDER BY FIELD(r.status, 'paid', 'out', 'returned', 'reserved', 'closed', 'cancelled'), r.starts_on LIMIT 200")->fetchAll());
    }

    // ---------------------------------------------------------------- hulp

    /**
     * Vrije stuks voor alle toestellen van het pakket in de periode, of null als er te weinig zijn.
     *
     * @param array<string, mixed> $bundle
     * @return list<int>|null
     */
    private function freeUnits(array $bundle, string $start, string $end, bool $lock): ?array
    {
        $products = array_column($bundle['items'], 'product_id');
        if ($products === []) {
            return null;
        }
        if ($lock) {
            // Alle stuks van deze toestellen vergrendelen: een tweede boeking wacht tot deze klaar is.
            $this->db->query('SELECT id FROM POS_hw_units WHERE product_id IN (' . implode(',', array_fill(0, count($products), '?')) . ') FOR UPDATE', $products)->fetchAll();
        }
        $picked = [];
        foreach ($bundle['items'] as $item) {
            $free = $this->db->query(
                "SELECT u.id FROM POS_hw_units u WHERE u.product_id = ? AND u.state = 'available'
                   AND NOT EXISTS (SELECT 1 FROM POS_hw_rental_units ru JOIN POS_hw_rentals r ON r.organization_id = ru.organization_id AND r.id = ru.rental_id
                                    WHERE ru.unit_id = u.id AND r.starts_on <= ? AND r.ends_on >= ?
                                      AND (r.status IN ('paid', 'out') OR (r.status = 'reserved' AND r.created_at >= ?)))
                 ORDER BY u.id LIMIT " . (int) $item['quantity'],
                [$item['product_id'], $end, $start, $this->reserveCutoff()],
            )->fetchAll(\PDO::FETCH_COLUMN);
            if (count($free) < $item['quantity']) {
                return null;
            }
            array_push($picked, ...array_map('intval', $free));
        }

        return $picked;
    }

    /** @return list<array{unit_id: int, serial: string, product: string, category: string, direct_print: bool}> */
    private function units(int $org, int $rentalId): array
    {
        return array_map(static fn (array $u): array => ['unit_id' => (int) $u['id'], 'serial' => (string) $u['serial'], 'product' => (string) $u['name'], 'category' => (string) $u['category'], 'direct_print' => (bool) $u['direct_print']],
            $this->db->query('SELECT u.id, u.serial, p.name, p.category, p.direct_print FROM POS_hw_rental_units ru JOIN POS_hw_units u ON u.id = ru.unit_id JOIN POS_hw_products p ON p.id = u.product_id
                               WHERE ru.organization_id = ? AND ru.rental_id = ? ORDER BY p.sort_order, u.serial', [$org, $rentalId])->fetchAll());
    }

    /** @param array<string, mixed> $r */
    private function unprepare(int $org, array $r): void
    {
        $prepared = $r['prepared'] !== null ? json_decode((string) $r['prepared'], true) : null;
        foreach (is_array($prepared['printers'] ?? null) ? $prepared['printers'] : [] as $printerId) {
            $this->db->query('UPDATE POS_printers SET is_active = 0, sdp_token_hash = NULL WHERE organization_id = ? AND id = ?', [$org, (int) $printerId]);
        }
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private function present(array $r): array
    {
        return [
            'id' => (int) $r['id'], 'bundle' => $r['bundle'], 'status' => $r['status'], 'starts_on' => $r['starts_on'], 'ends_on' => $r['ends_on'],
            'delivery' => $r['delivery'], 'price_cents' => (int) $r['price_cents'], 'deposit_cents' => (int) $r['deposit_cents'], 'shipping_cents' => (int) $r['shipping_cents'],
            'damage_cents' => (int) $r['damage_cents'], 'damage_note' => $r['damage_note'], 'deposit_refunded_cents' => $r['deposit_refunded_cents'] !== null ? (int) $r['deposit_refunded_cents'] : null,
            'created_at' => $r['created_at'], 'paid_at' => $r['paid_at'],
        ];
    }

    /** @return array<string, mixed> */
    private function rentalBundle(int $id): array
    {
        $b = $this->repo->bundle($id);
        if ($b === null || !$b['is_active'] || $b['kind'] !== 'rental') {
            throw HttpException::notFound();
        }

        return $b;
    }

    /** @return array<string, mixed> */
    private function find(int $org, int $id): array
    {
        $r = $this->db->query('SELECT * FROM POS_hw_rentals WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();

        return $r === false ? throw HttpException::notFound() : $r;
    }

    /** @return array<string, mixed> */
    private function findAny(int $id): array
    {
        $r = $this->db->query('SELECT * FROM POS_hw_rentals WHERE id = ?', [$id])->fetch();

        return $r === false ? throw HttpException::notFound() : $r;
    }

    private function reserveCutoff(): string
    {
        return SystemClock::toDb($this->clock->now()->modify('-' . self::RESERVE_MINUTES . ' minutes'));
    }

    private function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('Y-m-d'), new \DateTimeZone('Europe/Brussels'));
    }

    public static function period(string $start, string $end): string
    {
        return 'do ' . (new \DateTimeImmutable($start))->format('d/m') . ' – ma ' . (new \DateTimeImmutable($end))->format('d/m/Y');
    }
}
