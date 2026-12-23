<?php

declare(strict_types=1);

namespace App\Modules\Club;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Modules\Analytics\Csv;
use App\Modules\Audit\AuditLogger;
use DateTimeImmutable;

/**
 * Sprint 9 (B2): evenementen (fuif, festival, drink, teambuilding, kwis …) met een eigen prijslijst,
 * kosten en een rapport met het resultaat. Hoogstens één evenement per vestiging is "actief": de
 * kassa's gebruiken dan de prijzen van het evenement en tickets krijgen het evenement mee.
 */
final class EventService
{
    public function __construct(
        private Database $db,
        private AuditLogger $audit,
        private ClockInterface $clock,
        private ?\App\Modules\Deposits\DepositService $deposits = null,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(int $org, int $loc): array
    {
        $rows = $this->db->query(
            "SELECT e.id, e.name, e.starts_on, e.ends_on, e.is_active, e.note,
                    (SELECT COUNT(*) FROM POS_tickets t WHERE t.organization_id = e.organization_id AND t.event_id = e.id AND t.ticket_type = 'sale') AS tickets
               FROM POS_events e WHERE e.organization_id = ? AND e.location_id = ? ORDER BY e.starts_on DESC, e.id DESC LIMIT 200",
            [$org, $loc],
        )->fetchAll();

        return array_map(fn (array $r): array => $this->cast($r) + ['tickets' => (int) $r['tickets']], $rows);
    }

    /** @return array<string, mixed> */
    public function show(int $org, int $loc, int $id): array
    {
        $e = $this->find($org, $loc, $id);
        $prices = $this->db->query(
            'SELECT ep.variant_id, ep.price_cents, v.name AS variant, v.price_cents AS normal_price_cents, p.name AS product, p.only_in_events
               FROM POS_event_prices ep JOIN POS_product_variants v ON v.organization_id = ep.organization_id AND v.id = ep.variant_id
               JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id
              WHERE ep.organization_id = ? AND ep.event_id = ? ORDER BY p.name, v.sort_order',
            [$org, $id],
        )->fetchAll();

        return $e + [
            'prices' => array_map(static fn (array $r): array => [
                'variant_id' => (int) $r['variant_id'], 'product' => $r['product'], 'variant' => $r['variant'],
                'price_cents' => $r['price_cents'] !== null ? (int) $r['price_cents'] : null, 'normal_price_cents' => (int) $r['normal_price_cents'],
                'only_in_events' => (bool) $r['only_in_events'],
            ], $prices),
            'costs' => $this->costs($org, $id),
        ];
    }

    /** @param array<string, mixed> $data */
    public function save(int $org, int $loc, ?int $id, int $userId, array $data): int
    {
        $in = new Input($data);
        $name = trim((string) $in->string('name', true, 100, 2));
        $starts = (string) $in->string('starts_on', true, 10);
        $ends = (string) ($in->string('ends_on', false, 10) ?? $starts);
        $note = $in->string('note', false, 500);
        $in->validate();
        foreach (['starts_on' => $starts, 'ends_on' => $ends] as $field => $d) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
            if ($parsed === false || $parsed->format('Y-m-d') !== $d) {
                throw ValidationException::field($field, 'Datum als JJJJ-MM-DD.');
            }
        }
        if ($ends < $starts) {
            throw ValidationException::field('ends_on', 'De einddatum ligt vóór de begindatum.');
        }
        if ($id === null) {
            $this->db->query('INSERT INTO POS_events (organization_id, location_id, name, starts_on, ends_on, note, created_by_user_id) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$org, $loc, $name, $starts, $ends, $note, $userId]);
            $id = (int) $this->db->pdo()->lastInsertId();
        } else {
            $this->find($org, $loc, $id);
            $this->db->query('UPDATE POS_events SET name = ?, starts_on = ?, ends_on = ?, note = ? WHERE organization_id = ? AND id = ?', [$name, $starts, $ends, $note, $org, $id]);
        }
        $this->audit->record($org, 'event.saved', $loc, $userId, null, 'event', $id, ['name' => $name, 'starts_on' => $starts, 'ends_on' => $ends]);

        return $id;
    }

    /** Actief zetten (een ander actief evenement in deze vestiging stopt) of stoppen. */
    public function activate(int $org, int $loc, int $id, int $userId, bool $active): void
    {
        $this->find($org, $loc, $id);
        $this->db->transaction(function () use ($org, $loc, $id, $userId, $active): void {
            if ($active) {
                $this->db->query('UPDATE POS_events SET is_active = 0 WHERE organization_id = ? AND location_id = ? AND is_active = 1 AND id <> ?', [$org, $loc, $id]);
            }
            $this->db->query('UPDATE POS_events SET is_active = ? WHERE organization_id = ? AND id = ?', [(int) $active, $org, $id]);
            $this->bumpCatalog($org);
            $this->audit->record($org, $active ? 'event.activated' : 'event.deactivated', $loc, $userId, null, 'event', $id);
        });
    }

    /**
     * Prijslijst vervangen: [{variant_id, price_cents|null}]. null = gewone prijs, maar wel op de lijst
     * (nodig voor producten die alleen tijdens evenementen te koop zijn).
     *
     * @param array<string, mixed> $data
     */
    public function savePrices(int $org, int $loc, int $id, int $userId, array $data): void
    {
        $e = $this->find($org, $loc, $id);
        $raw = (new Input($data))->list('prices', true, 500) ?? [];
        $rows = [];
        foreach ($raw as $i => $p) {
            $in = new Input(is_array($p) ? $p : []);
            $variantId = (int) $in->int('variant_id', true, 1);
            $price = $in->int('price_cents', false, 0, 10_000_000);
            try {
                $in->validate();
            } catch (ValidationException $ex) {
                throw ValidationException::field("prices.$i", 'Ongeldige regel.');
            }
            if ($this->db->query('SELECT 1 FROM POS_product_variants WHERE organization_id = ? AND id = ?', [$org, $variantId])->fetchColumn() === false) {
                throw ValidationException::field("prices.$i.variant_id", 'Onbekend product.');
            }
            $rows[$variantId] = $price;
        }
        $this->db->transaction(function () use ($org, $loc, $id, $userId, $rows, $e): void {
            $this->db->query('DELETE FROM POS_event_prices WHERE organization_id = ? AND event_id = ?', [$org, $id]);
            foreach ($rows as $variantId => $price) {
                $this->db->query('INSERT INTO POS_event_prices (organization_id, event_id, variant_id, price_cents) VALUES (?, ?, ?, ?)', [$org, $id, $variantId, $price]);
            }
            if ($e['is_active']) {
                $this->bumpCatalog($org);
            }
            $this->audit->record($org, 'event.prices_saved', $loc, $userId, null, 'event', $id, ['count' => count($rows)]);
        });
    }

    /** @param array<string, mixed> $data */
    public function addCost(int $org, int $loc, int $id, int $userId, array $data): int
    {
        $this->find($org, $loc, $id);
        $in = new Input($data);
        $amount = (int) $in->int('amount_cents', true, 1, 10_000_000);
        $description = trim((string) $in->string('description', true, 120, 2));
        $in->validate();
        $this->db->query('INSERT INTO POS_event_costs (organization_id, event_id, amount_cents, description, created_by_user_id, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$org, $id, $amount, $description, $userId, SystemClock::toDb($this->clock->now())]);
        $costId = (int) $this->db->pdo()->lastInsertId();
        $this->audit->record($org, 'event.cost_added', $loc, $userId, null, 'event', $id, ['amount_cents' => $amount, 'description' => $description]);

        return $costId;
    }

    public function deleteCost(int $org, int $loc, int $id, int $costId, int $userId): void
    {
        $this->find($org, $loc, $id);
        $cost = $this->db->query('SELECT amount_cents, description FROM POS_event_costs WHERE organization_id = ? AND event_id = ? AND id = ?', [$org, $id, $costId])->fetch();
        if ($cost === false) {
            throw HttpException::notFound();
        }
        $this->db->query('DELETE FROM POS_event_costs WHERE organization_id = ? AND id = ?', [$org, $costId]);
        $this->audit->record($org, 'event.cost_deleted', $loc, $userId, null, 'event', $id, ['amount_cents' => (int) $cost['amount_cents'], 'description' => $cost['description']]);
    }

    public function delete(int $org, int $loc, int $id, int $userId): void
    {
        $e = $this->find($org, $loc, $id);
        $used = $this->db->query('SELECT (SELECT COUNT(*) FROM POS_tickets WHERE organization_id = ? AND event_id = ?) + (SELECT COUNT(*) FROM POS_cash_movements WHERE organization_id = ? AND event_id = ?)', [$org, $id, $org, $id])->fetchColumn();
        if ($e['is_active'] || (int) $used > 0) {
            throw HttpException::conflict('event_in_use', 'Dit evenement is actief of heeft al tickets of kasbewegingen; het kan niet verwijderd worden.');
        }
        $this->db->query('DELETE FROM POS_events WHERE organization_id = ? AND id = ?', [$org, $id]);
        $this->audit->record($org, 'event.deleted', $loc, $userId, null, 'event', $id, ['name' => $e['name']]);
    }

    /**
     * Rapport: omzet per product, voorverkoop drankkaarten, ontvangsten per betaalwijze, vakjes,
     * kosten (lade + facturen) en resultaat = omzet − kosten.
     *
     * @return array<string, mixed>
     */
    public function report(int $org, int $loc, int $id): array
    {
        $e = $this->find($org, $loc, $id);
        $products = array_map(static fn (array $r): array => [
            'product' => trim($r['product_name'] . ' ' . ($r['variant_name'] ?? '')), 'quantity' => (int) $r['q'], 'total_cents' => (int) $r['t'],
            'prepaid' => (bool) $r['is_prepaid'], 'deposit' => (bool) $r['is_deposit'], 'price_source' => $r['price_source'],
        ], $this->db->query(
            "SELECT tl.product_name, tl.variant_name, ol.is_prepaid, ol.is_deposit, ol.price_source,
                    SUM(IF(t.ticket_type = 'refund', -tl.quantity, tl.quantity)) q, SUM(IF(t.ticket_type = 'refund', -tl.total_cents, tl.total_cents)) t
               FROM POS_ticket_lines tl JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id
               JOIN POS_order_lines ol ON ol.organization_id = tl.organization_id AND ol.id = tl.order_line_id
              WHERE t.organization_id = ? AND t.event_id = ? AND t.ticket_type IN ('sale', 'refund')
              GROUP BY tl.product_name, tl.variant_name, ol.is_prepaid, ol.is_deposit, ol.price_source ORDER BY t DESC",
            [$org, $id],
        )->fetchAll());
        $revenue = 0;
        $prepaid = 0;
        foreach ($products as $p) {
            if ($p['prepaid']) {
                $prepaid += $p['total_cents'];
            } elseif ($p['deposit']) {
                continue; // Sprint 23: waarborg, apart hieronder
            } else {
                $revenue += $p['total_cents'];
            }
        }
        $payments = [];
        foreach ($this->db->query(
            "SELECT p.method, SUM(IF(t.ticket_type = 'refund', -p.amount_cents, p.amount_cents)) a, SUM(IF(t.ticket_type = 'refund', -COALESCE(p.tokens, 0), COALESCE(p.tokens, 0))) tk, SUM(p.tip_cents) tip
               FROM POS_ticket_payments p JOIN POS_tickets t ON t.organization_id = p.organization_id AND t.id = p.ticket_id
              WHERE t.organization_id = ? AND t.event_id = ? AND t.ticket_type IN ('sale', 'refund') GROUP BY p.method ORDER BY p.method",
            [$org, $id],
        )->fetchAll() as $r) {
            $payments[] = ['method' => $r['method'], 'amount_cents' => (int) $r['a'], 'tips_cents' => (int) $r['tip']] + ($r['method'] === 'tokens' ? ['tokens' => (int) $r['tk']] : []);
        }
        $tickets = (int) $this->db->query("SELECT COUNT(*) FROM POS_tickets WHERE organization_id = ? AND event_id = ? AND ticket_type = 'sale'", [$org, $id])->fetchColumn();
        $drawer = array_map(static fn (array $r): array => [
            'source' => 'lade', 'description' => (string) $r['reason'] . ($r['category'] !== null ? ' (' . $r['category'] . ')' : ''), 'amount_cents' => -(int) $r['amount_cents'], 'at' => $r['created_at'],
        ], $this->db->query(
            "SELECT m.amount_cents, m.reason, m.created_at, c.name AS category FROM POS_cash_movements m
               LEFT JOIN POS_cash_categories c ON c.organization_id = m.organization_id AND c.id = m.category_id
              WHERE m.organization_id = ? AND m.event_id = ? AND m.type = 'paid_out' ORDER BY m.id",
            [$org, $id],
        )->fetchAll());
        $invoices = array_map(static fn (array $c): array => ['source' => 'factuur', 'description' => $c['description'], 'amount_cents' => $c['amount_cents'], 'at' => $c['created_at']], $this->costs($org, $id));
        $costs = array_merge($drawer, $invoices);
        $totalCosts = array_sum(array_column($costs, 'amount_cents'));
        // Sprint 23: waarborgen tijdens het evenement; afgeboekte (niet teruggebrachte) zijn inkomsten.
        $deposits = $this->deposits?->overview($org, $loc, $id);
        $depositIncome = (int) ($deposits['totals']['written_off_cents'] ?? 0);
        if ($deposits !== null) {
            $deposits['items'] = array_values(array_filter($deposits['items'], static fn (array $i): bool => $i['issued_qty'] !== 0 || $i['returned_qty'] !== 0 || $i['written_off_qty'] !== 0));
            unset($deposits['recent']);
        }

        return [
            'event' => $e,
            'tickets' => $tickets,
            'revenue_cents' => $revenue,
            'prepaid_cents' => $prepaid,
            'products' => $products,
            'payments' => $payments,
            'costs' => $costs,
            'costs_cents' => $totalCosts,
            'result_cents' => $revenue + $depositIncome - $totalCosts,
        ] + ($deposits !== null && $deposits['items'] !== [] ? ['deposits' => $deposits, 'deposit_income_cents' => $depositIncome] : []);
    }

    /** @param array<string, mixed> $r */
    public function reportCsv(array $r): string
    {
        $names = ['cash' => 'Cash', 'card' => 'Kaart', 'voucher' => 'Bon', 'other' => 'Overige', 'tokens' => 'Drankkaart (vakjes, geen ontvangst)'];
        $e = $r['event'];
        $rows = [['Evenement', $e['name']], ['Van', $e['starts_on']], ['Tot', $e['ends_on']], ['Tickets', $r['tickets']], [],
            ['Omzet', Csv::eur($r['revenue_cents'])], ['Kosten', Csv::eur($r['costs_cents'])], ['Resultaat (omzet - kosten)', Csv::eur($r['result_cents'])],
            ['Voorverkoop drankkaarten (geen omzet)', Csv::eur($r['prepaid_cents'])], [], ['Product', 'Aantal', 'Bedrag', 'Prijs']];
        foreach ($r['products'] as $p) {
            $rows[] = [$p['product'] . ($p['prepaid'] ? ' (drankkaart)' : (($p['deposit'] ?? false) ? ' (waarborg)' : '')), $p['quantity'], Csv::eur($p['total_cents']), ['event' => 'evenementprijs', 'member' => 'ledenprijs'][$p['price_source']] ?? 'gewoon'];
        }
        $rows[] = [];
        if (!empty($r['deposits'])) {
            $rows[] = ['Waarborg', 'Uitgegeven', 'Terug', 'Afgeboekt', 'Nog buiten', 'Bedrag nog buiten'];
            foreach ($r['deposits']['items'] as $i) {
                $rows[] = [$i['name'], $i['issued_qty'], $i['returned_qty'], $i['written_off_qty'], $i['outstanding_qty'], Csv::eur($i['outstanding_cents'])];
            }
            $rows[] = ['Afgeboekt (inkomsten, in het resultaat)', '', '', '', '', Csv::eur($r['deposit_income_cents'])];
            $rows[] = [];
        }
        $rows[] = ['Betaalwijze', 'Bedrag', 'Vakjes', 'Fooien'];
        foreach ($r['payments'] as $p) {
            $rows[] = [$names[$p['method']] ?? $p['method'], Csv::eur($p['amount_cents']), $p['tokens'] ?? '', Csv::eur($p['tips_cents'])];
        }
        $rows[] = [];
        $rows[] = ['Kosten', 'Bron', 'Bedrag'];
        foreach ($r['costs'] as $c) {
            $rows[] = [$c['description'], $c['source'], Csv::eur($c['amount_cents'])];
        }

        return Csv::build($rows);
    }

    /** @return array<string, mixed> */
    private function find(int $org, int $loc, int $id): array
    {
        $r = $this->db->query('SELECT id, name, starts_on, ends_on, is_active, note FROM POS_events WHERE organization_id = ? AND location_id = ? AND id = ?', [$org, $loc, $id])->fetch();
        if ($r === false) {
            throw HttpException::notFound();
        }

        return $this->cast($r);
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private function cast(array $r): array
    {
        return ['id' => (int) $r['id'], 'name' => $r['name'], 'starts_on' => $r['starts_on'], 'ends_on' => $r['ends_on'], 'is_active' => (bool) $r['is_active'], 'note' => $r['note']];
    }

    /** @return list<array{id: int, amount_cents: int, description: string, created_at: string}> */
    private function costs(int $org, int $id): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'amount_cents' => (int) $r['amount_cents'], 'description' => $r['description'], 'created_at' => $r['created_at']],
            $this->db->query('SELECT id, amount_cents, description, created_at FROM POS_event_costs WHERE organization_id = ? AND event_id = ? ORDER BY id', [$org, $id])->fetchAll());
    }

    private function bumpCatalog(int $org): void
    {
        $this->db->query('UPDATE POS_organizations SET catalog_version = catalog_version + 1 WHERE id = ?', [$org]); // kassa's laden de prijzen opnieuw
    }
}
