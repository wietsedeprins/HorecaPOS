<?php

declare(strict_types=1);

namespace App\Modules\Stock;

use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\ValidationException;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Analytics\Csv;

/** Voorraad: beheer (stock.manage; bekijken ook met reports.view) en melding op de kassa. */
final class StockController
{
    public function __construct(
        private StockService $stock,
        private Authorizer $authorizer,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        [$org, $loc] = $this->location($request, false);

        return JsonResponse::data($this->stock->overview($org, $loc) + ['low' => $this->stock->low($org, $loc)]);
    }

    public function movements(Request $request): JsonResponse
    {
        [$org, $loc] = $this->location($request, false);
        $in = new Input(['product_id' => $request->query('product_id')]);
        $productId = $in->int('product_id', false, 1);
        $in->validate();

        return JsonResponse::data(['movements' => $this->stock->movements($org, $loc, $productId)]);
    }

    public function delivery(Request $request, string $id): JsonResponse
    {
        [$org, $loc, $userId] = $this->location($request, true);
        $in = new Input($request->all());
        $type = $in->oneOf('type', ['delivery', 'correction'], false) ?? 'delivery';
        $reason = $in->string('reason', $type === 'correction', 120, $type === 'correction' ? 3 : 0);
        $in->validate();

        return JsonResponse::data($this->stock->delivery($org, $loc, (int) $id, self::milli($request->all()['quantity'] ?? null, 'quantity', true), $reason, $userId, $type), 201);
    }

    public function count(Request $request, string $id): JsonResponse
    {
        [$org, $loc, $userId] = $this->location($request, true);
        $in = new Input($request->all());
        $reason = $in->string('reason', false, 120);
        $in->validate();

        return JsonResponse::data($this->stock->count($org, $loc, (int) $id, self::milli($request->all()['counted'] ?? null, 'counted', false), $reason, $userId), 201);
    }

    public function settings(Request $request, string $id): JsonResponse
    {
        [$org, $loc] = $this->location($request, true);
        $data = $request->all();
        $in = new Input($data);
        $unit = $in->string('unit', false, 16, 1);
        $in->validate();
        $s = ['auto_soldout' => (bool) ($data['auto_soldout'] ?? false)];
        if ($unit !== null) {
            $s['unit'] = $unit;
        }
        if (array_key_exists('minimum', $data)) {
            $s['min_milli'] = $data['minimum'] === null || $data['minimum'] === '' ? null : self::milli($data['minimum'], 'minimum', false);
        }
        $this->stock->settings($org, $loc, (int) $id, $s);

        return JsonResponse::data(['saved' => true]);
    }

    public function factor(Request $request, string $id): JsonResponse
    {
        [$org] = $this->location($request, true);
        $this->stock->setFactor($org, (int) $id, self::milli($request->all()['factor'] ?? null, 'factor', true));

        return JsonResponse::data(['saved' => true]);
    }

    /** Kassa: producten onder hun minimum. */
    public function low(Request $request): JsonResponse
    {
        $device = $request->attribute('device');
        if (!$this->stockOn((int) $device['organization_id'])) {
            return JsonResponse::data(['low' => []]);
        }

        return JsonResponse::data(['low' => $this->stock->low($device['organization_id'], $device['location_id'])]);
    }

    public function csv(Request $request): \App\Core\Http\Response
    {
        [$org, $loc] = $this->location($request, false);
        $rows = [['Categorie', 'Product', 'Eenheid', 'Voorraad', 'Minimum', 'Automatisch uitverkocht', 'Laatst geteld']];
        foreach ($this->stock->overview($org, $loc)['products'] as $p) {
            $rows[] = [$p['category'], $p['name'], $p['unit'], Csv::qty($p['on_hand_milli']), $p['min_milli'] !== null ? Csv::qty($p['min_milli']) : '', $p['auto_soldout'] ? 'ja' : 'nee', (string) $p['last_counted_at']];
        }
        $r = new \App\Core\Http\Response(Csv::build($rows), 200);
        $r->setHeader('Content-Type', 'text/csv; charset=utf-8');
        $r->setHeader('Content-Disposition', 'attachment; filename="voorraad.csv"');
        $r->setHeader('Cache-Control', 'private, no-store');

        return $r;
    }

    /** "1,5" / "1.5" / 2 → 1500 (duizendsten). */
    public static function milli(mixed $value, string $field, bool $nonZero): int
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (is_float($value)) {
            $value = rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
        }
        if (!is_string($value) || !preg_match('/^(-)?(\d{1,9})(?:[.,](\d{1,3}))?$/', trim($value), $m)) {
            throw ValidationException::field($field, 'Geef een getal, bv. 12 of 1,5.');
        }
        $milli = ((int) $m[2]) * 1000 + (int) str_pad($m[3] ?? '', 3, '0');
        $milli = $m[1] === '-' ? -$milli : $milli;
        if ($nonZero && $milli === 0) {
            throw ValidationException::field($field, 'Mag niet 0 zijn.');
        }

        return $milli;
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function location(Request $request, bool $write): array
    {
        $in = new Input(['location_id' => $request->query('location_id') ?? ($request->all()['location_id'] ?? null)]);
        $loc = (int) $in->int('location_id', true, 1);
        $in->validate();
        $ctx = $request->attribute('auth');
        if ($write || !$ctx->can(Permission::REPORTS_VIEW, $loc)) {
            $this->authorizer->require($ctx, Permission::STOCK_MANAGE, $loc);
        }
        if (!$this->stockOn($ctx->organizationId)) {
            throw \App\Core\Http\HttpException::conflict('feature_off', 'Voorraad staat uit (Beheer → Instellingen → Functies).');
        }

        return [$ctx->organizationId, $loc, $ctx->userId];
    }

    /** Sprint 13: functie voorraad aan? */
    private function stockOn(int $org): bool
    {
        return $this->stock->enabled($org);
    }
}
