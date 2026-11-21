<?php

declare(strict_types=1);

namespace App\Modules\Payments;

use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Modules\Access\Permission;
use App\Modules\Cash\CashService;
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
    ) {
    }

    public function pay(Request $request): JsonResponse
    {
        $ticket = $this->checkout->pay($this->device($request), $this->staff($request), $request->all());

        return JsonResponse::data($ticket, $ticket['replayed'] ? 200 : 201);
    }

    public function proforma(Request $request): JsonResponse
    {
        $ticket = $this->checkout->proforma($this->device($request), $this->staff($request), $request->all());

        return JsonResponse::data($ticket, $ticket['replayed'] ? 200 : 201);
    }

    public function refund(Request $request, string $id): JsonResponse
    {
        $ticket = $this->checkout->refund($this->device($request), $this->staff($request), (int) $id, $request->all());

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
        return JsonResponse::data(['session' => $this->cash->movement($this->device($request), $this->staff($request), $request->all())]);
    }

    public function cashClose(Request $request): JsonResponse
    {
        return JsonResponse::data(['session' => $this->cash->close($this->device($request), $this->staff($request), $request->all())]);
    }

    public function x(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $this->require($request, Permission::REPORTS_VIEW);

        return JsonResponse::data($this->reports->x($device['organization_id'], $device['location_id']));
    }

    public function z(Request $request): JsonResponse
    {
        return JsonResponse::data($this->reports->z($this->device($request), $this->staff($request)), 201);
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
