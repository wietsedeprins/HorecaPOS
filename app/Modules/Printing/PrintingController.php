<?php

declare(strict_types=1);

namespace App\Modules\Printing;

use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\ValidationException;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;

/**
 * - Bridge (toestel type print_bridge, F9): poll en resultaat.
 * - Kassa/keukenscherm: printerstatus (F8), opnieuw proberen, keukenbon herdrukken.
 * - Back-office (printers.manage, F12): printers, routering, testbon.
 */
final class PrintingController
{
    public function __construct(
        private PrintService $printing,
        private PrintRepository $repo,
        private Authorizer $authorizer,
        private AuditLogger $audit,
    ) {
    }

    // ---------------------------------------------------------------- bridge

    public function poll(Request $request): JsonResponse
    {
        $bridge = $this->bridge($request);
        $statuses = $request->all()['printers'] ?? [];

        return JsonResponse::data($this->printing->poll($bridge, is_array($statuses) ? $statuses : []));
    }

    public function result(Request $request, string $id): JsonResponse
    {
        $bridge = $this->bridge($request);
        $in = new Input($request->all());
        $ok = $in->oneOf('status', ['printed', 'failed'], true);
        $error = $in->string('error', false, 200);
        $in->validate();

        return JsonResponse::data(['status' => $this->printing->result($bridge, (int) $id, $ok === 'printed', $error)]);
    }

    // ---------------------------------------------------------------- kassa en keukenscherm

    public function status(Request $request): JsonResponse
    {
        $device = $request->attribute('device');
        $printer = in_array($device['type'], ['pos', 'tablet', 'handheld'], true) ? $this->printing->devicePrinter($device, false) : null;

        return JsonResponse::data([
            'problems' => $this->printing->problems($device['organization_id'], $device['location_id']),
            'receipt_printer' => $printer !== null ? ['name' => $printer['name'], 'auto' => $printer['auto'], 'has_drawer' => $printer['has_drawer']] : null,
        ]);
    }

    public function retry(Request $request, string $id): JsonResponse
    {
        $device = $request->attribute('device');
        $this->requireStaff($request, [Permission::ORDERS_CREATE, Permission::KDS_BUMP]);

        return JsonResponse::data(['retried' => $this->printing->retry($device['organization_id'], $device['location_id'], (int) $id)]);
    }

    public function reprintSend(Request $request, string $id): JsonResponse
    {
        $this->requireStaff($request, [Permission::ORDERS_CREATE, Permission::KDS_BUMP]);

        return JsonResponse::data(['job_id' => $this->printing->reprintSend($request->attribute('device'), $request->attribute('staff'), (int) $id)], 201);
    }

    // ---------------------------------------------------------------- beheer

    public function index(Request $request): JsonResponse
    {
        $in = new Input(['location_id' => $request->query('location_id')]);
        $locationId = (int) $in->int('location_id', true, 1);
        $in->validate();
        $ctx = $request->attribute('auth');
        $this->authorizer->require($ctx, Permission::PRINTERS_MANAGE, $locationId);
        $org = $ctx->organizationId;
        $db = $this->repo;

        return JsonResponse::data([
            'printers' => array_map(static fn (array $p): array => array_intersect_key($p, array_flip(['id', 'name', 'transport', 'address', 'bridge_device_id', 'paper_width_mm',
                'has_cutter', 'has_drawer', 'fallback_printer_id', 'is_active', 'last_seen_at', 'last_status', 'last_error'])), $db->printers($org, $locationId)),
            'queue' => $this->printing->problems($org, $locationId),
            'routes' => $db->routes($org),
            'areas' => $db->areas($org),
            'devices' => $db->devices($org, $locationId),
        ]);
    }

    public function save(Request $request, ?string $id = null): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $org = $ctx->organizationId;
        $existing = $id !== null ? $this->repo->printer($org, (int) $id) : null;
        if ($id !== null && $existing === null) {
            throw HttpException::notFound();
        }
        $in = new Input($request->all());
        $data = [
            'location_id' => $existing['location_id'] ?? $in->int('location_id', true, 1),
            'name' => $in->string('name', true, 60, 1),
            'transport' => $in->oneOf('transport', ['raw', 'epos'], true),
            'address' => $in->string('address', true, 100, 3),
            'bridge_device_id' => $in->int('bridge_device_id', false, 1),
            'paper_width_mm' => $in->int('paper_width_mm', true, 58, 80),
            'has_cutter' => (bool) ($request->all()['has_cutter'] ?? false),
            'has_drawer' => (bool) ($request->all()['has_drawer'] ?? false),
            'fallback_printer_id' => $in->int('fallback_printer_id', false, 1),
            'is_active' => (bool) ($request->all()['is_active'] ?? true),
        ];
        $in->validate();
        $this->authorizer->require($ctx, Permission::PRINTERS_MANAGE, (int) $data['location_id']);
        if (!in_array($data['paper_width_mm'], [58, 80], true)) {
            throw ValidationException::field('paper_width_mm', '58 of 80 mm.');
        }
        if (!self::localAddress((string) $data['address'])) {
            throw ValidationException::field('address', 'Gebruik het IP-adres in je eigen netwerk (bv. 192.168.1.50 of 192.168.1.50:9100).');
        }
        if ($data['bridge_device_id'] !== null && !$this->isBridge($org, (int) $data['bridge_device_id'], (int) $data['location_id'])) {
            throw ValidationException::field('bridge_device_id', 'Kies een gekoppelde print-bridge van deze vestiging.');
        }
        if ($data['fallback_printer_id'] !== null) {
            $fb = $this->repo->printer($org, (int) $data['fallback_printer_id']);
            if ($fb === null || $fb['location_id'] !== $data['location_id'] || ($id !== null && $fb['id'] === (int) $id)) {
                throw ValidationException::field('fallback_printer_id', 'Kies een andere printer van deze vestiging.');
            }
        }
        $printerId = $this->repo->savePrinter($org, $id !== null ? (int) $id : null, $data);
        $this->audit->record($org, $id === null ? 'printer.created' : 'printer.updated', (int) $data['location_id'], $ctx->userId, null, 'printer', $printerId, ['name' => $data['name'], 'address' => $data['address']]);

        return JsonResponse::data(['id' => $printerId], $id === null ? 201 : 200);
    }

    public function route(Request $request): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $org = $ctx->organizationId;
        $in = new Input($request->all());
        $areaId = $in->int('production_area_id', false, 1);
        $deviceId = $in->int('device_id', false, 1);
        $printerId = $in->int('printer_id', false, 1);
        $mode = $in->oneOf('mode', ['screen', 'printer', 'both', 'manual', 'auto'], true);
        $in->validate();
        if (($areaId === null) === ($deviceId === null)) {
            throw ValidationException::field('production_area_id', 'Kies een afdeling of een toestel.');
        }
        $printer = $printerId !== null ? $this->repo->printer($org, $printerId) : null;
        if ($printerId !== null && $printer === null) {
            throw ValidationException::field('printer_id', 'Onbekende printer.');
        }
        if ($areaId !== null) {
            if (!in_array($mode, ['screen', 'printer', 'both'], true)) {
                throw ValidationException::field('mode', 'Kies scherm, printer of beide.');
            }
            if ($mode !== 'screen' && $printer === null) {
                throw ValidationException::field('printer_id', 'Kies een printer.');
            }
            $this->authorizer->require($ctx, Permission::PRINTERS_MANAGE, $printer['location_id'] ?? null);
            if (!$this->areaExists($org, $areaId)) {
                throw ValidationException::field('production_area_id', 'Onbekende afdeling.');
            }
            $this->repo->setRoute($org, 'production_area_id', $areaId, $printerId, (string) $mode);
        } else {
            if (!in_array($mode, ['manual', 'auto'], true)) {
                throw ValidationException::field('mode', 'Kies manueel of automatisch.');
            }
            $device = $this->device($org, (int) $deviceId);
            if ($device === null || !in_array($device['type'], ['pos', 'tablet', 'handheld'], true)) {
                throw ValidationException::field('device_id', 'Kies een kassa, tablet of handheld.');
            }
            $this->authorizer->require($ctx, Permission::PRINTERS_MANAGE, (int) $device['location_id']);
            if ($printer !== null && $printer['location_id'] !== (int) $device['location_id']) {
                throw ValidationException::field('printer_id', 'Printer van een andere vestiging.');
            }
            $this->repo->setRoute($org, 'device_id', (int) $deviceId, $printerId, (string) $mode);
        }

        return JsonResponse::data(['routes' => $this->repo->routes($org)]);
    }

    public function test(Request $request, string $id): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $printer = $this->repo->printer($ctx->organizationId, (int) $id);
        if ($printer === null) {
            throw HttpException::notFound();
        }
        $this->authorizer->require($ctx, Permission::PRINTERS_MANAGE, $printer['location_id']);

        return JsonResponse::data(['job_id' => $this->printing->test($ctx->organizationId, (int) $id, $ctx->userId)], 201);
    }

    public function adminRetry(Request $request, string $id): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $printer = $this->repo->printer($ctx->organizationId, (int) $id);
        if ($printer === null) {
            throw HttpException::notFound();
        }
        $this->authorizer->require($ctx, Permission::PRINTERS_MANAGE, $printer['location_id']);

        return JsonResponse::data(['retried' => $this->printing->retry($ctx->organizationId, $printer['location_id'], (int) $id)]);
    }

    // ---------------------------------------------------------------- hulpfuncties

    /** Alleen adressen in een lokaal netwerk (de bridge mag nergens anders heen sturen). */
    public static function localAddress(string $address): bool
    {
        if (!preg_match('/^([A-Za-z0-9.-]{1,80})(?::(\d{1,5}))?$/', $address, $m)) {
            return false;
        }
        if (isset($m[2]) && ((int) $m[2] < 1 || (int) $m[2] > 65535)) {
            return false;
        }
        $host = strtolower($m[1]);
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE) === false && !str_starts_with($host, '127.') && $host !== '0.0.0.0';
        }

        return (bool) preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*\.(local|lan|home|internal)$/', $host) || (bool) preg_match('/^[a-z0-9-]+$/', $host);
    }

    /** @return array<string, mixed> */
    private function bridge(Request $request): array
    {
        $device = $request->attribute('device');
        if ($device['type'] !== 'print_bridge') {
            throw HttpException::forbidden('Alleen een print-bridge kan printjobs ophalen.');
        }

        return $device;
    }

    /** @param list<string> $anyOf */
    private function requireStaff(Request $request, array $anyOf): void
    {
        $staff = $request->attribute('staff');
        if ($staff === null || array_intersect($anyOf, $staff['permissions']) === []) {
            throw HttpException::forbidden('Je hebt geen recht voor deze actie.');
        }
    }

    private function isBridge(int $org, int $deviceId, int $locationId): bool
    {
        $d = $this->device($org, $deviceId);

        return $d !== null && $d['type'] === 'print_bridge' && (int) $d['location_id'] === $locationId;
    }

    /** @return array<string, mixed>|null */
    private function device(int $org, int $deviceId): ?array
    {
        return $this->repo->device($org, $deviceId);
    }

    private function areaExists(int $org, int $areaId): bool
    {
        return $this->repo->areaExists($org, $areaId);
    }
}
