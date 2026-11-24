<?php

declare(strict_types=1);

namespace App\Modules\Club;

use App\Core\Database\Database;
use App\Core\Http\ValidationException;
use App\Modules\Analytics\AnalyticsService;
use App\Modules\Analytics\Csv;
use DateTimeImmutable;

/**
 * Sprint 9 (B5): kasboek per maand voor de penningmeester. Per lade (sessie): beginbedrag, cash
 * verkoop en terugbetalingen, geld in en uit per categorie, verwacht, geteld en kasverschil.
 */
final class CashbookService
{
    public function __construct(
        private Database $db,
        private AnalyticsService $analytics,
    ) {
    }

    /** @return array<string, mixed> */
    public function month(int $org, int $loc, string $month): array
    {
        $first = DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01');
        if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1 || $first === false || $first->format('Y-m') !== $month) {
            throw ValidationException::field('month', 'Maand als JJJJ-MM.');
        }
        [$fromUtc, $toUtc] = $this->analytics->utcBounds($org, $loc, $first->format('Y-m-d'), $first->modify('last day of this month')->format('Y-m-d'));
        $sessions = $this->db->query(
            "SELECT s.id, d.name AS device, s.status, s.opened_at, s.closed_at, s.opening_float_cents, s.expected_cents, s.counted_cents, s.difference_cents,
                    uo.display_name AS opened_by, uc.display_name AS closed_by
               FROM POS_cash_sessions s
               JOIN POS_devices d ON d.organization_id = s.organization_id AND d.id = s.device_id
               LEFT JOIN POS_users uo ON uo.organization_id = s.organization_id AND uo.id = s.opened_by_user_id
               LEFT JOIN POS_users uc ON uc.organization_id = s.organization_id AND uc.id = s.closed_by_user_id
              WHERE s.organization_id = ? AND s.location_id = ? AND s.opened_at BETWEEN ? AND ? ORDER BY s.opened_at, s.id",
            [$org, $loc, $fromUtc, $toUtc],
        )->fetchAll();
        $out = [];
        $totals = ['opening_float_cents' => 0, 'sales_cents' => 0, 'refunds_cents' => 0, 'in_cents' => 0, 'out_cents' => 0, 'difference_cents' => 0];
        $byCategory = [];
        foreach ($sessions as $s) {
            $sid = (int) $s['id'];
            $sums = ['sale' => 0, 'refund' => 0];
            foreach ($this->db->query("SELECT type, SUM(amount_cents) a FROM POS_cash_movements WHERE organization_id = ? AND cash_session_id = ? AND type IN ('sale', 'refund') GROUP BY type", [$org, $sid])->fetchAll() as $r) {
                $sums[$r['type']] = (int) $r['a'];
            }
            $moves = array_map(static fn (array $r): array => [
                'type' => $r['type'], 'amount_cents' => (int) $r['amount_cents'], 'category' => $r['category'] ?? 'Zonder categorie', 'reason' => $r['reason'],
                'event' => $r['event'], 'by' => $r['by_name'], 'at' => $r['created_at'],
            ], $this->db->query(
                "SELECT m.type, m.amount_cents, m.reason, m.created_at, c.name AS category, e.name AS event, u.display_name AS by_name
                   FROM POS_cash_movements m
                   LEFT JOIN POS_cash_categories c ON c.organization_id = m.organization_id AND c.id = m.category_id
                   LEFT JOIN POS_events e ON e.organization_id = m.organization_id AND e.id = m.event_id
                   LEFT JOIN POS_users u ON u.organization_id = m.organization_id AND u.id = m.user_id
                  WHERE m.organization_id = ? AND m.cash_session_id = ? AND m.type IN ('paid_in', 'paid_out') ORDER BY m.id",
                [$org, $sid],
            )->fetchAll());
            $in = array_sum(array_map(static fn (array $m): int => $m['type'] === 'paid_in' ? $m['amount_cents'] : 0, $moves));
            $outAmount = -array_sum(array_map(static fn (array $m): int => $m['type'] === 'paid_out' ? $m['amount_cents'] : 0, $moves));
            foreach ($moves as $m) {
                $key = ($m['type'] === 'paid_in' ? 'in' : 'uit') . '|' . $m['category'];
                $byCategory[$key] = ($byCategory[$key] ?? 0) + abs($m['amount_cents']);
            }
            $row = [
                'session_id' => $sid, 'device' => $s['device'], 'status' => $s['status'], 'opened_at' => $s['opened_at'], 'closed_at' => $s['closed_at'],
                'opened_by' => $s['opened_by'], 'closed_by' => $s['closed_by'],
                'opening_float_cents' => (int) $s['opening_float_cents'], 'sales_cents' => $sums['sale'], 'refunds_cents' => -$sums['refund'],
                'in_cents' => $in, 'out_cents' => $outAmount,
                'expected_cents' => $s['expected_cents'] !== null ? (int) $s['expected_cents'] : null,
                'counted_cents' => $s['counted_cents'] !== null ? (int) $s['counted_cents'] : null,
                'difference_cents' => $s['difference_cents'] !== null ? (int) $s['difference_cents'] : null,
                'movements' => $moves,
            ];
            foreach (['opening_float_cents', 'sales_cents', 'refunds_cents', 'in_cents', 'out_cents'] as $k) {
                $totals[$k] += $row[$k];
            }
            $totals['difference_cents'] += $row['difference_cents'] ?? 0;
            $out[] = $row;
        }
        ksort($byCategory);

        return [
            'month' => $month,
            'sessions' => $out,
            'totals' => $totals,
            'by_category' => array_map(static function (string $k, int $v): array {
                [$dir, $cat] = explode('|', $k, 2);

                return ['direction' => $dir, 'category' => $cat, 'amount_cents' => $v];
            }, array_keys($byCategory), array_values($byCategory)),
            'open_sessions' => count(array_filter($out, static fn (array $s): bool => $s['status'] === 'open')),
        ];
    }

    /** @param array<string, mixed> $book */
    public function csv(array $book, string $timezone): string
    {
        $tz = new \DateTimeZone($timezone);
        $local = static fn (?string $utc): string => $utc === null ? '' : (new DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone($tz)->format('d/m/Y H:i');
        $rows = [['Kasboek ' . $book['month']], [],
            ['Lade', 'Geopend', 'Door', 'Gesloten', 'Door', 'Beginbedrag', 'Cash verkoop', 'Terugbetaald', 'Geld in', 'Geld uit', 'Verwacht', 'Geteld', 'Kasverschil']];
        foreach ($book['sessions'] as $s) {
            $rows[] = [$s['device'], $local($s['opened_at']), $s['opened_by'], $local($s['closed_at']), $s['closed_by'] ?? '', Csv::eur($s['opening_float_cents']), Csv::eur($s['sales_cents']),
                Csv::eur(-$s['refunds_cents']), Csv::eur($s['in_cents']), Csv::eur(-$s['out_cents']),
                $s['expected_cents'] !== null ? Csv::eur($s['expected_cents']) : '', $s['counted_cents'] !== null ? Csv::eur($s['counted_cents']) : '',
                $s['difference_cents'] !== null ? Csv::eur($s['difference_cents']) : 'nog open'];
        }
        $t = $book['totals'];
        $rows[] = ['Totaal', '', '', '', '', Csv::eur($t['opening_float_cents']), Csv::eur($t['sales_cents']), Csv::eur(-$t['refunds_cents']), Csv::eur($t['in_cents']), Csv::eur(-$t['out_cents']), '', '', Csv::eur($t['difference_cents'])];
        $rows[] = [];
        $rows[] = ['Geld in en uit per categorie'];
        $rows[] = ['Richting', 'Categorie', 'Bedrag'];
        foreach ($book['by_category'] as $c) {
            $rows[] = [$c['direction'], $c['category'], Csv::eur($c['amount_cents'])];
        }
        $rows[] = [];
        $rows[] = ['Bewegingen'];
        $rows[] = ['Wanneer', 'Lade', 'Soort', 'Categorie', 'Evenement', 'Reden', 'Wie', 'Bedrag'];
        foreach ($book['sessions'] as $s) {
            foreach ($s['movements'] as $m) {
                $rows[] = [$local($m['at']), $s['device'], $m['type'] === 'paid_in' ? 'in' : 'uit', $m['category'], $m['event'] ?? '', $m['reason'] ?? '', $m['by'] ?? '', Csv::eur($m['amount_cents'])];
            }
        }

        return Csv::build($rows);
    }
}
