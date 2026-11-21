<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

/**
 * De 14 allergenen uit bijlage II van EU-verordening 1169/2011.
 * Codes zijn vast (ook bewaakt met een CHECK in de database).
 */
final class Allergen
{
    public const LEVELS = ['contains', 'may_contain'];

    /** @return array<string, array{nl: string, fr: string}> */
    public static function catalog(): array
    {
        return [
            'gluten' => ['nl' => 'Gluten', 'fr' => 'Gluten'],
            'crustaceans' => ['nl' => 'Schaaldieren', 'fr' => 'Crustacés'],
            'eggs' => ['nl' => 'Eieren', 'fr' => 'Œufs'],
            'fish' => ['nl' => 'Vis', 'fr' => 'Poisson'],
            'peanuts' => ['nl' => 'Pinda\'s', 'fr' => 'Arachides'],
            'soy' => ['nl' => 'Soja', 'fr' => 'Soja'],
            'milk' => ['nl' => 'Melk', 'fr' => 'Lait'],
            'nuts' => ['nl' => 'Noten', 'fr' => 'Fruits à coque'],
            'celery' => ['nl' => 'Selder', 'fr' => 'Céleri'],
            'mustard' => ['nl' => 'Mosterd', 'fr' => 'Moutarde'],
            'sesame' => ['nl' => 'Sesamzaad', 'fr' => 'Sésame'],
            'sulphites' => ['nl' => 'Sulfiet', 'fr' => 'Sulfites'],
            'lupin' => ['nl' => 'Lupine', 'fr' => 'Lupin'],
            'molluscs' => ['nl' => 'Weekdieren', 'fr' => 'Mollusques'],
        ];
    }

    public static function exists(string $code): bool
    {
        return array_key_exists($code, self::catalog());
    }
}
