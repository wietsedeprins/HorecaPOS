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

/**
 * Sprint 16 (B): hardwarepakketten kopen vanuit Beheer. Eén Mollie-betaling; na betaling een
 * factuur met regels en een e-mail. Platformbeheer zet "verzonden" (met volgnummer) en
 * "geleverd". Annuleren kan zolang er niets verzonden is (betaald: terugbetaling en creditnota).
 */
final class HardwareOrderService
{
    public function __construct(
        private Database $db,
        private HardwareRepository $repo,
        private HardwareService $hardware,
        private HardwarePayments $payments,
        private InvoiceService $invoices,
        private AuditLogger $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string, mixed> $data lines: [{bundle_id, quantity}], delivery, address, phone, note
     * @return array{id: int, checkout_url: string}
     */
    public function place(int $org, int $userId, array $data): array
    {
        if (!$this->hardware->salesEnabled()) {
            throw HttpException::conflict('sales_disabled', 'Hardware kopen is nog niet beschikbaar.');
        }
        $in = new Input($data);
        $delivery = (string) $in->oneOf('delivery', ['ship', 'pickup'], true);
        $address = $in->string('address', false, 400, 10);
        $phone = $in->string('phone', false, 30);
        $note = $in->string('note', false, 400);
        if ($delivery === 'ship' && $address === null) {
            $in->addError('address', 'Het leveradres is verplicht.');
        }
        $lines = [];
        foreach ($in->list('lines', true, 10) ?? [] as $i => $l) {
            $bundle = is_array($l) && is_int($l['bundle_id'] ?? null) ? $this->repo->bundle($l['bundle_id']) : null;
            $qty = is_array($l) ? ($l['quantity'] ?? 1) : 0;
            if ($bundle === null || !$bundle['is_active'] || $bundle['kind'] !== 'sale' || !is_int($qty) || $qty < 1 || $qty > 20 || isset($lines[$bundle['id']])) {
                $in->addError("lines.$i", 'Onbekend pakket of ongeldig aantal.');
                continue;
            }
            if ($delivery === 'ship' && !$bundle['can_ship'] || $delivery === 'pickup' && !$bundle['can_pickup']) {
                $in->addError("lines.$i", $bundle['name'] . ($delivery === 'ship' ? ' kan niet verzonden worden.' : ' kan niet afgehaald worden.'));
                continue;
            }
            $lines[$bundle['id']] = ['bundle' => $bundle, 'quantity' => $qty];
        }
        if ($lines === [] && is_array($data['lines'] ?? null) && $data['lines'] === []) {
            $in->addError('lines', 'Kies minstens één pakket.');
        }
        $in->validate();

        // Verzendkosten: één keer, de hoogste van de gekozen pakketten.
        $shipping = $delivery === 'ship' ? max(array_map(static fn (array $l): int => $l['bundle']['shipping_cents'], $lines)) : 0;
        $total = $shipping + array_sum(array_map(static fn (array $l): int => $l['bundle']['price_cents'] * $l['quantity'], $lines));
        $now = SystemClock::toDb($this->clock->now());
        $id = $this->db->transaction(function () use ($org, $userId, $delivery, $address, $phone, $note, $lines, $shipping, $total, $now): int {
            $this->db->query('INSERT INTO POS_hw_orders (organization_id, status, delivery, address, phone, shipping_cents, total_cents, note, created_by_user_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$org, 'ordered', $delivery, $delivery === 'ship' ? $address : null, $phone, $shipping, $total, $note, $userId, $now]);
            $id = (int) $this->db->pdo()->lastInsertId();
            foreach ($lines as $l) {
                $this->db->query('INSERT INTO POS_hw_order_lines (organization_id, order_id, bundle_id, name, quantity, unit_price_cents) VALUES (?, ?, ?, ?, ?, ?)',
                    [$org, $id, $l['bundle']['id'], $l['bundle']['name'], $l['quantity'], $l['bundle']['price_cents']]);
            }

            return $id;
        });
        try {
            $p = $this->payments->checkout($total, 'HorecaPOS hardware, bestelling ' . $id, ['organization_id' => $org, 'kind' => 'hw_order', 'id' => $id], 'hw-order-' . $org . '-' . $id);
        } catch (HttpException $e) {
            $this->db->query("UPDATE POS_hw_orders SET status = 'cancelled', cancelled_at = ? WHERE organization_id = ? AND id = ?", [$now, $org, $id]);
            throw $e;
        }
        $this->db->query('UPDATE POS_hw_orders SET mollie_payment_id = ? WHERE organization_id = ? AND id = ?', [$p['id'], $org, $id]);
        $this->audit->record($org, 'hardware.ordered', null, $userId, null, 'hw_order', $id, ['total_cents' => $total]);

        return ['id' => $id, 'checkout_url' => $p['checkout_url']];
    }

    /** Webhook of terugkeer: betaling bekijken bij Mollie en de bestelling bijwerken. */
    public function paymentChanged(array $p): void
    {
        $o = $this->db->query('SELECT * FROM POS_hw_orders WHERE mollie_payment_id = ?', [(string) $p['id']])->fetch();
        if ($o === false || $o['status'] !== 'ordered') {
            return; // onbekend of al verwerkt (webhook twee keer)
        }
        $org = (int) $o['organization_id'];
        $id = (int) $o['id'];
        $status = (string) ($p['status'] ?? 'open');
        $now = SystemClock::toDb($this->clock->now());
        if ($status === 'paid') {
            if ($this->db->query("UPDATE POS_hw_orders SET status = 'paid', paid_at = ? WHERE id = ? AND status = 'ordered'", [$now, $id])->rowCount() !== 1) {
                return;
            }
            $this->audit->record($org, 'hardware.paid', null, null, null, 'hw_order', $id, ['payment' => $p['id']]);
            $lines = $this->lines($org, $id);
            $invoiceLines = array_map(static fn (array $l): array => ['description' => 'Hardware: ' . $l['name'], 'quantity' => $l['quantity'], 'unit_price_cents' => $l['unit_price_cents']], $lines);
            if ((int) $o['shipping_cents'] > 0) {
                $invoiceLines[] = ['description' => 'Verzendkosten', 'quantity' => 1, 'unit_price_cents' => (int) $o['shipping_cents']];
            }
            $this->invoices->withLines($org, (string) $p['id'], 'Hardware, bestelling ' . $id, $invoiceLines);
            $summary = implode("\n", array_map(static fn (array $l): string => '- ' . $l['quantity'] . ' × ' . $l['name'], $lines));
            $this->payments->notifyOwners($org, 'HorecaPOS: bestelling ' . $id . ' betaald',
                "Bedankt! We hebben je betaling van " . HardwarePayments::eur((int) $o['total_cents']) . " ontvangen.\n\n$summary\n\n"
                . ($o['delivery'] === 'ship' ? "We verzenden zo snel mogelijk en mailen je het volgnummer.\n" : "We laten je weten wanneer je de bestelling kunt afhalen.\n")
                . "\nJe ziet de bestelling in Beheer → Toestellen → Hardware.\n");
            $this->payments->notifyPlatform('HorecaPOS: hardwarebestelling ' . $id . ' betaald',
                $this->payments->organizationName($org) . ' bestelde (' . ($o['delivery'] === 'ship' ? 'verzenden' : 'afhalen') . "):\n$summary\n\nTotaal: " . HardwarePayments::eur((int) $o['total_cents'])
                . "\n\nPlatformbeheer → Hardware → Bestellingen.\n");
        } elseif (in_array($status, ['failed', 'expired', 'canceled'], true)) {
            $this->db->query("UPDATE POS_hw_orders SET status = 'cancelled', cancelled_at = ? WHERE id = ? AND status = 'ordered'", [$now, $id]);
            $this->audit->record($org, 'hardware.payment_' . $status, null, null, null, 'hw_order', $id);
        }
    }

    /** Annuleren door de vereniging of platformbeheer, zolang er niets verzonden is. */
    public function cancel(int $org, int $id, ?int $userId): void
    {
        $o = $this->find($org, $id);
        if (!in_array($o['status'], ['ordered', 'paid'], true)) {
            throw HttpException::conflict('not_cancellable', 'Deze bestelling is al verzonden of geannuleerd.');
        }
        $now = SystemClock::toDb($this->clock->now());
        if ($this->db->query("UPDATE POS_hw_orders SET status = 'cancelled', cancelled_at = ? WHERE organization_id = ? AND id = ? AND status = ?", [$now, $org, $id, $o['status']])->rowCount() !== 1) {
            throw HttpException::conflict('not_cancellable', 'Deze bestelling is net gewijzigd. Vernieuw het scherm.');
        }
        if ($o['status'] === 'paid' && $o['mollie_payment_id'] !== null) {
            $this->payments->refund((string) $o['mollie_payment_id'], (int) $o['total_cents'], 'HorecaPOS hardware, bestelling ' . $id . ' geannuleerd');
            $this->payments->creditFor((string) $o['mollie_payment_id'], 'Bestelling ' . $id . ' geannuleerd');
            $this->payments->notifyOwners($org, 'HorecaPOS: bestelling ' . $id . ' geannuleerd',
                'De bestelling is geannuleerd. We storten ' . HardwarePayments::eur((int) $o['total_cents']) . " terug; dat duurt enkele werkdagen.\n");
        }
        $this->audit->record($org, 'hardware.cancelled', null, $userId, null, 'hw_order', $id);
    }

    /** Platformbeheer: verzonden (met volgnummer) of klaar om af te halen, en geleverd. */
    public function ship(int $id, ?string $tracking): void
    {
        $o = $this->findAny($id);
        if ($o['status'] !== 'paid') {
            throw HttpException::conflict('not_paid', 'Alleen een betaalde bestelling kan verzonden worden.');
        }
        $this->db->query("UPDATE POS_hw_orders SET status = 'shipped', shipped_at = ?, tracking = ? WHERE id = ? AND status = 'paid'", [SystemClock::toDb($this->clock->now()), $tracking, $id]);
        $org = (int) $o['organization_id'];
        $this->audit->record($org, 'hardware.shipped', null, null, null, 'hw_order', $id);
        $this->payments->notifyOwners($org, 'HorecaPOS: bestelling ' . $id . ($o['delivery'] === 'ship' ? ' verzonden' : ' klaar om af te halen'),
            ($o['delivery'] === 'ship' ? 'Je bestelling is onderweg.' . ($tracking !== null ? ' Volgnummer: ' . $tracking . '.' : '') : 'Je bestelling ligt klaar om af te halen.')
            . "\n\nTips om alles aan te sluiten staan in de help: Toestellen en printers.\n");
    }

    public function deliver(int $id): void
    {
        $o = $this->findAny($id);
        if ($o['status'] !== 'shipped') {
            throw HttpException::conflict('not_shipped', 'Alleen een verzonden bestelling kan geleverd zijn.');
        }
        $this->db->query("UPDATE POS_hw_orders SET status = 'delivered', delivered_at = ? WHERE id = ?", [SystemClock::toDb($this->clock->now()), $id]);
        $this->audit->record((int) $o['organization_id'], 'hardware.delivered', null, null, null, 'hw_order', $id);
    }

    /** @return list<array<string, mixed>> */
    public function forOrganization(int $org): array
    {
        return array_map(fn (array $o): array => $this->present($o),
            $this->db->query("SELECT * FROM POS_hw_orders WHERE organization_id = ? AND NOT (status = 'cancelled' AND paid_at IS NULL AND created_at < ?) ORDER BY id DESC LIMIT 50",
                [$org, SystemClock::toDb($this->clock->now()->modify('-2 days'))])->fetchAll());
    }

    /** @return list<array<string, mixed>> platformbeheer */
    public function all(): array
    {
        return array_map(fn (array $o): array => $this->present($o) + ['organization' => $o['org_name'], 'organization_id' => (int) $o['organization_id'], 'address' => $o['address'], 'phone' => $o['phone'], 'note' => $o['note']],
            $this->db->query("SELECT h.*, o.name AS org_name FROM POS_hw_orders h JOIN POS_organizations o ON o.id = h.organization_id
                               WHERE h.status <> 'cancelled' OR h.paid_at IS NOT NULL ORDER BY FIELD(h.status, 'paid', 'shipped', 'ordered', 'delivered', 'cancelled'), h.id DESC LIMIT 200")->fetchAll());
    }

    /** @param array<string, mixed> $o @return array<string, mixed> */
    private function present(array $o): array
    {
        return [
            'id' => (int) $o['id'], 'status' => $o['status'], 'delivery' => $o['delivery'], 'shipping_cents' => (int) $o['shipping_cents'],
            'total_cents' => (int) $o['total_cents'], 'tracking' => $o['tracking'], 'created_at' => $o['created_at'], 'paid_at' => $o['paid_at'],
            'shipped_at' => $o['shipped_at'], 'delivered_at' => $o['delivered_at'], 'cancelled_at' => $o['cancelled_at'],
            'lines' => $this->lines((int) $o['organization_id'], (int) $o['id']),
        ];
    }

    /** @return list<array{name: string, quantity: int, unit_price_cents: int}> */
    private function lines(int $org, int $id): array
    {
        return array_map(static fn (array $l): array => ['name' => (string) $l['name'], 'quantity' => (int) $l['quantity'], 'unit_price_cents' => (int) $l['unit_price_cents']],
            $this->db->query('SELECT name, quantity, unit_price_cents FROM POS_hw_order_lines WHERE organization_id = ? AND order_id = ? ORDER BY id', [$org, $id])->fetchAll());
    }

    /** @return array<string, mixed> */
    private function find(int $org, int $id): array
    {
        $o = $this->db->query('SELECT * FROM POS_hw_orders WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();

        return $o === false ? throw HttpException::notFound() : $o;
    }

    /** @return array<string, mixed> */
    private function findAny(int $id): array
    {
        $o = $this->db->query('SELECT * FROM POS_hw_orders WHERE id = ?', [$id])->fetch();

        return $o === false ? throw HttpException::notFound() : $o;
    }
}
