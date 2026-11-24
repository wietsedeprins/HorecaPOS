<?php

declare(strict_types=1);

namespace App\Modules\Members;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Modules\Audit\AuditLogger;
use App\Services\Security\SecretBox;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Leden (Sprint 12). Zo weinig mogelijk persoonsgegevens; uitschrijven = anonimiseren (oude tickets
 * blijven kloppen). Een lid is "geldig" als het actief is en "lid tot" niet voorbij is.
 *
 * Seizoen: het lidgeld geldt tot het einde van het seizoen (instelling MM-DD, standaard 31/08).
 * Wie betaalt in de laatste 60 dagen van een seizoen, of nog geldig lid is, betaalt voor het
 * volgende seizoen.
 */
final class MemberService
{
    public const EARLY_RENEWAL_DAYS = 60;
    public const RETENTION_YEARS = 2;
    public const CARD_PREFIX = 'HPM1.';
    private const CARD_PURPOSE = 'members.card';

    public function __construct(
        private Database $db,
        private ClockInterface $clock,
        private AuditLogger $audit,
        private SecretBox $secrets,
    ) {
    }

    // ---------------------------------------------------------------- instellingen

    /** @return array{members_required: bool, season_end: string, digital_tokens: bool, member_prices_enabled: bool} */
    public function settings(int $org): array
    {
        $r = $this->db->query('SELECT members_required, member_season_end, member_digital_tokens, member_prices_enabled, feature_members, feature_tokens FROM POS_organizations WHERE id = ?', [$org])->fetch();
        $enabled = (bool) $r['feature_members'];

        // Sprint 13: ledenbeheer uit → geen leden; drankkaart uit → geen saldo.
        return ['enabled' => $enabled, 'members_required' => $enabled && (bool) $r['members_required'], 'season_end' => (string) $r['member_season_end'],
            'digital_tokens' => $enabled && (bool) $r['feature_tokens'] && (bool) $r['member_digital_tokens'], 'member_prices_enabled' => (bool) $r['member_prices_enabled']];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function saveSettings(int $org, int $userId, array $data): array
    {
        $season = (string) ($data['season_end'] ?? '');
        if (preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $season) !== 1 || !checkdate((int) substr($season, 0, 2), (int) substr($season, 3), 2023)) {
            throw ValidationException::field('season_end', 'Kies een geldige datum (maand en dag), bv. 31/08.');
        }
        foreach (['members_required', 'digital_tokens'] as $k) {
            if (!is_bool($data[$k] ?? null)) {
                throw ValidationException::field($k, 'Moet aan of uit zijn.');
            }
        }
        $before = $this->settings($org);
        unset($before['enabled']);
        $this->db->query('UPDATE POS_organizations SET members_required = ?, member_season_end = ?, member_digital_tokens = ?, catalog_version = catalog_version + 1 WHERE id = ?',
            [(int) $data['members_required'], $season, (int) $data['digital_tokens'], $org]);
        $after = $this->settings($org);
        $this->audit->record($org, 'members.settings_changed', null, $userId, null, 'organization', $org, ['before' => $before, 'after' => $after]);

        return $after;
    }

    // ---------------------------------------------------------------- lijst en beheer

    /** @return list<array<string, mixed>> */
    public function list(int $org, string $filter = 'all', string $q = ''): array
    {
        $today = $this->today();
        $where = ['organization_id = ?', "status <> 'anonymized'"];
        $params = [$org];
        if ($filter === 'valid') {
            $where[] = "status = 'active' AND valid_until >= ?";
            $params[] = $today;
        } elseif ($filter === 'expiring') {
            $where[] = "status = 'active' AND valid_until BETWEEN ? AND ?";
            array_push($params, $today, (new DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d'));
        } elseif ($filter === 'expired') {
            $where[] = "(status = 'left' OR valid_until IS NULL OR valid_until < ?)";
            $params[] = $today;
        }
        [$sqlQ, $pQ] = $this->search($q);
        $rows = $this->db->query('SELECT * FROM POS_members WHERE ' . implode(' AND ', $where) . $sqlQ . ' ORDER BY last_name, first_name, number LIMIT 2000', array_merge($params, $pQ))->fetchAll();

        return array_map(fn (array $r): array => $this->present($r), $rows);
    }

    /** @return array<string, mixed>|null */
    public function find(int $org, int $id): ?array
    {
        $r = $this->db->query('SELECT * FROM POS_members WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();

        return $r === false ? null : $r;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function create(int $org, ?int $userId, array $data, ?int $deviceId = null): array
    {
        $v = $this->validate($org, $data, null);
        $number = $v['number'] ?? ((int) $this->db->query('SELECT COALESCE(MAX(number), 0) + 1 FROM POS_members WHERE organization_id = ?', [$org])->fetchColumn());
        try {
            $this->db->query('INSERT INTO POS_members (organization_id, number, first_name, last_name, email, phone, birth_year, note, member_since, valid_until) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$org, $number, $v['first_name'], $v['last_name'], $v['email'], $v['phone'], $v['birth_year'], $v['note'], $v['member_since'] ?? $this->today(), $v['valid_until']]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') {
                throw ValidationException::field('number', 'Dit lidnummer bestaat al.');
            }
            throw $e;
        }
        $id = (int) $this->db->pdo()->lastInsertId();
        $this->audit->record($org, 'member.created', null, $userId, $deviceId, 'member', $id, ['number' => $number]);

        return $this->present((array) $this->find($org, $id));
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function update(int $org, int $userId, int $id, array $data): array
    {
        $m = $this->active($org, $id);
        $v = $this->validate($org, $data + ['number' => $m['number']], $id);
        try {
            $this->db->query('UPDATE POS_members SET number = ?, first_name = ?, last_name = ?, email = ?, phone = ?, birth_year = ?, note = ?, member_since = ?, valid_until = ? WHERE organization_id = ? AND id = ?',
                [$v["number"] ?? (int) $m["number"], $v["first_name"], $v["last_name"], $v["email"], $v["phone"], $v["birth_year"], $v["note"], $v["member_since"] ?? $m["member_since"], $v["valid_until"], $org, $id]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') {
                throw ValidationException::field('number', 'Dit lidnummer bestaat al.');
            }
            throw $e;
        }
        $this->audit->record($org, 'member.updated', null, $userId, null, 'member', $id, ['valid_until' => [$m['valid_until'], $v['valid_until']]]);

        return $this->present((array) $this->find($org, $id));
    }

    /** Uitschrijven: geen lid meer (gegevens blijven tot de bewaartermijn of tot anonimiseren). */
    public function leave(int $org, int $userId, int $id): array
    {
        $this->active($org, $id);
        $this->db->query("UPDATE POS_members SET status = 'left', left_at = ? WHERE organization_id = ? AND id = ?", [SystemClock::toDb($this->clock->now()), $org, $id]);
        $this->audit->record($org, 'member.left', null, $userId, null, 'member', $id);

        return $this->present((array) $this->find($org, $id));
    }

    /** Anonimiseren: naam en contact weg, kaart ongeldig. Niet met een openstaand saldo (dat is geld van het lid). */
    public function anonymize(int $org, ?int $userId, int $id, string $reason = 'manual'): void
    {
        $m = $this->find($org, $id) ?? throw HttpException::notFound();
        if ($m['status'] === 'anonymized') {
            return;
        }
        if ((int) $m['token_balance'] > 0) {
            throw HttpException::conflict('balance_left', 'Dit lid heeft nog ' . $m['token_balance'] . ' vakjes op het saldo. Betaal ze eerst terug of corrigeer het saldo.');
        }
        $this->db->query("UPDATE POS_members SET first_name = 'Geanonimiseerd', last_name = CONCAT('lid ', number), email = NULL, phone = NULL, birth_year = NULL, note = NULL,
            card_token_hash = NULL, card_token_encrypted = NULL, status = 'anonymized', anonymized_at = ? WHERE organization_id = ? AND id = ?", [SystemClock::toDb($this->clock->now()), $org, $id]);
        $this->audit->record($org, 'member.anonymized', null, $userId, null, 'member', $id, ['reason' => $reason]);
    }

    /** Bewaartermijn (periodieke taak): 2 jaar na het einde van het lidmaatschap anonimiseren. @return int aantal */
    public function applyRetention(): int
    {
        $limit = (new DateTimeImmutable($this->today()))->modify('-' . self::RETENTION_YEARS . ' years')->format('Y-m-d');
        $rows = $this->db->query("SELECT organization_id, id FROM POS_members WHERE status <> 'anonymized' AND token_balance = 0
            AND ((status = 'left' AND left_at < ?) OR (status = 'active' AND COALESCE(valid_until, member_since) < ?)) LIMIT 500", [$limit . ' 00:00:00', $limit])->fetchAll();
        foreach ($rows as $r) {
            $this->anonymize((int) $r['organization_id'], null, (int) $r['id'], 'retention');
        }

        return count($rows);
    }

    // ---------------------------------------------------------------- lidkaart (QR)

    /** Nieuwe code voor de lidkaart (de oude kaart werkt niet meer). */
    public function newCard(int $org, int $userId, int $id): array
    {
        $this->active($org, $id);
        $code = self::CARD_PREFIX . rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        $this->db->query('UPDATE POS_members SET card_token_hash = ?, card_token_encrypted = ? WHERE organization_id = ? AND id = ?',
            [hash('sha256', $code), base64_encode($this->secrets->encrypt($code, self::CARD_PURPOSE)), $org, $id]);
        $this->audit->record($org, 'member.card_issued', null, $userId, null, 'member', $id);

        return $this->present((array) $this->find($org, $id));
    }

    /** Kaarten om af te drukken (maakt een code aan voor wie er nog geen heeft). @param list<int> $ids @return list<array<string, mixed>> */
    public function cards(int $org, int $userId, array $ids): array
    {
        $out = [];
        foreach (array_slice(array_values(array_unique(array_map('intval', $ids))), 0, 200) as $id) {
            $m = $this->find($org, $id);
            if ($m === null || $m['status'] !== 'active') {
                continue;
            }
            if ($m['card_token_encrypted'] === null) {
                $this->newCard($org, $userId, $id);
                $m = (array) $this->find($org, $id);
            }
            $code = $this->secrets->decrypt((string) base64_decode((string) $m['card_token_encrypted'], true), self::CARD_PURPOSE);
            $qr = (new \chillerlan\QRCode\QRCode(new \chillerlan\QRCode\QROptions(['outputBase64' => true, 'eccLevel' => \chillerlan\QRCode\Common\EccLevel::M])))->render($code);
            $out[] = $this->present($m) + ['qr' => $qr];
        }

        return $out;
    }

    /** Lid via de code op de kaart (scannen aan de kassa). */
    public function byCard(int $org, string $code): ?array
    {
        $code = trim($code);
        if (!str_starts_with($code, self::CARD_PREFIX) || strlen($code) > 60) {
            return null;
        }
        $r = $this->db->query("SELECT * FROM POS_members WHERE organization_id = ? AND card_token_hash = ? AND status = 'active'", [$org, hash('sha256', $code)])->fetch();

        return $r === false ? null : $r;
    }

    // ---------------------------------------------------------------- import en export

    /**
     * CSV-import (puntkomma of komma; kopregel met o.a. voornaam, naam, lidnummer, e-mail, telefoon,
     * geboortejaar, lid tot). Met $apply = false alleen een voorbeeld en de fouten.
     *
     * @return array{rows: list<array<string, mixed>>, errors: list<string>, created: int, updated: int}
     */
    public function import(int $org, int $userId, string $csv, bool $apply): array
    {
        $csv = (string) preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $lines = array_values(array_filter(preg_split('/\R/', $csv) ?: [], static fn (string $l): bool => trim($l) !== ''));
        if (count($lines) < 2) {
            throw ValidationException::field('csv', 'Het bestand moet een kopregel en minstens één lid bevatten.');
        }
        if (count($lines) > 2001) {
            throw ValidationException::field('csv', 'Maximaal 2000 leden per keer.');
        }
        $sep = substr_count($lines[0], ';') >= substr_count($lines[0], ',') ? ';' : ',';
        $map = ['voornaam' => 'first_name', 'first name' => 'first_name', 'naam' => 'last_name', 'achternaam' => 'last_name', 'familienaam' => 'last_name',
            'lidnummer' => 'number', 'nummer' => 'number', 'nr' => 'number', 'e-mail' => 'email', 'email' => 'email', 'telefoon' => 'phone', 'gsm' => 'phone',
            'geboortejaar' => 'birth_year', 'lid tot' => 'valid_until', 'geldig tot' => 'valid_until', 'lid sinds' => 'member_since', 'notitie' => 'note'];
        $head = array_map(static fn (string $h): string => mb_strtolower(trim($h, " \t\"")), str_getcsv($lines[0], $sep, '"', ''));
        $cols = [];
        foreach ($head as $i => $h) {
            if (isset($map[$h])) {
                $cols[$i] = $map[$h];
            }
        }
        if (!in_array('first_name', $cols, true) || !in_array('last_name', $cols, true)) {
            throw ValidationException::field('csv', 'Kolommen "voornaam" en "naam" zijn nodig (kopregel).');
        }
        $rows = [];
        $errors = [];
        $numbers = [];
        foreach (array_slice($lines, 1) as $n => $line) {
            $cells = str_getcsv($line, $sep, '"', '');
            $data = [];
            foreach ($cols as $i => $field) {
                $data[$field] = trim((string) ($cells[$i] ?? ''));
            }
            $data = array_filter($data, static fn (string $v): bool => $v !== '');
            foreach (['valid_until', 'member_since'] as $d) {
                if (isset($data[$d]) && preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $data[$d], $m) === 1) {
                    $data[$d] = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]); // 31/08/2027
                }
            }
            if (isset($data['number'])) {
                if (isset($numbers[$data['number']])) {
                    $errors[] = 'Regel ' . ($n + 2) . ': lidnummer ' . $data['number'] . ' staat er twee keer in.';
                    continue;
                }
                $numbers[$data['number']] = true;
            }
            $existing = isset($data['number']) && ctype_digit((string) $data['number'])
                ? $this->db->query("SELECT id FROM POS_members WHERE organization_id = ? AND number = ? AND status <> 'anonymized'", [$org, (int) $data['number']])->fetchColumn() : false;
            try {
                $this->validate($org, $data, $existing === false ? null : (int) $existing);
            } catch (ValidationException $e) {
                $errors[] = 'Regel ' . ($n + 2) . ': ' . implode(' ', $e->errors());
                continue;
            }
            $rows[] = ['data' => $data, 'id' => $existing === false ? null : (int) $existing];
        }
        $created = 0;
        $updated = 0;
        if ($apply && $errors === []) {
            $this->db->transaction(function () use ($org, $userId, $rows, &$created, &$updated): void {
                foreach ($rows as $r) {
                    if ($r['id'] === null) {
                        $this->create($org, $userId, $r['data']);
                        $created++;
                    } else {
                        $this->update($org, $userId, $r['id'], $r['data']);
                        $updated++;
                    }
                }
            });
            $this->audit->record($org, 'members.imported', null, $userId, null, 'organization', $org, ['created' => $created, 'updated' => $updated]);
        }

        return ['rows' => array_map(static fn (array $r): array => $r['data'] + ['action' => $r['id'] === null ? 'nieuw' : 'bijwerken'], array_slice($rows, 0, 50)),
            'count' => count($rows), 'errors' => $errors, 'created' => $created, 'updated' => $updated];
    }

    public function exportCsv(int $org): string
    {
        $out = ["\xEF\xBB\xBF" . 'Lidnummer;Voornaam;Naam;E-mail;Telefoon;Geboortejaar;Lid sinds;Lid tot;Status;Saldo (vakjes)'];
        foreach ($this->list($org) as $m) {
            $out[] = implode(';', array_map(static function ($v): string {
                $v = (string) $v;
                $v = preg_match('/^[=+\-@]/', $v) === 1 ? "'" . $v : $v;

                return str_contains($v, ';') || str_contains($v, '"') ? '"' . str_replace('"', '""', $v) . '"' : $v;
            }, [$m['number'], $m['first_name'], $m['last_name'], $m['email'], $m['phone'], $m['birth_year'], $m['member_since'], $m['valid_until'],
                ['active' => 'actief', 'left' => 'uitgeschreven'][$m['status']] ?? $m['status'], $m['token_balance']]));
        }

        return implode("\r\n", $out) . "\r\n";
    }

    // ---------------------------------------------------------------- seizoen en geldigheid

    public function isValid(array $m, ?string $day = null): bool
    {
        return $m['status'] === 'active' && $m['valid_until'] !== null && (string) $m['valid_until'] >= ($day ?? $this->today());
    }

    /** Tot wanneer geldt lidgeld dat vandaag betaald wordt? */
    public function feeValidUntil(int $org, string $day, ?string $currentValidUntil): string
    {
        $base = (new DateTimeImmutable($day))->modify('+' . self::EARLY_RENEWAL_DAYS . ' days');
        if ($currentValidUntil !== null && $currentValidUntil >= $day) {
            $base = max($base, (new DateTimeImmutable($currentValidUntil))->modify('+1 day'));
        }

        return $this->seasonEndOnOrAfter($this->settings($org)['season_end'], $base);
    }

    public function seasonEndOnOrAfter(string $mmdd, DateTimeImmutable $date): string
    {
        [$m, $d] = array_map('intval', explode('-', $mmdd));
        foreach ([(int) $date->format('Y'), (int) $date->format('Y') + 1] as $y) {
            $day = min($d, (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->format('t')); // 29/02
            $end = sprintf('%04d-%02d-%02d', $y, $m, $day);
            if ($end >= $date->format('Y-m-d')) {
                return $end;
            }
        }

        return sprintf('%04d-%02d-%02d', (int) $date->format('Y') + 1, $m, $d);
    }

    // ---------------------------------------------------------------- saldo (digitale drankkaart)

    /**
     * Saldo wijzigen met een regel in het logboek. Nooit onder nul, ook niet als twee kassa's tegelijk
     * betalen (voorwaardelijke update in de database).
     */
    public function moveTokens(int $org, int $memberId, string $kind, int $tokens, ?int $ticketId, ?int $userId, ?int $deviceId, ?string $reason = null): int
    {
        if ($tokens === 0) {
            return (int) ($this->find($org, $memberId)['token_balance'] ?? 0);
        }
        $stmt = $this->db->query('UPDATE POS_members SET token_balance = token_balance + ? WHERE organization_id = ? AND id = ? AND token_balance + ? >= 0 AND status <> \'anonymized\'',
            [$tokens, $org, $memberId, $tokens]);
        if ($stmt->rowCount() !== 1) {
            $left = (int) ($this->find($org, $memberId)['token_balance'] ?? 0);
            throw HttpException::conflict('balance_insufficient', sprintf('Niet genoeg vakjes op het saldo van dit lid (nog %d, nodig %d).', $left, -$tokens));
        }
        $after = (int) $this->db->query('SELECT token_balance FROM POS_members WHERE organization_id = ? AND id = ?', [$org, $memberId])->fetchColumn();
        $this->db->query('INSERT INTO POS_member_token_movements (organization_id, member_id, kind, tokens, balance_after, ticket_id, user_id, device_id, reason, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$org, $memberId, $kind, $tokens, $after, $ticketId, $userId, $deviceId, $reason, SystemClock::toDb($this->clock->now())]);

        return $after;
    }

    /** Correctie door een beheerder (bv. papieren kaart omzetten of saldo teruggeven in cash, met reden). */
    public function correct(int $org, int $userId, int $id, int $tokens, string $reason): array
    {
        $this->active($org, $id);
        $reason = trim($reason);
        if ($tokens === 0 || abs($tokens) > 10000) {
            throw ValidationException::field('tokens', 'Geef een aantal vakjes (bv. 10 of -5).');
        }
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 200) {
            throw ValidationException::field('reason', 'Geef een reden (3–200 tekens).');
        }
        $this->db->transaction(fn () => $this->moveTokens($org, $id, 'correction', $tokens, null, $userId, null, $reason));
        $this->audit->record($org, 'member.tokens_corrected', null, $userId, null, 'member', $id, ['tokens' => $tokens, 'reason' => $reason]);

        return $this->present((array) $this->find($org, $id));
    }

    /** @return list<array<string, mixed>> */
    public function movements(int $org, int $id): array
    {
        return array_map(static fn (array $r): array => ['kind' => $r['kind'], 'tokens' => (int) $r['tokens'], 'balance_after' => (int) $r['balance_after'],
            'ticket_number' => $r['ticket_number'] !== null ? (int) $r['ticket_number'] : null, 'reason' => $r['reason'], 'created_at' => $r['created_at']],
            $this->db->query('SELECT m.*, t.number AS ticket_number FROM POS_member_token_movements m LEFT JOIN POS_tickets t ON t.organization_id = m.organization_id AND t.id = m.ticket_id
                WHERE m.organization_id = ? AND m.member_id = ? ORDER BY m.id DESC LIMIT 100', [$org, $id])->fetchAll());
    }

    // ---------------------------------------------------------------- weergave

    /** @return array<string, mixed> */
    public function present(array $m): array
    {
        return [
            'id' => (int) $m['id'], 'number' => (int) $m['number'], 'first_name' => $m['first_name'], 'last_name' => $m['last_name'],
            'email' => $m['email'], 'phone' => $m['phone'], 'birth_year' => $m['birth_year'] !== null ? (int) $m['birth_year'] : null, 'note' => $m['note'],
            'member_since' => $m['member_since'], 'valid_until' => $m['valid_until'], 'status' => $m['status'], 'valid' => $this->isValid($m),
            'token_balance' => (int) $m['token_balance'], 'has_card' => $m['card_token_hash'] !== null,
        ];
    }

    /** Korte weergave voor de kassa: "Jan P. · nr 42" (geen volledige achternaam, geen contactgegevens). */
    public function presentPos(array $m, bool $digital): array
    {
        return [
            'id' => (int) $m['id'], 'number' => (int) $m['number'],
            'name' => $m['first_name'] . ' ' . mb_strtoupper(mb_substr((string) $m['last_name'], 0, 1)) . '.',
            'valid_until' => $m['valid_until'], 'valid' => $this->isValid($m),
        ] + ($digital ? ['token_balance' => (int) $m['token_balance']] : []);
    }

    /** Actieve leden voor de kassa (zoeken op nummer of naam). @return list<array<string, mixed>> */
    public function findActive(int $org, string $q, int $limit): array
    {
        [$sql, $params] = $this->search($q);

        return $this->db->query("SELECT * FROM POS_members WHERE organization_id = ? AND status = 'active'" . $sql . ' ORDER BY last_name, first_name LIMIT ' . max(1, min($limit, 50)),
            array_merge([$org], $params))->fetchAll();
    }

    /** Zoeken op nummer of naam (voornaam, naam, of "voornaam naam"). @return array{string, list<mixed>} */
    public function search(string $q): array
    {
        $q = trim($q);
        if ($q === '') {
            return ['', []];
        }
        if (ctype_digit($q)) {
            return [' AND number = ?', [(int) $q]];
        }
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';

        return [" AND (first_name LIKE ? OR last_name LIKE ? OR CONCAT(first_name, ' ', last_name) LIKE ? OR CONCAT(last_name, ' ', first_name) LIKE ?)", [$like, $like, $like, $like]];
    }

    /** Naam op de lidkaart: de naam op het ticket, anders de naam van de organisatie. */
    public function organizationName(int $org): string
    {
        return (string) $this->db->query('SELECT COALESCE(receipt_name, name) FROM POS_organizations WHERE id = ?', [$org])->fetchColumn();
    }

    public function today(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('Europe/Brussels'))->format('Y-m-d');
    }

    /** @return array<string, mixed> */
    private function active(int $org, int $id): array
    {
        $m = $this->find($org, $id);
        if ($m === null || $m['status'] === 'anonymized') {
            throw HttpException::notFound();
        }

        return $m;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function validate(int $org, array $data, ?int $id): array
    {
        $in = new Input($data);
        $number = $in->has('number') && (string) $data['number'] !== '' ? $in->int('number', false, 1, 99999999) : null;
        $first = $in->string('first_name', true, 60, 1);
        $last = $in->string('last_name', true, 80, 1);
        $email = $in->has('email') && (string) $data['email'] !== '' ? $in->email('email') : null;
        $phone = $in->string('phone', false, 30);
        $birth = $in->has('birth_year') && (string) $data['birth_year'] !== '' ? $in->int('birth_year', false, 1900, (int) $this->clock->now()->format('Y')) : null;
        $note = $in->string('note', false, 300);
        $dates = [];
        foreach (['valid_until', 'member_since'] as $d) {
            $v = isset($data[$d]) && $data[$d] !== '' && $data[$d] !== null ? (string) $data[$d] : null;
            if ($v !== null && (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1 || !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)))) {
                $in->addError($d, 'Datum als JJJJ-MM-DD of DD/MM/JJJJ.');
            }
            $dates[$d] = $v;
        }
        $in->validate();
        if ($number !== null) {
            $dup = $this->db->query('SELECT id FROM POS_members WHERE organization_id = ? AND number = ?' . ($id !== null ? ' AND id <> ?' : ''), $id !== null ? [$org, $number, $id] : [$org, $number])->fetchColumn();
            if ($dup !== false) {
                throw ValidationException::field('number', 'Lidnummer ' . $number . ' bestaat al.');
            }
        }
        $clean = static fn (?string $v): ?string => $v === null || trim($v) === '' ? null : trim($v);

        return ['number' => $number, 'first_name' => trim((string) $first), 'last_name' => trim((string) $last), 'email' => $email !== null ? mb_strtolower($email) : null,
            'phone' => $clean($phone), 'birth_year' => $birth, 'note' => $clean($note), 'valid_until' => $dates['valid_until'], 'member_since' => $dates['member_since']];
    }
}
