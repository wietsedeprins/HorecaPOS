<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use App\Core\Http\FileResponse;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;

/** Sprint 24: Beheer → Rapporten → Jaaroverzicht. */
final class AnnualReportController
{
    public function __construct(
        private AnnualReportService $annual,
        private Authorizer $authorizer,
        private AuditLogger $audit,
    ) {
    }

    public function show(Request $request): Response
    {
        $ctx = $this->ctx($request);
        $in = new Input(['year' => $request->query('year'), 'location_id' => $request->query('location_id'), 'format' => $request->query('format')]);
        $year = (int) $in->int('year', true, 2000, 2100);
        $loc = $in->int('location_id', false, 1);
        $format = $in->oneOf('format', ['json', 'csv', 'xlsx'], false) ?? 'json';
        $in->validate();
        $locs = $this->locations($ctx, $loc);
        $r = $this->annual->report($ctx->organizationId, $locs, $year);
        if ($format === 'json') {
            return JsonResponse::data($r);
        }
        $this->audit->record($ctx->organizationId, 'report.annual.export', $loc, $ctx->userId, null, 'organization', $ctx->organizationId, ['year' => $year, 'format' => $format]);
        $name = 'jaaroverzicht-' . $r['label'];
        if ($format === 'csv') {
            $resp = new Response($this->annual->csv($r), 200);
            $resp->setHeader('Content-Type', 'text/csv; charset=utf-8');
            $resp->setHeader('Content-Disposition', 'attachment; filename="' . $name . '.csv"');
            $resp->setHeader('Cache-Control', 'private, no-store');

            return $resp;
        }
        $path = tempnam(sys_get_temp_dir(), 'hpx');
        if ($path === false) {
            throw new \RuntimeException('Kan geen tijdelijk bestand maken.');
        }

        return new FileResponse($this->annual->xlsx($r, $path), $name . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function settings(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);

        return JsonResponse::data($this->annual->settings($ctx->organizationId) + [
            'can_edit_year' => $ctx->can(Permission::ORGANIZATION_MANAGE), 'can_edit_headings' => $ctx->can(Permission::CLUB_MANAGE),
        ]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $canOrg = $ctx->can(Permission::ORGANIZATION_MANAGE);
        $canHeadings = $ctx->can(Permission::CLUB_MANAGE);
        if (!$canOrg && !$canHeadings) {
            throw HttpException::forbidden('Je hebt geen recht om dit te wijzigen.');
        }
        $data = $request->all();
        $this->annual->saveSettings($ctx->organizationId, $data, $canOrg, $canHeadings);
        $this->audit->record($ctx->organizationId, 'report.annual.settings', null, $ctx->userId, null, 'organization', $ctx->organizationId, [
            'fiscal_year_start_month' => $data['fiscal_year_start_month'] ?? null,
            'categories' => is_array($data['categories'] ?? null) ? count($data['categories']) : 0,
            'cash_categories' => is_array($data['cash_categories'] ?? null) ? count($data['cash_categories']) : 0,
        ]);

        return JsonResponse::data($this->annual->settings($ctx->organizationId) + ['can_edit_year' => $canOrg, 'can_edit_headings' => $canHeadings]);
    }

    private function ctx(Request $request): AuthContext
    {
        $ctx = $request->attribute('auth');
        $this->authorizer->require($ctx, Permission::REPORTS_VIEW);

        return $ctx;
    }

    /** @return list<int> één vestiging (als gevraagd) of alle vestigingen waar je rapporten mag zien */
    private function locations(AuthContext $ctx, ?int $loc): array
    {
        if ($loc !== null) {
            $this->authorizer->require($ctx, Permission::REPORTS_VIEW, $loc);

            return [$loc];
        }
        $out = [];
        foreach ($ctx->locations as $id => $access) {
            if (in_array(Permission::REPORTS_VIEW, $access['permissions'], true)) {
                $out[] = (int) $id;
            }
        }
        if ($out === []) {
            throw HttpException::forbidden('Geen toegang tot rapporten.');
        }
        sort($out);

        return $out;
    }
}
