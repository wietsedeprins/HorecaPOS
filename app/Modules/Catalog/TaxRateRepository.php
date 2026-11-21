<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

use App\Core\Database\Database;
use DateTimeImmutable;

final class TaxRateRepository
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Geldende tarieven op een (Belgische kalender)datum.
     *
     * @return array<string, array{rate_basis_points: int, description: string}> label => tarief
     */
    public function ratesOn(DateTimeImmutable $date, string $countryCode = 'BE'): array
    {
        $day = $date->format('Y-m-d');
        $rows = $this->db->query(
            'SELECT label, rate_basis_points, description FROM POS_tax_rates
              WHERE country_code = ? AND valid_from <= ? AND (valid_until IS NULL OR valid_until > ?)
              ORDER BY label, valid_from DESC',
            [$countryCode, $day, $day],
        )->fetchAll();
        $rates = [];
        foreach ($rows as $row) {
            $rates[$row['label']] ??= ['rate_basis_points' => (int) $row['rate_basis_points'], 'description' => (string) $row['description']];
        }

        return $rates;
    }
}
