<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

use App\Core\Database\Database;
use App\Core\Http\ValidationException;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Organization\OrganizationSettings;

/**
 * Productlijst importeren uit CSV (Excel/Numbers: "Opslaan als CSV").
 *
 * Kolommen (eerste regel, volgorde vrij, hoofdletters maken niet uit):
 *   categorie; product; variant; prijs; prijs_meenemen; btw_ter_plaatse; btw_meenemen; afdeling; plu
 * Verplicht: categorie, product, prijs, btw_ter_plaatse, btw_meenemen.
 * Niet btw-plichtig (live-sprint): de btw-kolommen zijn optioneel en worden genegeerd; elk product krijgt D (0 %).
 * Meerdere regels met dezelfde categorie + product = varianten van één product.
 * Scheidingsteken ; of , (automatisch herkend). Prijs als 3,50 of 3.50.
 *
 * Alles of niets: bij één foute regel wordt niets geïmporteerd.
 */
final class CsvImporter
{
    public const MAX_BYTES = 1_000_000;
    public const MAX_LINES = 2000;
    private const REQUIRED = ['categorie', 'product', 'prijs', 'btw_ter_plaatse', 'btw_meenemen'];
    private const KNOWN = ['categorie', 'product', 'variant', 'prijs', 'prijs_meenemen', 'btw_ter_plaatse', 'btw_meenemen', 'afdeling', 'plu'];

    public function __construct(
        private Database $db,
        private CatalogRepository $catalog,
        private CatalogService $service,
        private Authorizer $authz,
        private AuditLogger $audit,
        private OrganizationSettings $settings,
    ) {
    }

    /**
     * @return array{valid: bool, imported: bool, errors: list<array{line: int, message: string}>, summary: array<string, int>}
     */
    public function run(AuthContext $ctx, string $csv, bool $dryRun): array
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        [$products, $errors, $summary] = $this->analyse($ctx->organizationId, $csv);

        if ($errors !== [] || $dryRun) {
            return ['valid' => $errors === [], 'imported' => false, 'errors' => $errors, 'summary' => $summary];
        }

        $this->db->transaction(function () use ($ctx, $products, $summary): void {
            $categoryIds = [];
            $areaIds = [];
            foreach ($products as $p) {
                $catKey = mb_strtolower($p['category']);
                if (!isset($categoryIds[$catKey])) {
                    $categoryIds[$catKey] = $this->catalog->findTopCategoryByName($ctx->organizationId, $p['category'])
                        ?? $this->service->saveCategory($ctx, null, ['name' => $p['category']]);
                }
                $areaId = null;
                if ($p['area'] !== null) {
                    $areaKey = mb_strtolower($p['area']);
                    if (!isset($areaIds[$areaKey])) {
                        $areaIds[$areaKey] = $this->findAreaByName($ctx->organizationId, $p['area'])
                            ?? $this->service->saveArea($ctx, null, ['name' => $p['area']]);
                    }
                    $areaId = $areaIds[$areaKey];
                }
                $this->service->saveProduct($ctx, null, [
                    'category_id' => $categoryIds[$catKey],
                    'production_area_id' => $areaId,
                    'name' => $p['name'],
                    'tax_label_eat_in' => $p['tax_eat_in'],
                    'tax_label_take_away' => $p['tax_take_away'],
                    'variants' => $p['variants'],
                ]);
            }
            $this->audit->record($ctx->organizationId, 'catalog.imported', null, $ctx->userId, null, null, null, $summary);
        });

        return ['valid' => true, 'imported' => true, 'errors' => [], 'summary' => $summary];
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: list<array{line: int, message: string}>, 2: array<string, int>}
     */
    public function analyse(int $org, string $csv): array
    {
        $exempt = $this->settings->isExempt($org);
        $errors = [];
        $fail = static function (int $line, string $message) use (&$errors): void {
            $errors[] = ['line' => $line, 'message' => $message];
        };
        if (strlen($csv) > self::MAX_BYTES) {
            $fail(0, 'Bestand is groter dan 1 MB.');
            return [[], $errors, []];
        }
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv; // BOM van Excel
        if (!mb_check_encoding($csv, 'UTF-8')) {
            $csv = mb_convert_encoding($csv, 'UTF-8', 'Windows-1252'); // oudere Excel-export
        }
        $lines = preg_split('/\r\n|\r|\n/', trim($csv)) ?: [];
        if (count($lines) < 2) {
            $fail(0, 'Geen gegevens: verwacht een kopregel en minstens één productregel.');
            return [[], $errors, []];
        }
        if (count($lines) > self::MAX_LINES + 1) {
            $fail(0, 'Maximaal ' . self::MAX_LINES . ' regels per import.');
            return [[], $errors, []];
        }

        $delimiter = substr_count($lines[0], ';') >= substr_count($lines[0], ',') ? ';' : ',';
        $header = array_map(static fn (string $h): string => str_replace([' ', '-'], '_', mb_strtolower(trim($h))), str_getcsv($lines[0], $delimiter, '"', ''));
        foreach (array_diff(self::REQUIRED, $exempt ? ['btw_ter_plaatse', 'btw_meenemen'] : []) as $column) {
            if (!in_array($column, $header, true)) {
                $fail(1, "Kolom \"$column\" ontbreekt in de kopregel.");
            }
        }
        foreach ($header as $column) {
            if ($column !== '' && !in_array($column, self::KNOWN, true)) {
                $fail(1, "Onbekende kolom \"$column\".");
            }
        }
        if ($errors !== []) {
            return [[], $errors, []];
        }

        $groups = [];
        $plus = [];
        foreach (array_slice($lines, 1) as $i => $rawLine) {
            $lineNo = $i + 2;
            if (trim($rawLine) === '') {
                continue;
            }
            $cells = str_getcsv($rawLine, $delimiter, '"', '');
            $row = [];
            foreach ($header as $col => $name) {
                $row[$name] = trim((string) ($cells[$col] ?? ''));
            }
            foreach ($row as $value) {
                if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
                    $fail($lineNo, 'Ongeldige tekens.');
                    continue 2;
                }
            }
            $category = $row['categorie'];
            $name = $row['product'];
            $variant = ($row['variant'] ?? '') !== '' ? $row['variant'] : null;
            $price = Vat::parseEuro($row['prijs']);
            $takeAway = ($row['prijs_meenemen'] ?? '') !== '' ? Vat::parseEuro($row['prijs_meenemen']) : null;
            $taxEatIn = $exempt ? 'D' : strtoupper($row['btw_ter_plaatse']);
            $taxTakeAway = $exempt ? 'D' : strtoupper($row['btw_meenemen']);
            $area = ($row['afdeling'] ?? '') !== '' ? $row['afdeling'] : null;
            $plu = ($row['plu'] ?? '') !== '' ? $row['plu'] : null;

            $lineErrors = [];
            if ($category === '' || mb_strlen($category) > 60) {
                $lineErrors[] = 'categorie verplicht (max. 60 tekens)';
            }
            if ($name === '' || mb_strlen($name) > 100) {
                $lineErrors[] = 'product verplicht (max. 100 tekens)';
            }
            if ($variant !== null && mb_strlen($variant) > 40) {
                $lineErrors[] = 'variant max. 40 tekens';
            }
            if ($price === null) {
                $lineErrors[] = 'ongeldige prijs "' . $row['prijs'] . '" (bv. 3,50)';
            }
            if (($row['prijs_meenemen'] ?? '') !== '' && $takeAway === null) {
                $lineErrors[] = 'ongeldige meeneemprijs';
            }
            if (!in_array($taxEatIn, Vat::LABELS, true) || !in_array($taxTakeAway, Vat::LABELS, true)) {
                $lineErrors[] = 'btw-label moet A, B, C of D zijn';
            }
            if ($area !== null && mb_strlen($area) > 50) {
                $lineErrors[] = 'afdeling max. 50 tekens';
            }
            if ($plu !== null) {
                if (mb_strlen($plu) > 20) {
                    $lineErrors[] = 'plu max. 20 tekens';
                } elseif (isset($plus[$plu]) || $this->catalog->pluTaken($org, $plu)) {
                    $lineErrors[] = "plu \"$plu\" is al in gebruik";
                }
                $plus[$plu] = true;
            }
            if ($lineErrors !== []) {
                $fail($lineNo, ucfirst(implode('; ', $lineErrors)) . '.');
                continue;
            }

            $key = mb_strtolower($category) . "\0" . mb_strtolower($name);
            if (!isset($groups[$key])) {
                $groups[$key] = ['line' => $lineNo, 'category' => $category, 'name' => $name, 'tax_eat_in' => $taxEatIn, 'tax_take_away' => $taxTakeAway, 'area' => $area, 'variants' => [], 'variant_names' => []];
            } elseif ($groups[$key]['tax_eat_in'] !== $taxEatIn || $groups[$key]['tax_take_away'] !== $taxTakeAway) {
                $fail($lineNo, 'Varianten van hetzelfde product moeten dezelfde btw-labels hebben.');
                continue;
            }
            $variantKey = mb_strtolower((string) $variant);
            if (isset($groups[$key]['variant_names'][$variantKey])) {
                $fail($lineNo, 'Dubbele variant "' . ($variant ?? '(zonder naam)') . '" voor dit product.');
                continue;
            }
            $groups[$key]['variant_names'][$variantKey] = true;
            $groups[$key]['variants'][] = ['name' => $variant, 'price_cents' => $price, 'take_away_price_cents' => $takeAway, 'plu' => $plu];
        }

        $newCategories = [];
        $newAreas = [];
        $variantCount = 0;
        foreach ($groups as $g) {
            if (count($g['variants']) > 1 && in_array(null, array_column($g['variants'], 'name'), true)) {
                $fail($g['line'], 'Product "' . $g['name'] . '" heeft meerdere regels: geef elke variant een naam.');
            }
            if (count($g['variants']) > 20) {
                $fail($g['line'], 'Product "' . $g['name'] . '" heeft meer dan 20 varianten.');
            }
            $categoryId = $this->catalog->findTopCategoryByName($org, $g['category']);
            if ($categoryId === null) {
                $newCategories[mb_strtolower($g['category'])] = true;
            } elseif ($this->catalog->productNameExists($org, $categoryId, $g['name'])) {
                $fail($g['line'], 'Product "' . $g['name'] . '" bestaat al in categorie "' . $g['category'] . '".');
            }
            if ($g['area'] !== null && $this->findAreaByName($org, $g['area']) === null) {
                $newAreas[mb_strtolower($g['area'])] = true;
            }
            $variantCount += count($g['variants']);
        }
        usort($errors, static fn (array $a, array $b): int => $a['line'] <=> $b['line']);

        return [array_values($groups), $errors, [
            'products' => count($groups),
            'variants' => $variantCount,
            'new_categories' => count($newCategories),
            'new_areas' => count($newAreas),
        ]];
    }

    private function findAreaByName(int $org, string $name): ?int
    {
        foreach ($this->catalog->areas($org) as $area) {
            if (mb_strtolower($area['name']) === mb_strtolower($name)) {
                return $area['id'];
            }
        }

        return null;
    }
}
