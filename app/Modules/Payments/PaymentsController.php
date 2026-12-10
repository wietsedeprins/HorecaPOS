<?php

declare(strict_types=1);

namespace App\Modules\Payments;

use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Modules\Access\Permission;
use App\Modules\Cash\CashService;
use App\Core\Logging\Logger;
use App\Modules\Printing\PrintService;
use App\Modules\Reports\ReportService;

/** Kassa-endpoints voor afrekenen, tickets, kassalade en X/Z-rapporten. */
final class PaymentsController
{
    private const POS_TYPES = ['pos', 'tablet', 'handheld'];

    public function __construct(
        private CheckoutService $checkout,
        private TicketRepository $tickets,
        private TicketView $view,
        private CashService $cash,
        private ReportService $reports,
        private PrintService $printing,
        private Logger $logger,
    ) {
    }

    public function pay(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $ticket = $this->checkout->pay($device, $this->staff($request), $request->all());
        if (!$ticket['replayed']) {
            $ticket['print'] = $this->safely(fn (): array => $this->printing->afterPayment($device, $this->staff($request), $ticket));
        }

        return JsonResponse::data($ticket, $ticket['replayed'] ? 200 : 201);
    }

    public function proforma(Request $request): JsonResponse
    {
        $ticket = $this->checkout->proforma($this->device($request), $this->staff($request), $request->all());

        return JsonResponse::data($ticket, $ticket['replayed'] ? 200 : 201);
    }

    public function refund(Request $request, string $id): JsonResponse
    {
        $device = $this->device($request);
        $ticket = $this->checkout->refund($device, $this->staff($request), (int) $id, $request->all());
        if (!$ticket['replayed'] && $ticket['payments'][0]['method'] === 'cash') {
            $ticket['print'] = ['drawer' => $this->safely(fn (): bool => $this->printing->drawer($device, $this->staff($request), 'ticket', $ticket['id']))];
        }

        return JsonResponse::data($ticket, $ticket['replayed'] ? 200 : 201);
    }

    /** Recente tickets van deze vestiging, of één nummer (?type=sale&number=12). */
    public function tickets(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $this->require($request, Permission::PAYMENTS_TAKE);
        $in = new Input(['number' => $request->query('number'), 'type' => $request->query('type', 'sale')]);
        $number = $in->int('number', false, 1);
        $type = $in->oneOf('type', ['sale', 'refund', 'proforma'], true);
        $in->validate();
        if ($number !== null) {
            $t = $this->tickets->findByNumber($device['organization_id'], $device['location_id'], (string) $type, $number);

            return JsonResponse::data(['tickets' => $t === null ? [] : [$this->view->build($device['organization_id'], $t['id'])]]);
        }

        return JsonResponse::data(['tickets' => $this->tickets->list($device['organization_id'], $device['location_id'], null, 30)]);
    }

    public function ticket(Request $request, string $id): JsonResponse
    {
        $device = $this->device($request);
        $this->require($request, Permission::PAYMENTS_TAKE);
        $t = $this->tickets->find($device['organization_id'], (int) $id);
        if ($t === null || $t['location_id'] !== $device['location_id']) {
            throw HttpException::notFound();
        }

        return JsonResponse::data($this->view->build($device['organization_id'], $t['id']));
    }

    public function cash(Request $request): JsonResponse
    {
        return JsonResponse::data(['session' => $this->cash->current($this->device($request))]);
    }

    public function cashOpen(Request $request): JsonResponse
    {
        return JsonResponse::data(['session' => $this->cash->open($this->device($request), $this->staff($request), $request->all())], 201);
    }

    public function cashMovement(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $session = $this->cash->movement($device, $this->staff($request), $request->all());
        // De lade gaat fysiek open bij storten, opnemen en openen zonder verkoop (F6).
        $drawer = $this->safely(fn (): bool => $this->printing->drawer($device, $this->staff($request), 'cash_session', $session['id']));

        return JsonResponse::data(['session' => $session, 'drawer' => $drawer]);
    }

    /** POST /api/v1/pos/tickets/{id}/print — ticket (opnieuw) afdrukken op de bonprinter van dit toestel. */
    public function printTicket(Request $request, string $id): JsonResponse
    {
        $device = $this->device($request);
        $this->require($request, Permission::PAYMENTS_TAKE);
        $t = $this->tickets->find($device['organization_id'], (int) $id);
        if ($t === null || $t['location_id'] !== $device['location_id']) {
            throw HttpException::notFound();
        }
        $copy = (bool) ($request->all()['copy'] ?? false);

        return JsonResponse::data(['job_id' => $this->printing->receipt($device, $this->staff($request), $this->view->build($device['organization_id'], $t['id']), $copy)], 201);
    }

    /** POST /api/v1/pos/reports/print {kind: x|z, id} */
    public function printReport(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $this->require($request, Permission::REPORTS_VIEW);
        $in = new Input($request->all());
        $kind = $in->oneOf('kind', ['x', 'z'], true);
        $id = $in->int('id', $kind === 'z', 1);
        $in->validate();
        $report = $kind === 'x' ? $this->reports->x($device['organization_id'], $device['location_id']) : $this->reports->find($device['organization_id'], (int) $id);
        if ($report === null || ($kind === 'z' && $report['location_id'] !== $device['location_id'])) {
            throw HttpException::notFound();
        }

        return JsonResponse::data(['job_id' => $this->printing->report($device, $this->staff($request), $report)], 201);
    }

    /** Printen mag het afrekenen nooit doen mislukken: fout loggen en verder. */
    private function safely(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            $this->logger->error('Printjob kon niet aangemaakt worden', ['exception' => $e]);

            return null;
        }
    }

    public function cashClose(Request $request): JsonResponse
    {
        return JsonResponse::data(['session' => $this->cash->close($this->device($request), $this->staff($request), $request->all())]);
    }

    public function x(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $this->require($request, Permission::REPORTS_VIEW);

        return JsonResponse::data($this->reports->x($device['organization_id'], $device['location_id'], (int) $device['id']));
    }

    public function z(Request $request): JsonResponse
    {
        // Sprint 21B: confirm_offline = toch afsluiten terwijl een toestel offline verkopen kan hebben.
        return JsonResponse::data($this->reports->z($this->device($request), $this->staff($request), $request->input('confirm_offline') === true), 201);
    }

    /** @return array<string, mixed> */
    private function device(Request $request): array
    {
        $device = $request->attribute('device');
        if (!in_array($device['type'], self::POS_TYPES, true)) {
            throw HttpException::forbidden('Afrekenen kan alleen op een kassa, tablet of handheld.');
        }

        return $device;
    }

    /** @return array<string, mixed> */
    private function staff(Request $request): array
    {
        return $request->attribute('staff');
    }

    private function require(Request $request, string $permission): void
    {
        if (!in_array($permission, $this->staff($request)['permissions'], true)) {
            throw HttpException::forbidden('Je hebt geen recht voor deze actie.');
        }
    }
}
