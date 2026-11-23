<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\ValidationException;
use App\Modules\Audit\AuditLogger;
use App\Modules\Organization\OrganizationSettings;
use App\Modules\Reports\JournalCheck;
use DateTimeImmutable;

/**
 * Archief voor de bewaarplicht (C, I7): ZIP per maand of jaar met CSV + JSON van alle financiële
 * gegevens, LEESMIJ.txt en CONTROLE.txt (SHA-256 per bestand, journaalcontrole).
 */
final class ArchiveService
{
    public function __construct(
        private Database $db,
        private AnalyticsService $analytics,
        private JournalCheck $journal,
        private AuditLogger $audit,
        private ClockInterface $clock,
        private OrganizationSettings $settings,
    ) {
    }

    /** "2026-11" of "2026" → [van, tot, label]. @return array{0: string, 1: string, 2: string} */
    public static function period(string $period): array
    {
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $m)) {
            $a = new DateTimeImmutable("$m[1]-$m[2]-01");

            return [$a->format('Y-m-d'), $a->modify('last day of this month')->format('Y-m-d'), $period];
        }
        if (preg_match('/^(\d{4})$/', $period)) {
            return ["$period-01-01", "$period-12-31", $period];
        }
        throw ValidationException::field('period', 'Kies een maand (JJJJ-MM) of een jaar (JJJJ).');
    }

    /** Bouwt het archief in een tijdelijk bestand en geeft het pad terug. */
    public function build(int $org, int $loc, string $period, int $userId, string $userName): string
    {
        [$from, $to, $label] = self::period($period);
        @set_time_limit(120);
        [$fromUtc, $toUtc] = $this->analytics->utcBounds($org, $loc, $from, $to);
        $location = $this->analytics->location($org, $loc);
        $files = [];

        $tables = [
            'tickets' => ["SELECT t.id, t.uuid, t.ticket_type, t.number, t.business_date, t.issued_at, t.refund_of_ticket_id, t.gross_cents, t.discount_cents, t.total_cents,
                                  t.rounding_cents, t.tip_cents, t.reason, t.approved_by_user_id, t.issued_by_user_id, u.display_name AS issued_by, t.issued_by_device_id,
                                  t.cash_session_id, t.journal_seq, t.fiscal_mode
                             FROM POS_tickets t JOIN POS_users u ON u.organization_id = t.organization_id AND u.id = t.issued_by_user_id
                            WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? ORDER BY t.id", [$org, $loc, $from, $to]],
            'ticket_lines' => ["SELECT l.* FROM POS_ticket_lines l JOIN POS_tickets t ON t.organization_id = l.organization_id AND t.id = l.ticket_id
                            WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? ORDER BY l.id", [$org, $loc, $from, $to]],
            'ticket_vat' => ["SELECT v.* FROM POS_ticket_vat v JOIN POS_tickets t ON t.organization_id = v.organization_id AND t.id = v.ticket_id
                            WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? ORDER BY v.ticket_id, v.tax_label, v.tax_rate_basis_points", [$org, $loc, $from, $to]],
            'ticket_payments' => ["SELECT p.* FROM POS_ticket_payments p JOIN POS_tickets t ON t.organization_id = p.organization_id AND t.id = p.ticket_id
                            WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? ORDER BY p.id", [$org, $loc, $from, $to]],
            'z_reports' => ['SELECT z.id, z.number, z.business_date, z.from_seq, z.to_seq, z.totals, z.created_by_user_id, z.created_by_device_id, z.created_at
                             FROM POS_z_reports z WHERE z.organization_id = ? AND z.location_id = ? AND z.business_date BETWEEN ? AND ? ORDER BY z.number', [$org, $loc, $from, $to]],
            'fiscal_journal' => ['SELECT seq, type, entity_id, payload, prev_hash, hash, created_at FROM POS_fiscal_journal
                             WHERE organization_id = ? AND location_id = ? AND created_at BETWEEN ? AND ? ORDER BY seq', [$org, $loc, $fromUtc, $toUtc]],
            'cash_sessions' => ['SELECT s.* FROM POS_cash_sessions s WHERE s.organization_id = ? AND s.location_id = ? AND s.opened_at BETWEEN ? AND ? ORDER BY s.id', [$org, $loc, $fromUtc, $toUtc]],
            'cash_movements' => ['SELECT m.* FROM POS_cash_movements m JOIN POS_cash_sessions s ON s.organization_id = m.organization_id AND s.id = m.cash_session_id
                             WHERE m.organization_id = ? AND s.location_id = ? AND m.created_at BETWEEN ? AND ? ORDER BY m.id', [$org, $loc, $fromUtc, $toUtc]],
            'terminal_payments' => ['SELECT p.id, p.uuid, p.kind, p.refund_of_id, p.terminal_id, p.device_id, p.user_id, p.amount_cents, p.tip_cents, p.status,
                                    p.provider_reference, p.failure_reason, p.ticket_id, p.resolved_at, p.resolution_note, p.created_at, p.completed_at
                               FROM POS_terminal_payments p WHERE p.organization_id = ? AND p.location_id = ? AND p.created_at BETWEEN ? AND ? ORDER BY p.id', [$org, $loc, $fromUtc, $toUtc]],
            'stock_movements' => ['SELECT m.*, pr.name AS product FROM POS_stock_movements m JOIN POS_products pr ON pr.organization_id = m.organization_id AND pr.id = m.product_id
                             WHERE m.organization_id = ? AND m.location_id = ? AND m.created_at BETWEEN ? AND ? ORDER BY m.id', [$org, $loc, $fromUtc, $toUtc]],
        ];
        $counts = [];
        $seqs = [];
        foreach ($tables as $name => [$sql, $params]) {
            $csv = fopen('php://temp/maxmemory:4194304', 'w+b');
            $json = fopen('php://temp/maxmemory:4194304', 'w+b');
            fwrite($csv, "\xEF\xBB\xBF");
            fwrite($json, "[\n");
            $stmt = $this->db->query($sql, $params);
            $n = 0;
            while (($row = $stmt->fetch()) !== false) {
                foreach (['uuid'] as $bin) {
                    if (isset($row[$bin]) && strlen((string) $row[$bin]) === 16) {
                        $row[$bin] = \App\Core\Uuid::toString($row[$bin]);
                    }
                }
                if ($n === 0) {
                    fwrite($csv, substr(Csv::build([array_keys($row)]), 3)); // kopregel (zonder tweede BOM)
                }
                fwrite($csv, substr(Csv::build([array_values(array_map(static fn ($v) => $v === null ? '' : (string) $v, $row))]), 3));
                fwrite($json, ($n > 0 ? ",\n" : '') . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                if ($name === 'fiscal_journal') {
                    $seqs[] = (int) $row['seq'];
                }
                $n++;
            }
            fwrite($json, "\n]\n");
            $counts[$name] = $n;
            $files["$name.csv"] = $csv;
            $files["$name.json"] = $json;
        }

        // Journaalcontrole van de posities in dit archief (keten en brontabellen).
        $check = ['status' => 'empty', 'checked' => 0, 'problem' => null, 'broken_at' => null];
        if ($seqs !== []) {
            $seqFrom = min($seqs);
            $remaining = max($seqs) - $seqFrom + 1;
            $checked = 0;
            $check = ['status' => 'ok', 'checked' => 0, 'problem' => null, 'broken_at' => null];
            while ($remaining > 0) {
                $r = $this->journal->run($org, $loc, $seqFrom, min(5000, $remaining));
                $checked += $r['checked'];
                if ($r['status'] === 'broken') {
                    $check = ['status' => 'broken', 'checked' => $checked, 'problem' => $r['problem'], 'broken_at' => $r['broken_at']];
                    break;
                }
                if ($r['checked'] === 0) {
                    break;
                }
                $seqFrom += $r['checked'];
                $remaining -= $r['checked'];
            }
            if ($check['status'] === 'ok') {
                $check['checked'] = $checked;
            }
        }

        $now = SystemClock::toDb($this->clock->now());
        $readme = "HorecaPOS – archief $label\r\n"
            . 'Vestiging: ' . $location['name'] . "\r\n"
            . "Bedrijfsdagen: $from t/m $to (journaal: $fromUtc – $toUtc UTC)\r\n"
            . "Gemaakt: $now UTC door $userName\r\n\r\n"
            . "Inhoud (elk bestand als CSV voor Excel en als JSON):\r\n"
            . "- tickets: verkoop, terugbetaling en pro forma (bedragen in eurocent)\r\n"
            . "- ticket_lines, ticket_vat, ticket_payments: regels, btw per label, betalingen\r\n"
            . "- z_reports: Z-rapporten met totalen\r\n"
            . "- fiscal_journal: het financiële journaal met de SHA-256-hashketen (prev_hash → hash)\r\n"
            . "- cash_sessions, cash_movements: kassalades en bewegingen\r\n"
            . "- terminal_payments: betalingen en terugbetalingen via de betaalterminal\r\n"
            . "- stock_movements: voorraadbewegingen\r\n\r\n"
            . "Bewaar dit bestand 7 jaar, op minstens twee plaatsen buiten de hosting.\r\n"
            . "Tijden staan in UTC. Bedragen zijn gehele eurocenten.\r\n"
            . ($this->settings->isExempt($org)
                ? "De organisatie is niet btw-plichtig: de tickets zijn betalingsbewijzen, geen btw-kastickets.\r\n"
                : "De tickets zijn geen geldige btw-kastickets zolang HorecaPOS niet GKS-gecertificeerd is.\r\n");
        $control = "Controle archief $label\r\n\r\nJournaalcontrole: " . strtoupper($check['status'])
            . ($check['status'] === 'ok' ? ' (' . $check['checked'] . ' posities, keten en brontabellen kloppen)' : '')
            . ($check['problem'] !== null ? ' — ' . $check['problem'] . ' (positie ' . $check['broken_at'] . ')' : '') . "\r\n";
        if ($seqs !== []) {
            $first = $this->db->query('SELECT prev_hash FROM POS_fiscal_journal WHERE location_id = ? AND seq = ?', [$loc, min($seqs)])->fetchColumn();
            $last = $this->db->query('SELECT hash FROM POS_fiscal_journal WHERE location_id = ? AND seq = ?', [$loc, max($seqs)])->fetchColumn();
            $control .= 'Journaalposities: ' . min($seqs) . ' t/m ' . max($seqs) . "\r\nVorige hash (sluit aan op het vorige archief): $first\r\nLaatste hash: $last\r\n";
        }
        $control .= "\r\nAantal rijen:\r\n";
        foreach ($counts as $name => $n) {
            $control .= "  $name: $n\r\n";
        }
        $control .= "\r\nSHA-256 per bestand:\r\n";
        foreach ($files as $fname => $fp) {
            rewind($fp);
            $ctx = hash_init('sha256');
            hash_update_stream($ctx, $fp);
            $control .= '  ' . hash_final($ctx) . "  $fname\r\n";
        }

        $path = tempnam(sys_get_temp_dir(), 'hpa');
        $zip = new ZipWriter($path);
        $zip->addString('LEESMIJ.txt', $readme);
        $zip->addString('CONTROLE.txt', $control);
        foreach ($files as $fname => $fp) {
            $zip->addStream($fname, $fp);
            fclose($fp);
        }
        $zip->close();
        $this->audit->record($org, 'archive.downloaded', $loc, $userId, null, 'archive', null, ['period' => $label, 'journal' => $check['status'], 'tickets' => $counts['tickets']]);

        return $path;
    }

    /**
     * Herinnering (I8): is de vorige maand al gedownload, en zijn er gegevens?
     *
     * @return array{previous_month: string, downloaded: bool, has_data: bool, last_download: ?array<string, mixed>}
     */
    public function status(int $org, int $loc): array
    {
        $location = $this->analytics->location($org, $loc);
        $today = $this->clock->now()->setTimezone(new \DateTimeZone($location['timezone']));
        $prev = $today->modify('first day of last month')->format('Y-m');
        [$from, $to] = self::period($prev);
        $has = (bool) $this->db->query('SELECT 1 FROM POS_tickets WHERE organization_id = ? AND location_id = ? AND business_date BETWEEN ? AND ? LIMIT 1', [$org, $loc, $from, $to])->fetchColumn();
        $downloads = $this->db->query(
            "SELECT a.occurred_at, a.details, u.display_name FROM POS_audit_log a LEFT JOIN POS_users u ON u.organization_id = a.organization_id AND u.id = a.actor_user_id
              WHERE a.organization_id = ? AND a.location_id = ? AND a.action = 'archive.downloaded' ORDER BY a.id DESC LIMIT 50",
            [$org, $loc],
        )->fetchAll();
        $done = false;
        foreach ($downloads as $d) {
            $p = (string) (json_decode((string) $d['details'], true)['period'] ?? '');
            if ($p === $prev || $p === substr($prev, 0, 4) && $p !== '' && strlen($p) === 4) {
                $done = true;
            }
        }
        $last = $downloads[0] ?? null;

        return [
            'previous_month' => $prev, 'downloaded' => $done, 'has_data' => $has,
            'last_download' => $last === null ? null : ['at' => $last['occurred_at'], 'by' => $last['display_name'], 'period' => json_decode((string) $last['details'], true)['period'] ?? null],
        ];
    }
}
