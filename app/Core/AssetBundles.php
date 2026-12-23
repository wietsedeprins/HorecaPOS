<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Sprint 18 (P7): scripts die samen in één bestand gaan. scripts/publish-assets.php plakt ze aan
 * elkaar (elk bestand is een zelfstandige functie, de volgorde blijft); de pagina laadt dan één
 * bestand in plaats van negentien. Ontbreekt de bundel, dan laadt de pagina de losse bestanden.
 */
final class AssetBundles
{
    public const BUNDLES = [
        'beheer.bundle.js' => ['api.js', 'catalogus.js', 'catalogus-menus.js', 'zaalplan.js', 'receipt.js', 'rapporten.js', 'printers.js', 'terminals.js', 'analytics.js',
            'activity.js', 'offline-beheer.js', 'stock.js', 'leeggoed.js', 'jaaroverzicht.js', 'start.js', 'instellingen.js', 'qrbeheer.js', 'club.js', 'members.js', 'billing.js', 'hardware.js', 'vestigingen.js', 'beheer.js'],
    ];

    /** @return list<string> de bundel als die gepubliceerd is, anders de losse scripts */
    public static function scripts(string $bundle, string $publicDirectory): array
    {
        return is_file($publicDirectory . '/assets/js/' . $bundle) ? [$bundle] : self::BUNDLES[$bundle];
    }

    /** Inhoud van de bundel uit de bronbestanden. */
    public static function build(string $bundle, string $sourceDirectory): string
    {
        $out = '';
        foreach (self::BUNDLES[$bundle] as $file) {
            $out .= '/* ' . $file . " */\n" . rtrim((string) file_get_contents($sourceDirectory . '/' . $file)) . "\n;\n";
        }

        return $out;
    }
}
