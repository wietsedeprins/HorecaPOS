<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use App\Core\Http\FileResponse;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;

/** Beheer (reports.view): rapporten (A), boekhoudexport (B), archief (C) en activiteit (E). */
final class AnalyticsController
{
    private const REPORTS = ['overview', 'products', 'time', 'staff', 'payments', 'vat'];

    public function __construct(
        private AnalyticsService $analytics,
        private ActivityService $activity,
        private ArchiveService $archive,
        private Authorizer $authorizer,
    ) {
    }

    public function report(Request $request, string $kind): Response
    {
        if ($kind === 'locations') {
            return $this->allLocations($request);
        }
        if ($kind === 'dashboard') { // Sprint 19: kerncijfers op Start
            [$org, $loc] = $this->location($request);

            return JsonResponse::data($this->analytics->dashboard($org, $loc));
        }
        if (!in_array($kind, self::REPORTS, true)) {
            throw HttpException::notFound();
        }
        [$org, $loc, $from, $to] = $this->scope($request);
        $data = $this->analytics->{$kind}($org, $loc, $from, $to);
        if ($request->query('format') === 'csv') {
            return self::csv($this->analytics->reportCsv($kind, $data), "rapport-$kind-$from-$to.csv");
        }

        return JsonResponse::data($data);
    }

    public function daybook(Request $request): Response
    {
        [$org, $loc, $from, $to] = $this->scope($request);
        $book = $this->analytics->daybook($org, $loc, $from, $to);
        if ($request->query('format') === 'csv') {
            return self::csv($this->analytics->daybookCsv($book), "dagboek-kassa-$from-$to.csv");
        }

        return JsonResponse::data($book);
    }

    public function detail(Request $request): Response
    {
        [$org, $loc, $from, $to] = $this->scope($request);

        return self::csv($this->analytics->detailCsv($org, $loc, $from, $to), "tickets-detail-$from-$to.csv");
    }

    public function activity(Request $request): JsonResponse
    {
        [$org, $loc, $from, $to] = $this->scope($request);
        $in = new Input(['user_id' => $request->query('user_id'), 'table' => $request->query('table'), 'group' => $request->query('group')]);
        $userId = $in->int('user_id', false, 1);
        $table = $in->string('table', false, 20);
        $group = $in->oneOf('group', array_keys(ActivityService::GROUPS), false);
        $in->validate();

        return JsonResponse::data($this->activity->search($org, $loc, ['from' => $from, 'to' => $to, 'user_id' => $userId, 'table' => $table, 'group' => $group]));
    }

    public function served(Request $request): JsonResponse
    {
        [$org, $loc, $from, $to] = $this->scope($request);
        $in = new Input(['user_id' => $request->query('user_id'), 'table' => $request->query('table')]);
        $userId = $in->int('user_id', false, 1);
        $table = $in->string('table', false, 20);
        $in->validate();

        return JsonResponse::data($this->activity->served($org, $loc, $from, $to, $userId, $table));
    }

    /** Sprint 9 (B4): aanwezigheden per dag en per persoon. */
    public function presence(Request $request): JsonResponse
    {
        [$org, $loc, $from, $to] = $this->scope($request);

        return JsonResponse::data(['days' => $this->activity->presence($org, $loc, $from, $to)]);
    }

    public function timeline(Request $request, string $uuid): JsonResponse
    {
        [$org, $loc] = $this->location($request);

        return JsonResponse::data($this->activity->timeline($org, $loc, $uuid));
    }

    public function archiveStatus(Request $request): JsonResponse
    {
        [$org, $loc] = $this->location($request);

        return JsonResponse::data($this->archive->status($org, $loc));
    }

    public function archiveDownload(Request $request): FileResponse
    {
        [$org, $loc] = $this->location($request);
        $period = (string) $request->query('period', '');
        ArchiveService::period($period);
        $ctx = $request->attribute('auth');
        $path = $this->archive->build($org, $loc, $period, $ctx->userId, (string) ($ctx->displayName ?? ''));

        return new FileResponse($path, "horecapos-archief-$period.zip", 'application/zip');
    }

    /**
     * Sprint 17: "Alle vestigingen": omzet per vestiging en samen, voor elke vestiging waar de
     * gebruiker rapporten mag zien (ook gesloten vestigingen, die blijven te lezen).
     */
    private function allLocations(Request $request): Response
    {
        $ctx = $request->attribute('auth');
        [$from, $to] = AnalyticsService::period($request->query('from'), $request->query('to'));
        $keys = ['sale_count', 'sales_cents', 'refunds_cents', 'net_cents', 'tips_cents', 'void_count'];
        $total = array_fill_keys($keys, 0);
        $rows = [];
        foreach ($ctx->locations as $locId => $access) {
            if (!in_array(Permission::REPORTS_VIEW, $access['permissions'], true)) {
                continue;
            }
            $o = $this->analytics->overview($ctx->organizationId, (int) $locId, $from, $to);
            $row = ['location_id' => (int) $locId, 'name' => $this->analytics->location($ctx->organizationId, (int) $locId)['name'] ?? ('#' . $locId), 'closed' => (bool) ($access['closed'] ?? false)];
            foreach ($keys as $k) {
                $row[$k] = (int) ($o[$k] ?? 0);
                $total[$k] += $row[$k];
            }
            $row['previous_net_cents'] = (int) ($o['previous']['net_cents'] ?? 0);
            $rows[] = $row;
        }
        if ($rows === []) {
            throw HttpException::forbidden('Geen toegang tot rapporten.');
        }
        $total['average_cents'] = $total['sale_count'] > 0 ? intdiv($total['sales_cents'] + intdiv($total['sale_count'], 2), $total['sale_count']) : 0;
        if ($request->query('format') === 'csv') {
            $eur = static fn (int $c): string => number_format($c / 100, 2, ',', '');
            $lines = [['Vestiging', 'Tickets', 'Verkoop', 'Terugbetaald', 'Netto', 'Fooien']];
            foreach (array_merge($rows, [['name' => 'Totaal'] + $total]) as $r) {
                $lines[] = [(string) $r['name'], $r['sale_count'], $eur($r['sales_cents']), $eur($r['refunds_cents']), $eur($r['net_cents']), $eur($r['tips_cents'])];
            }

            return self::csv(Csv::build($lines), "rapport-vestigingen-$from-$to.csv"); // Sprint 18 (B5)
        }

        return JsonResponse::data(['from' => $from, 'to' => $to, 'locations' => $rows, 'total' => $total]);
    }

    /** @return array{0: int, 1: int, 2: string, 3: string} */
    private function scope(Request $request): array
    {
        [$org, $loc] = $this->location($request);
        [$from, $to] = AnalyticsService::period($request->query('from'), $request->query('to'));

        return [$org, $loc, $from, $to];
    }

    /** @return array{0: int, 1: int} */
    private function location(Request $request): array
    {
        $in = new Input(['location_id' => $request->query('location_id')]);
        $loc = (int) $in->int('location_id', true, 1);
        $in->validate();
        $ctx = $request->attribute('auth');
        $this->authorizer->require($ctx, Permission::REPORTS_VIEW, $loc);

        return [$ctx->organizationId, $loc];
    }

    private static function csv(string $content, string $filename): Response
    {
        $r = new Response($content, 200);
        $r->setHeader('Content-Type', 'text/csv; charset=utf-8');
        $r->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
        $r->setHeader('Cache-Control', 'private, no-store');

        return $r;
    }
}
