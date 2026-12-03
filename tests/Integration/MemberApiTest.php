<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use App\Services\Tasks\TaskRunner;
use Tests\Support\TestClient;

/**
 * Sprint 12: ledenbeheer (Q1–Q7). Het is 11/11/2026 12:00 (testklok); seizoen tot 31/08.
 * Pils € 2,00 = 2 vakjes (lid € 1,50), Drankkaart 20 € 20,00, Lidgeld € 25,00, vakje = € 1,00.
 */
final class MemberApiTest extends ApiTestCase
{
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;
    /** @var array<string, int> */
    private array $ids = [];

    private function setUpClub(): void
    {
        $this->o = $this->bootstrapOrganization('VC De Hoek');
        $this->owner = $this->login('eigenaar@example.test');
        $o = $this->owner;
        $o->json('PUT', '/api/v1/organization/settings', ['vat_regime' => 'exempt']);
        $o->json('PUT', $this->q('/api/v1/club/settings'), ['token_value_cents' => 100, 'member_prices_enabled' => true]);
        $cat = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken'])['data']['id'];
        $club = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Club'])['data']['id'];
        $bar = (int) $this->db->query("SELECT id FROM POS_production_areas WHERE organization_id = ? AND name = 'Bar'", [$this->o['org']])->fetchColumn();
        foreach ([
            ['Pils', $cat, $bar, ['price_cents' => 200, 'token_count' => 2, 'member_price_cents' => 150], []],
            ['Drankkaart 20', $club, null, ['price_cents' => 2000], ['is_token_card' => true]],
            ['Lidgeld', $club, null, ['price_cents' => 2500], ['is_membership' => true]],
        ] as [$name, $c, $area, $variant, $extra]) {
            $o->json('POST', '/api/v1/catalog/products', ['category_id' => $c, 'production_area_id' => $area, 'name' => $name, 'variants' => [$variant]] + $extra);
            self::assertSame(201, $o->status(), $name . ' ' . $o->last->content());
        }
        foreach ($this->db->query('SELECT p.name, v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE v.organization_id = ?', [$this->o['org']])->fetchAll() as $r) {
            $this->ids[strtolower($r['name'])] = (int) $r['id'];
        }
        $this->ids['waiter'] = $this->createUser($this->o['org'], $this->o['location'], 'waiter', 'Tom', null, '4826');
        $this->ids['manager'] = $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Penningmeester', 'pm@example.test', '593712', true);
    }

    private function q(string $path): string
    {
        return $path . (str_contains($path, '?') ? '&' : '?') . 'location_id=' . $this->o['location'];
    }

    private function member(string $first, string $last, array $extra = []): array
    {
        $m = $this->owner->json('POST', '/api/v1/members', ['first_name' => $first, 'last_name' => $last] + $extra)['data']['member'] ?? null;
        self::assertSame(201, $this->owner->status(), $this->owner->last->content());

        return $m;
    }

    private function device(): TestClient
    {
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Toog', 'type' => 'tablet'])['data']['pairing_code'];
        $d = $this->client('192.0.2.83');
        $d->json('POST', '/api/v1/device/pair', ['code' => $code]);
        $this->as($d, 'manager');
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);

        return $d;
    }

    private function as(TestClient $d, string $who): void
    {
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids[$who], 'pin' => ['waiter' => '4826', 'manager' => '593712'][$who]]);
        self::assertSame(200, $d->status(), "Aanmelden als $who");
    }

    /** @param array<string, int> $items */
    private function order(TestClient $d, array $items, array $meta = []): array
    {
        $lines = [];
        foreach ($items as $v => $q) {
            $lines[] = ['variant_id' => $this->ids[$v], 'quantity' => $q];
        }

        return $d->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'] + $meta, 'lines' => $lines])['data'] ?? [];
    }

    private function pay(TestClient $d, array $order, array $payments): array
    {
        $lines = [];
        foreach ($order['sends'] as $s) {
            foreach ($s['lines'] as $l) {
                $lines[] = ['order_line_id' => $l['id'], 'quantity' => $l['quantity']];
            }
        }

        return $d->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => $lines, 'payments' => $payments])['data'] ?? [];
    }

    private function balance(int $id): int
    {
        return (int) $this->db->query('SELECT token_balance FROM POS_members WHERE id = ?', [$id])->fetchColumn();
    }

    // ---------------------------------------------------------------- Q1/Q2 beheer

    public function testManageMembersSearchLeaveAnonymizeAndOnlyWithPermission(): void
    {
        $this->setUpClub();
        $jan = $this->member('Jan', 'Peeters', ['email' => 'Jan@Example.test', 'valid_until' => '2027-08-31', 'birth_year' => 1990]);
        self::assertSame([1, 'jan@example.test', true, false], [$jan['number'], $jan['email'], $jan['valid'], $jan['has_card']]);
        $an = $this->member('An', 'Claes', ['number' => 42]);
        self::assertSame([42, false], [$an['number'], $an['valid']], 'Zonder lid tot: geen geldig lid');
        $this->owner->json('POST', '/api/v1/members', ['first_name' => 'X', 'last_name' => 'Y', 'number' => 42]);
        self::assertSame(422, $this->owner->status());
        $this->owner->json('POST', '/api/v1/members', ['first_name' => 'X', 'last_name' => 'Y', 'valid_until' => '31-08-2027']);
        self::assertSame(422, $this->owner->status());
        self::assertSame(43, $this->member('Piet', 'Janssens')['number'], 'Volgend nummer na het hoogste');

        $list = fn (string $qs): array => array_column($this->owner->json('GET', '/api/v1/members?' . $qs)['data']['members'], 'last_name');
        self::assertSame(['Claes', 'Janssens', 'Peeters'], $list('filter=all'));
        self::assertSame(['Peeters'], $list('filter=valid'));
        self::assertSame(['Janssens', 'Peeters'], $list('q=jan'), 'Zoeken op voornaam of naam');
        self::assertSame(['Claes'], $list('q=42'));

        $this->owner->json('POST', '/api/v1/members/' . $an['id'] . '/leave');
        self::assertSame(['Claes', 'Janssens'], $list('filter=expired'));
        $this->owner->json('POST', '/api/v1/members/' . $an['id'] . '/anonymize');
        $row = $this->db->query('SELECT first_name, last_name, email, status FROM POS_members WHERE id = ?', [$an['id']])->fetch(\PDO::FETCH_NUM);
        self::assertSame(['Geanonimiseerd', 'lid 42', null, 'anonymized'], $row);
        self::assertNotContains('lid 42', $list('filter=all'));
        self::assertContains('member.anonymized', $this->auditActions($this->o['org']));

        // Bediening zonder club.manage: geen toegang; een manager wel.
        $this->createUser($this->o['org'], $this->o['location'], 'waiter', 'Kelner', 'kelner@example.test', '1357', true);
        $k = $this->login('kelner@example.test', self::PASSWORD, '198.51.100.31');
        $k->json('GET', '/api/v1/members');
        self::assertContains($k->status(), [401, 403], 'Bediening heeft geen toegang tot Beheer');
        $pm = $this->login('pm@example.test', self::PASSWORD, '198.51.100.32');
        $pm->json('GET', '/api/v1/members');
        self::assertSame(200, $pm->status());
    }

    public function testCsvImportPreviewThenApplyAndExport(): void
    {
        $this->setUpClub();
        $this->member('Jan', 'Peeters', ['number' => 7]);
        $csv = "Lidnummer;Voornaam;Naam;E-mail;Lid tot\n7;Jan;Peeters;jan@example.test;31/08/2027\n8;Els;Maes;;31/08/2027\n9;;Geen voornaam;;\n8;Dubbel;Nummer;;\n";
        $r = $this->owner->json('POST', '/api/v1/members/import', ['csv' => $csv])['data'];
        self::assertSame(2, $r['count']);
        self::assertCount(2, $r['errors']);
        self::assertSame(['bijwerken', 'nieuw'], array_column($r['rows'], 'action'));
        $this->owner->json('POST', '/api/v1/members/import', ['csv' => $csv, 'apply' => true]);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_members')->fetchColumn(), 'Met fouten wordt niets ingelezen');

        $ok = "voornaam,naam,lidnummer,lid tot\nJan,Peeters,7,31/08/2027\nEls,Maes,8,2027-08-31\n";
        $r = $this->owner->json('POST', '/api/v1/members/import', ['csv' => "\xEF\xBB\xBF" . $ok, 'apply' => true])['data'];
        self::assertSame([1, 1, []], [$r['created'], $r['updated'], $r['errors']]);
        self::assertSame('2027-08-31', $this->db->query('SELECT valid_until FROM POS_members WHERE number = 7')->fetchColumn());

        $this->owner->json('GET', '/api/v1/members/export');
        $out = $this->owner->last->content();
        self::assertStringStartsWith("\xEF\xBB\xBFLidnummer;Voornaam;Naam;", $out);
        self::assertStringContainsString("8;Els;Maes;;;;2026-11-11;2027-08-31;actief;0\r\n", $out);
    }

    // ---------------------------------------------------------------- Q3/Q4 kassa

    public function testPosSearchScanCardAndMemberPriceOnlyForValidMembers(): void
    {
        $this->setUpClub();
        $jan = $this->member('Jan', 'Peeters', ['valid_until' => '2027-08-31']);
        $old = $this->member('Oud', 'Lid', ['valid_until' => '2026-08-31']);
        $card = $this->owner->json('POST', '/api/v1/members/cards', ['ids' => [$jan['id']]])['data']['cards'][0];
        self::assertStringStartsWith('data:image/', $card['qr']);
        $code = $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(\App\Modules\Members\MemberService::class)->cards($this->o['org'], $this->o['owner'], [$jan['id']]);
        self::assertSame($card['qr'], $code[0]['qr'], 'Opnieuw afdrukken: dezelfde code');
        $raw = (string) $this->db->query('SELECT card_token_hash FROM POS_members WHERE id = ?', [$jan['id']])->fetchColumn();
        self::assertSame(64, strlen($raw), 'Alleen de hash om op te zoeken');

        $d = $this->device();
        $this->as($d, 'waiter');
        $found = $d->json('GET', '/api/v1/pos/members?q=pee')['data']['members'];
        self::assertSame([['id' => $jan['id'], 'number' => 1, 'name' => 'Jan P.', 'valid_until' => '2027-08-31', 'valid' => true]], $found, 'Kort: geen volledige naam of e-mail');
        // De QR-code bevat een willekeurige code; scannen = zoeken met die code.
        $service = $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(\App\Modules\Members\MemberService::class);
        $secret = (new \ReflectionMethod($service, 'find'))->invoke($service, $this->o['org'], $jan['id'])['card_token_encrypted'];
        $plain = $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(\App\Services\Security\SecretBox::class)->decrypt((string) base64_decode((string) $secret, true), 'members.card');
        self::assertSame([$jan['id']], array_column($d->json('GET', '/api/v1/pos/members?q=' . urlencode($plain))['data']['members'], 'id'));
        self::assertSame([], $d->json('GET', '/api/v1/pos/members?q=' . urlencode('HPM1.vals'))['data']['members']);
        $this->owner->json('POST', '/api/v1/members/' . $jan['id'] . '/card');
        self::assertSame([], $d->json('GET', '/api/v1/pos/members?q=' . urlencode($plain))['data']['members'], 'Nieuwe kaart: de oude werkt niet meer');

        // Geldig lid → ledenprijs; verlopen lid → gekoppeld, maar gewone prijs.
        $o = $this->order($d, ['pils' => 1], ['member_id' => $jan['id']]);
        self::assertSame([150, 'member', 'Jan P.', true], [$o['sends'][0]['lines'][0]['unit_price_cents'], $o['sends'][0]['lines'][0]['price_source'], $o['member']['name'], $o['is_member']]);
        $o2 = $this->order($d, ['pils' => 1]);
        $v = $d->json('POST', '/api/v1/pos/orders/' . $o2['uuid'] . '/member', ['member_id' => $old['id']])['data'];
        self::assertSame([false, false], [$v['is_member'], $v['member']['valid']]);
        $t = $this->pay($d, $this->order($d, ['pils' => 1], ['member_id' => $jan['id']]), [['method' => 'cash', 'tendered_cents' => 200]]);
        self::assertSame(1, $t['member_number'], 'Op het ticket alleen het lidnummer');

        // "Lid kiezen verplicht": geen anonieme ledenprijs meer.
        $this->owner->json('PUT', '/api/v1/members/settings', ['members_required' => true, 'season_end' => '08-31', 'digital_tokens' => false]);
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        $d->json('POST', '/api/v1/pos/orders/' . $o2['uuid'] . '/member', ['is_member' => true]);
        self::assertSame(['member_required', 409], [json_decode($d->last->content(), true)['error']['code'], $d->status()]);
        $this->owner->json('PUT', '/api/v1/members/settings', ['members_required' => true, 'season_end' => '02-30', 'digital_tokens' => false]);
        self::assertSame(422, $this->owner->status());

        // Lid aanmaken aan de kassa: alleen met members.register (manager), niet de bediening.
        $d->json('POST', '/api/v1/pos/members', ['first_name' => 'Nieuw', 'last_name' => 'Lid']);
        self::assertSame(403, $d->status());
        $this->as($d, 'manager');
        $n = $d->json('POST', '/api/v1/pos/members', ['first_name' => 'Nieuw', 'last_name' => 'Lid'])['data']['member'];
        self::assertSame(201, $d->status());
        self::assertSame(['Nieuw L.', false], [$n['name'], $n['valid']]);
    }

    // ---------------------------------------------------------------- Q5 lidgeld

    public function testMembershipFeeExtendsToSeasonEndAndRefundRevertsIt(): void
    {
        $this->setUpClub();
        $d = $this->device();
        $nieuw = $this->member('Els', 'Maes');
        $o = $this->order($d, ['lidgeld' => 1]);
        $this->pay($d, $o, [['method' => 'cash', 'tendered_cents' => 2500]]);
        self::assertSame(422, $d->status(), 'Lidgeld zonder lid');

        $o = $this->order($d, ['lidgeld' => 1], ['member_id' => $nieuw['id']]);
        $t = $this->pay($d, $o, [['method' => 'cash', 'tendered_cents' => 2500]]);
        self::assertSame(201, $d->status(), $d->last->content());
        // 11/11/2026: het lopende seizoen eindigt op 31/08/2027 (meer dan 60 dagen weg).
        self::assertSame('2027-08-31', $this->db->query('SELECT valid_until FROM POS_members WHERE id = ?', [$nieuw['id']])->fetchColumn());
        // Nog eens betalen terwijl geldig: het volgende seizoen.
        $t2 = $this->pay($d, $this->order($d, ['lidgeld' => 1], ['member_id' => $nieuw['id']]), [['method' => 'cash', 'tendered_cents' => 2500]]);
        self::assertSame('2028-08-31', $this->db->query('SELECT valid_until FROM POS_members WHERE id = ?', [$nieuw['id']])->fetchColumn());

        // Terugbetalen (laatste lidgeld): terug naar 31/08/2027. Het eerste terugbetalen verandert niets meer aan de datum.
        $d->json('POST', '/api/v1/pos/tickets/' . $t2['id'] . '/refund', ['ticket_uuid' => Uuid::v7(), 'method' => 'cash', 'reason' => 'Dubbel betaald']);
        self::assertSame(201, $d->status(), $d->last->content());
        self::assertSame('2027-08-31', $this->db->query('SELECT valid_until FROM POS_members WHERE id = ?', [$nieuw['id']])->fetchColumn());
        self::assertSame([1, 2500], array_map('intval', $this->db->query('SELECT COUNT(*), SUM(amount_cents) FROM POS_member_fees WHERE refunded_at IS NULL')->fetch(\PDO::FETCH_NUM)));
        self::assertContains('member.fee_refunded', $this->auditActions($this->o['org']));
        self::assertSame(1, $t['member_number']);

        // Vroeg hernieuwen (juli): telt voor het volgende seizoen.
        $service = $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(\App\Modules\Members\MemberService::class);
        self::assertSame('2028-08-31', $service->feeValidUntil($this->o['org'], '2027-07-15', null));
        self::assertSame('2027-08-31', $service->feeValidUntil($this->o['org'], '2027-03-01', '2026-08-31'));
        self::assertSame('2028-02-29', $service->seasonEndOnOrAfter('02-29', new \DateTimeImmutable('2027-03-01')), 'Schrikkeljaar');
        self::assertSame('2027-02-28', $service->seasonEndOnOrAfter('02-29', new \DateTimeImmutable('2027-01-01')));
    }

    // ---------------------------------------------------------------- Q6 digitale drankkaart

    public function testDigitalTokenCardTopUpPayNeverNegativeAndRefunds(): void
    {
        $this->setUpClub();
        $this->owner->json('PUT', '/api/v1/members/settings', ['members_required' => false, 'season_end' => '08-31', 'digital_tokens' => true]);
        $jan = $this->member('Jan', 'Peeters', ['valid_until' => '2027-08-31']);
        $d = $this->device();

        // Zonder lid: met het saldo betalen kan niet.
        $o = $this->order($d, ['pils' => 1]);
        $this->pay($d, $o, [['method' => 'tokens', 'amount_cents' => 200, 'from_balance' => true]]);
        self::assertSame(422, $d->status());

        // Drankkaart van € 20 voor het lid: 20 vakjes op het saldo (voorverkoop, cash ontvangen).
        $card = $this->pay($d, $this->order($d, ['drankkaart 20' => 1], ['member_id' => $jan['id']]), [['method' => 'cash', 'tendered_cents' => 2000]]);
        self::assertSame(201, $d->status(), $d->last->content());
        self::assertSame(20, $this->balance($jan['id']));

        // 2 pils aan ledenprijs (€ 3,00) = 4 vakjes van het saldo.
        $o = $this->order($d, ['pils' => 2], ['member_id' => $jan['id']]);
        self::assertSame(20, $o['member']['token_balance'], 'Saldo zichtbaar op de bestelling');
        $t = $this->pay($d, $o, [['method' => 'tokens', 'amount_cents' => 300, 'from_balance' => true]]);
        self::assertSame(201, $d->status(), $d->last->content());
        self::assertSame(16, $this->balance($jan['id']));
        self::assertSame([['method' => 'tokens', 'tokens' => 4, 'from_balance' => true]], array_map(static fn (array $p): array => array_intersect_key($p, array_flip(['method', 'tokens', 'from_balance'])), $t['payments']));

        // Te weinig saldo: geen ticket, niets afgeschreven (ook niet als het saldo intussen daalde).
        $this->db->query('UPDATE POS_members SET token_balance = 3 WHERE id = ?', [$jan['id']]);
        $tickets = (int) $this->db->query('SELECT COUNT(*) FROM POS_tickets')->fetchColumn();
        $o = $this->order($d, ['pils' => 2], ['member_id' => $jan['id']]);
        $this->pay($d, $o, [['method' => 'tokens', 'amount_cents' => 300, 'from_balance' => true]]);
        self::assertSame(['balance_insufficient', 409], [json_decode($d->last->content(), true)['error']['code'], $d->status()]);
        self::assertSame([3, $tickets], [$this->balance($jan['id']), (int) $this->db->query('SELECT COUNT(*) FROM POS_tickets')->fetchColumn()]);
        $this->db->query('UPDATE POS_members SET token_balance = 16 WHERE id = ?', [$jan['id']]);

        // Terugbetalen in vakjes: terug op het saldo. De drankkaart terugbetalen: 20 vakjes eraf.
        $d->json('POST', '/api/v1/pos/tickets/' . $t['id'] . '/refund', ['ticket_uuid' => Uuid::v7(), 'method' => 'tokens', 'reason' => 'Verkeerd getikt']);
        self::assertSame(201, $d->status(), $d->last->content());
        self::assertSame(20, $this->balance($jan['id']));
        $d->json('POST', '/api/v1/pos/tickets/' . $card['id'] . '/refund', ['ticket_uuid' => Uuid::v7(), 'method' => 'cash', 'reason' => 'Kaart terug']);
        self::assertSame(201, $d->status(), $d->last->content());
        self::assertSame(0, $this->balance($jan['id']));
        $kinds = $this->db->query('SELECT kind, tokens FROM POS_member_token_movements ORDER BY id')->fetchAll(\PDO::FETCH_NUM);
        self::assertSame([['topup', 20], ['payment', -4], ['refund', 4], ['refund', -20]], array_map(static fn (array $r): array => [$r[0], (int) $r[1]], $kinds));

        // Correctie door de beheerder (bv. een papieren kaart met 7 vakjes omzetten), met reden.
        $this->owner->json('POST', '/api/v1/members/' . $jan['id'] . '/tokens', ['tokens' => 7, 'reason' => 'Papieren kaart omgezet']);
        self::assertSame(7, $this->balance($jan['id']));
        $this->owner->json('POST', '/api/v1/members/' . $jan['id'] . '/tokens', ['tokens' => -8, 'reason' => 'Te veel']);
        self::assertSame(409, $this->owner->status());
        // Anonimiseren met saldo: geweigerd.
        $this->owner->json('POST', '/api/v1/members/' . $jan['id'] . '/anonymize');
        self::assertSame(409, $this->owner->status());
        $show = $this->owner->json('GET', '/api/v1/members/' . $jan['id'])['data'];
        self::assertSame(['correction', 7, 7], [$show['movements'][0]['kind'], $show['movements'][0]['tokens'], $show['movements'][0]['balance_after']]);
    }

    // ---------------------------------------------------------------- bewaartermijn en rapport

    public function testRetentionAnonymizesAfterTwoYearsAndReportHasOnlyTotals(): void
    {
        $this->setUpClub();
        $d = $this->device();
        $jan = $this->member('Jan', 'Peeters', ['valid_until' => '2024-08-31']);
        $els = $this->member('Els', 'Maes', ['valid_until' => '2025-08-31']);
        $this->member('Piet', 'Janssens', ['valid_until' => '2026-11-30']);
        $this->pay($d, $this->order($d, ['pils' => 2], ['member_id' => $els['id']]), [['method' => 'cash', 'tendered_cents' => 400]]);
        $this->pay($d, $this->order($d, ['lidgeld' => 1], ['member_id' => $els['id']]), [['method' => 'cash', 'tendered_cents' => 2500]]);
        $this->pay($d, $this->order($d, ['pils' => 2], ['member_id' => $els['id']]), [['method' => 'cash', 'tendered_cents' => 300]]);

        $r = $this->owner->json('GET', '/api/v1/members/report')['data'];
        self::assertSame(['valid' => 2, 'expiring' => 1, 'expired' => 1, 'left' => 0], $r['counts']);
        self::assertSame([['season_end' => '2027-08-31', 'count' => 1, 'amount_cents' => 2500]], $r['fees']);
        self::assertSame([['month' => '2026-11', 'amount_cents' => 300]], $r['member_sales'], 'Alleen regels aan ledenprijs');
        self::assertCount(12, $r['months']);
        self::assertArrayNotHasKey('per_member', $r);

        $runner = $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(TaskRunner::class);
        $runner->runDue();
        self::assertSame('Geanonimiseerd', $this->db->query('SELECT first_name FROM POS_members WHERE id = ?', [$jan['id']])->fetchColumn(), 'Lid tot 31/08/2024: meer dan 2 jaar geleden');
        self::assertSame('Els', $this->db->query('SELECT first_name FROM POS_members WHERE id = ?', [$els['id']])->fetchColumn());
    }
}
