<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Payments\TicketRepository;
use App\Modules\Payments\TicketView;

/** Back-office: tickets, X/Z-rapporten, CSV-export en journaalcontrole (recht reports.view). */
final class ReportsController
{
    public function __construct(
        private ReportService $reports,
        private JournalCheck $check,
        private TicketRepository $tickets,
        private TicketView $view,
        private Authorizer $authorizer,
    ) {
    }

    public function x(Request $request): JsonResponse
    {
        [$org, $location] = $this->location($request);

        return JsonResponse::data($this->reports->x($org, $location));
    }

    public function zList(Request $request): JsonResponse
    {
        [$org, $location] = $this->location($request);

        return JsonResponse::data(['reports' => $this->reports->list($org, $location)]);
    }

    public function zShow(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data($this->report($request, (int) $id));
    }

    public function zCsv(Request $request, string $id): Response
    {
        $report = $this->report($request, (int) $id);
        $response = new Response($this->reports->csv($report), 200);
        $response->setHeader('Content-Type', 'text/csv; charset=utf-8');
        $response->setHeader('Content-Disposition', sprintf('attachment; filename="z-rapport-%d-%s.csv"', $report['number'], $report['business_date']));
        $response->setHeader('Cache-Control', 'private, no-store');

        return $response;
    }

    public function tickets(Request $request): JsonResponse
    {
        [$org, $location] = $this->location($request);
        $date = $request->query('date');
        if ($date !== null && $date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
            throw \App\Core\Http\ValidationException::field('date', 'Datum als JJJJ-MM-DD.');
        }

        return JsonResponse::data(['tickets' => $this->tickets->list($org, $location, $date !== null && $date !== '' ? (string) $date : null)]);
    }

    public function ticket(Request $request, string $id): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $ticket = $this->tickets->find($ctx->organizationId, (int) $id);
        if ($ticket === null || !$ctx->can(Permission::REPORTS_VIEW, $ticket['location_id'])) {
            throw HttpException::notFound();
        }

        return JsonResponse::data($this->view->build($ctx->organizationId, (int) $id));
    }

    public function verify(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $locationId = $in->int('location_id', true, 1);
        $from = $in->int('from_seq', false, 1) ?? 1;
        $in->validate();
        $ctx = $request->attribute('auth');
        $this->authorizer->require($ctx, Permission::REPORTS_VIEW, (int) $locationId);

        return JsonResponse::data($this->check->run($ctx->organizationId, (int) $locationId, $from));
    }

    /** @return array<string, mixed> */
    private function report(Request $request, int $id): array
    {
        $ctx = $request->attribute('auth');
        $report = $this->reports->find($ctx->organizationId, $id);
        if ($report === null || !$ctx->can(Permission::REPORTS_VIEW, $report['location_id'])) {
            throw HttpException::notFound();
        }

        return $report;
    }

    /** @return array{0: int, 1: int} */
    private function location(Request $request): array
    {
        $in = new Input(['location_id' => $request->query('location_id')]);
        $locationId = $in->int('location_id', true, 1);
        $in->validate();
        $ctx = $request->attribute('auth');
        $this->authorizer->require($ctx, Permission::REPORTS_VIEW, (int) $locationId);

        return [$ctx->organizationId, (int) $locationId];
    }
}
