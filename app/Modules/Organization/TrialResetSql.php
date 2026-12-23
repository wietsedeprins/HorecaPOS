<?php

declare(strict_types=1);

namespace App\Modules\Organization;

/**
 * Nulstelling na het proefdraaien (live-sprint L6): een SQL-script dat de uitbater ZELF in phpMyAdmin
 * uitvoert. Wist alleen transactiegegevens (bestellingen, tickets, journaal, Z, kassalade,
 * terminalbetalingen, printopdrachten, voorraadbewegingen) en behoudt alle instellingen en de audit-log.
 *
 * Beveiligingen (het script stopt bij de eerste fout; phpMyAdmin voert daarna niets meer uit):
 *  1. de laatste proefdag moet ingevuld zijn (JJJJ-MM-DD) en mag niet in de toekomst liggen;
 *  2. er mag geen ticket of Z-rapport zijn NA die dag (dat zouden echte gegevens zijn);
 *  3. de database moet op de versie van de live-sprint staan.
 * Alles gebeurt in één transactie: stopt het halverwege, dan blijft alles zoals het was.
 */
final class TrialResetSql
{
    public const REQUIRED_MIGRATION = '2026_11_23_000003_add_vat_regime';

    /** Tabellen in een volgorde die de foreign keys respecteert (verwijzende rijen eerst). */
    private const DELETES = [
        // Sprint 19: dagtabel van de omzet (afgeleid van de tickets).
        // Sprint 21A: markeringen van offline verkoop.
        'POS_offline_issues' => null,
        // Sprint 23: teruggegeven en afgeboekte waarborgen, leeggoed bij leveranciers (leveranciers zelf blijven).
        'POS_deposit_return_lines' => null,
        'POS_deposit_returns' => null,
        'POS_supplier_empties' => null,
        'POS_daily_product_sales' => null,
        'POS_daily_sales' => null,
        // Sprint 12: logboek van de digitale drankkaart en lidgeld (verwijzen naar tickets).
        'POS_member_token_movements' => null,
        'POS_member_fees' => null,
        'POS_print_jobs' => null,
        'POS_stock_movements' => null,
        'POS_ticket_payments' => null,
        'POS_ticket_vat' => null,
        'POS_ticket_lines' => 'refund_of_ticket_line_id',
        'POS_terminal_payments' => 'refund_of_id',
        'POS_tickets' => 'refund_of_ticket_id',
        'POS_cash_movements' => null,
        'POS_cash_sessions' => null,
        'POS_kiosk_orders' => null,
        'POS_guest_order_lines' => null,
        'POS_guest_orders' => null,
        'POS_order_line_modifiers' => null,
        'POS_order_lines' => null,
        'POS_order_sends' => null,
        'POS_order_batches' => null,
        'POS_order_events' => null,
        'POS_orders' => 'merged_into_order_id',
        'POS_z_reports' => null,
        'POS_fiscal_journal' => null,
        'POS_journal_heads' => null,
        'POS_ticket_counters' => null,
        'POS_order_counters' => null,
    ];

    /** @return list<string> de tabellen die leeggemaakt worden */
    public static function tables(): array
    {
        return array_keys(self::DELETES);
    }

    public static function build(string $lastTrialDay = 'JJJJ-MM-DD'): string
    {
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $lastTrialDay) === 1 ? $lastTrialDay : 'JJJJ-MM-DD';
        $out = [
            '-- HorecaPOS: NULSTELLING NA HET PROEFDRAAIEN (eenmalig)',
            '--',
            '-- Wist ALLE bestellingen, tickets, betalingen, Z-rapporten, het journaal, kassalades,',
            '-- terminalbetalingen, printopdrachten en voorraadbewegingen (de voorraad gaat naar 0).',
            '-- Behoudt: catalogus, prijzen, personeel, rollen, zaalplan, toestellen, printers,',
            '-- betaalterminal, voorraadinstellingen en de audit-log.',
            '--',
            '-- VOORAF:',
            '--   1. Beheer > Rapporten > Boekhouding & archief: download het archief van de proefperiode.',
            '--   2. phpMyAdmin > Exporteren: maak een back-up van de database.',
            '--   3. Vul hieronder de LAATSTE PROEFDAG in (de dag vóór je echte start), bv. 2026-11-30.',
            '--',
            '-- Het script weigert (en wijzigt niets) als de datum ontbreekt of in de toekomst ligt,',
            '-- of als er een ticket of Z-rapport is van NA die dag.',
            '',
            'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;',
            "SET time_zone = '+00:00';",
            '',
            '-- >>> PAS DEZE REGEL AAN <<<',
            "SET @laatste_proefdag = '" . $day . "';",
            '',
            '-- Beveiliging 1: datum ingevuld en niet in de toekomst.',
            'CREATE TEMPORARY TABLE pos_nulstelling_datum (ok TINYINT NOT NULL, CONSTRAINT STOP_vul_bovenaan_een_geldige_laatste_proefdag_in CHECK (ok = 1));',
            "INSERT INTO pos_nulstelling_datum SELECT CASE WHEN @laatste_proefdag NOT REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' THEN 0 WHEN @laatste_proefdag > UTC_DATE() THEN 0 ELSE 1 END;",
            '',
            '-- Beveiliging 2: geen tickets of Z-rapporten na de laatste proefdag (dat zijn echte gegevens).',
            'CREATE TEMPORARY TABLE pos_nulstelling_echt (ok TINYINT NOT NULL, CONSTRAINT STOP_er_zijn_al_tickets_of_Z_rapporten_na_de_laatste_proefdag CHECK (ok = 1));',
            'INSERT INTO pos_nulstelling_echt SELECT IF(EXISTS(SELECT 1 FROM POS_tickets WHERE business_date > @laatste_proefdag)'
                . ' OR EXISTS(SELECT 1 FROM POS_z_reports WHERE business_date > @laatste_proefdag), 0, 1);',
            '',
            '-- Beveiliging 3: de database staat op de versie van de live-sprint.',
            'CREATE TEMPORARY TABLE pos_nulstelling_versie (ok TINYINT NOT NULL, CONSTRAINT STOP_installeer_eerst_de_update_van_de_live_sprint CHECK (ok = 1));',
            "INSERT INTO pos_nulstelling_versie SELECT IF(EXISTS(SELECT 1 FROM POS_schema_migrations WHERE version = '" . self::REQUIRED_MIGRATION . "'), 1, 0);",
            '',
            'START TRANSACTION;',
        ];
        foreach (self::DELETES as $table => $selfRef) {
            if ($selfRef !== null) {
                $out[] = "DELETE FROM $table WHERE $selfRef IS NOT NULL;";
            }
            $out[] = "DELETE FROM $table;";
        }
        $out[] = 'UPDATE POS_stock_items SET on_hand_milli = 0, last_counted_at = NULL;';
        $out[] = 'UPDATE POS_members SET token_balance = 0;';
        $out[] = "INSERT INTO POS_audit_log (organization_id, location_id, occurred_at, action, details)\n"
            . "    SELECT id, NULL, UTC_TIMESTAMP(3), 'trial.reset', JSON_OBJECT('laatste_proefdag', @laatste_proefdag) FROM POS_organizations;";
        $out[] = 'COMMIT;';
        $out[] = '';
        $out[] = 'DROP TEMPORARY TABLE pos_nulstelling_datum, pos_nulstelling_echt, pos_nulstelling_versie;';
        $out[] = "SELECT 'Nulstelling klaar: de kassa begint bij ticket 1.' AS resultaat;";

        return implode("\n", $out) . "\n";
    }
}
