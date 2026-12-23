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

    /** @return array<string, array{nl: string, fr: string, en: string}> */
    public static function catalog(): array
    {
        return [
            'gluten' => ['nl' => 'Gluten', 'fr' => 'Gluten', 'en' => 'Gluten'],
            'crustaceans' => ['nl' => 'Schaaldieren', 'fr' => 'Crustacés', 'en' => 'Crustaceans'],
            'eggs' => ['nl' => 'Eieren', 'fr' => 'Œufs', 'en' => 'Eggs'],
            'fish' => ['nl' => 'Vis', 'fr' => 'Poisson', 'en' => 'Fish'],
            'peanuts' => ['nl' => 'Pinda\'s', 'fr' => 'Arachides', 'en' => 'Peanuts'],
            'soy' => ['nl' => 'Soja', 'fr' => 'Soja', 'en' => 'Soy'],
            'milk' => ['nl' => 'Melk', 'fr' => 'Lait', 'en' => 'Milk'],
            'nuts' => ['nl' => 'Noten', 'fr' => 'Fruits à coque', 'en' => 'Tree nuts'],
            'celery' => ['nl' => 'Selder', 'fr' => 'Céleri', 'en' => 'Celery'],
            'mustard' => ['nl' => 'Mosterd', 'fr' => 'Moutarde', 'en' => 'Mustard'],
            'sesame' => ['nl' => 'Sesamzaad', 'fr' => 'Sésame', 'en' => 'Sesame'],
            'sulphites' => ['nl' => 'Sulfiet', 'fr' => 'Sulfites', 'en' => 'Sulphites'],
            'lupin' => ['nl' => 'Lupine', 'fr' => 'Lupin', 'en' => 'Lupin'],
            'molluscs' => ['nl' => 'Weekdieren', 'fr' => 'Mollusques', 'en' => 'Molluscs'],
        ];
    }

    public static function exists(string $code): bool
    {
        return array_key_exists($code, self::catalog());
    }
}
