<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Modules\Analytics\ZipWriter;
use App\Modules\Audit\AuditLogger;
use PDO;

/**
 * Gegevens van één organisatie (Sprint 10, N10): volledige export (ZIP), nulstelling van de
 * kassagegevens en definitief verwijderen. Elke tabel met een organization_id staat hieronder
 * (een test controleert dat er geen ontbreekt).
 *
 *  - Export: alle rijen van de organisatie als JSON Lines, ZONDER geheimen (wachtwoord- en
 *    PIN-hashes, sleutels van de betaalterminal, tweestapsverificatie, herstelcodes, e-mailteksten
 *    met eenmalige links).
 *  - Nulstellen (eigenaar): dezelfde tabellen als de nulstelling na het proefdraaien, maar alleen
 *    voor deze organisatie; vereist een export van de laatste 24 uur, de naam als bevestiging en
 *    het wachtwoord. Niet voor btw-plichtige organisaties (wettelijke bewaarplicht).
 *  - Verwijderen (platformbeheer): alleen na opzegging en na de bewaartermijn, of voor een proef
 *    die nooit betaald werd en al lang verlopen is.
 */
final class OrganizationData
{
    /** Tabellen met organization_id, in een volgorde die de foreign keys respecteert (verwijzende rijen eerst). */
    public const TABLES = [
        'POS_offline_issues', 'POS_deposit_return_lines', 'POS_deposit_returns', 'POS_supplier_empties', 'POS_suppliers', 'POS_daily_product_sales', 'POS_daily_sales', 'POS_hw_rental_units', 'POS_hw_rentals', 'POS_hw_order_lines', 'POS_hw_orders',
        'POS_member_token_movements', 'POS_member_fees', 'POS_print_jobs', 'POS_stock_movements', 'POS_ticket_payments', 'POS_ticket_vat', 'POS_ticket_lines',
        'POS_kiosk_orders', 'POS_terminal_payments', 'POS_tickets', 'POS_cash_movements', 'POS_cash_sessions', 'POS_guest_order_lines', 'POS_guest_orders', 'POS_order_line_modifiers',
        'POS_order_lines', 'POS_order_sends', 'POS_order_batches', 'POS_order_events', 'POS_orders', 'POS_z_reports',
        'POS_fiscal_journal', 'POS_journal_heads', 'POS_stock_items', 'POS_event_prices', 'POS_event_costs', 'POS_qr_points', 'POS_events',
        'POS_cash_categories', 'POS_print_routes', 'POS_printers', 'POS_payment_terminals', 'POS_payment_providers',
        'POS_device_production_areas', 'POS_devices', 'POS_tables', 'POS_floor_areas', 'POS_variant_location_settings',
        'POS_product_modifier_groups', 'POS_product_allergens', 'POS_modifier_allergens', 'POS_modifiers', 'POS_modifier_groups',
        'POS_translations', 'POS_product_suggestions', 'POS_menu_slot_options', 'POS_menu_slots', 'POS_menus',
        'POS_product_images', 'POS_product_variants', 'POS_products', 'POS_categories', 'POS_production_areas', 'POS_user_recovery_codes',
        'POS_user_mfa', 'POS_user_location_roles', 'POS_roles', 'POS_users', 'POS_locations', 'POS_support_grants',
        'POS_billing_payments', 'POS_mail_outbox', 'POS_audit_log', 'POS_subscriptions', 'POS_platform_audit', 'POS_invoices', 'POS_members',
    ];

    /** Nooit in de export: hele tabellen en kolommen met geheimen. */
    private const SKIP_TABLES = ['POS_user_mfa', 'POS_user_recovery_codes'];
    private const SKIP_COLUMNS = [
        'POS_users' => ['password_hash', 'pin_hash'],
        'POS_devices' => ['token_hash', 'pairing_code_hash'],
        'POS_members' => ['card_token_hash', 'card_token_encrypted'],
        'POS_tables' => ['qr_token_hash', 'qr_token_encrypted'],
        'POS_qr_points' => ['qr_token_hash', 'qr_token_encrypted'],
        'POS_printers' => ['sdp_token_hash'],
        'POS_payment_providers' => ['api_key_encrypted', 'affiliate_key_encrypted', 'webhook_token_encrypted', 'webhook_token_hash'],
        'POS_mail_outbox' => ['body'],
        'POS_product_images' => ['image'], // Sprint 25: foto's (binair) niet in de JSON-export
    ];

    /** Kolommen die naar een rij in dezelfde tabel verwijzen: die rijen eerst wissen. */
    private const SELF_REFERENCES = [
        'POS_ticket_lines' => 'refund_of_ticket_line_id',
        'POS_terminal_payments' => 'refund_of_id',
        'POS_tickets' => 'refund_of_ticket_id',
        'POS_orders' => 'merged_into_order_id',
    ];

    public const EXPORT_VALID_SECONDS = 86400;

    public function __construct(
        private Database $db,
        private ClockInterface $clock,
        private AuditLogger $audit,
    ) {
    }

    /** Bouwt de ZIP in een tijdelijk bestand en noteert de export. @return string pad */
    public function export(int $org, ?int $userId): string
    {
        $name = $this->name($org);
        $path = (string) tempnam(sys_get_temp_dir(), 'hpx');
        $zip = new ZipWriter($path);
        $counts = [];
        $pdo = $this->db->pdo();
        // PHP 8.4+: Pdo\Mysql::ATTR_USE_BUFFERED_QUERY (de oude constante is afgekeurd in 8.5); PHP 8.3: PDO::MYSQL_ATTR_…
        $buffered = defined('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') ? constant('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') : constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
        foreach (self::TABLES as $table) {
            if (in_array($table, self::SKIP_TABLES, true)) {
                continue;
            }
            $skip = array_flip(self::SKIP_COLUMNS[$table] ?? []);
            $tmp = fopen('php://temp/maxmemory:4194304', 'w+b');
            $n = 0;
            // Niet gebufferd: grote tabellen (journaal) passen niet in het geheugen van gedeelde hosting.
            $pdo->setAttribute($buffered, false);
            try {
                $stmt = $pdo->prepare("SELECT * FROM $table WHERE organization_id = ?");
                $stmt->execute([$org]);
                while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    fwrite($tmp, json_encode(array_diff_key($row, $skip), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
                    $n++;
                }
                $stmt->closeCursor();
            } finally {
                $pdo->setAttribute($buffered, true);
            }
            $zip->addStream('gegevens/' . $table . '.jsonl', $tmp);
            fclose($tmp);
            $counts[$table] = $n;
        }
        $now = $this->clock->now();
        $zip->addString('LEESMIJ.txt', implode("\r\n", [
            'HorecaPOS - volledige export van "' . $name . '"',
            'Gemaakt op ' . $now->format('Y-m-d H:i') . ' (UTC)',
            '',
            'Map gegevens/: per tabel een bestand in JSON Lines (één record per regel, UTF-8).',
            'Bedragen staan in eurocent (bv. 250 = EUR 2,50). Tijden staan in UTC.',
            'Niet opgenomen (geheimen): wachtwoord- en PIN-hashes, sleutels van de betaalterminal,',
            'tweestapsverificatie en herstelcodes, en de tekst van verstuurde e-mails.',
            'Voor de boekhouding is het maandarchief (Beheer > Rapporten) handiger.',
            '',
            'Aantal records per tabel:',
        ]) . "\r\n" . implode("\r\n", array_map(static fn (string $t, int $n): string => "  $t: $n", array_keys($counts), $counts)) . "\r\n");
        $zip->close();
        $this->db->query('UPDATE POS_subscriptions SET exported_at = ? WHERE organization_id = ?', [SystemClock::toDb($now), $org]);
        $this->audit->record($org, 'organization.exported', null, $userId, null, 'organization', $org);

        return $path;
    }

    /** Wist de kassagegevens (zoals de nulstelling na het proefdraaien), alleen voor deze organisatie. */
    public function reset(int $org, int $userId, string $confirmName): void
    {
        $o = $this->db->query('SELECT name, vat_regime FROM POS_organizations WHERE id = ?', [$org])->fetch();
        if ($o === false) {
            throw HttpException::notFound();
        }
        if ($o['vat_regime'] !== 'exempt') {
            throw HttpException::conflict('retention_required', 'Een btw-plichtige organisatie moet haar kassagegevens 7 jaar bewaren; nulstellen kan niet.');
        }
        if (trim($confirmName) !== (string) $o['name']) {
            throw HttpException::conflict('confirm_required', 'Typ de naam van je organisatie exact over om te bevestigen.');
        }
        $this->requireRecentExport($org);
        $locations = $this->locations($org);
        $this->db->transaction(function () use ($org, $userId, $locations): void {
            foreach (\App\Modules\Organization\TrialResetSql::tables() as $table) {
                if (in_array($table, ['POS_ticket_counters', 'POS_order_counters'], true)) {
                    $this->deleteForLocations($table, $locations);
                    continue;
                }
                $this->deleteForOrg($table, $org);
            }
            $this->db->query('UPDATE POS_stock_items SET on_hand_milli = 0, last_counted_at = NULL WHERE organization_id = ?', [$org]);
            $this->db->query('UPDATE POS_members SET token_balance = 0 WHERE organization_id = ?', [$org]);
            $this->audit->record($org, 'organization.reset', null, $userId, null, 'organization', $org);
        });
    }

    /** Is deze organisatie te verwijderen? @return string|null reden waarom niet */
    public function whyNotDeletable(int $org): ?string
    {
        $s = $this->db->query('SELECT * FROM POS_subscriptions WHERE organization_id = ?', [$org])->fetch();
        if ($s === false) {
            return 'Geen abonnement gevonden.';
        }
        $now = $this->clock->now();
        // Sprint 16: geen lopende hardwarebestelling of huur (toestellen onderweg of borg nog niet terug).
        if ($this->db->query("SELECT (SELECT COUNT(*) FROM POS_hw_orders WHERE organization_id = ? AND status IN ('paid', 'shipped'))
                                   + (SELECT COUNT(*) FROM POS_hw_rentals WHERE organization_id = ? AND status IN ('paid', 'out', 'returned'))", [$org, $org])->fetchColumn() > 0) {
            return 'Er loopt nog een hardwarebestelling of huur.';
        }
        if ((int) $s['complimentary'] === 1) {
            return 'Gratis organisatie: zet eerst "gratis" uit.';
        }
        if ($s['cancelled_at'] !== null) {
            return $s['delete_after'] !== null && $this->date((string) $s['delete_after']) <= $now
                ? null : 'De bewaartermijn na de opzegging loopt nog (tot ' . substr((string) $s['delete_after'], 0, 10) . ').';
        }
        // Nooit betaald: proef + respijt + bewaartermijn voorbij.
        if ($s['paid_until'] === null) {
            $until = $this->date((string) $s['trial_ends_at'])->modify('+' . (14 + 90) . ' days');

            return $until <= $now ? null : 'Proef nog niet lang genoeg verlopen (verwijderen kan vanaf ' . $until->format('Y-m-d') . ').';
        }

        return 'Niet opgezegd.';
    }

    /** Verwijdert de organisatie en al haar gegevens definitief (platformbeheer). */
    public function delete(int $org, string $confirmName): string
    {
        $name = $this->name($org);
        if (trim($confirmName) !== $name) {
            throw HttpException::conflict('confirm_required', 'Typ de naam van de organisatie exact over om te bevestigen.');
        }
        $why = $this->whyNotDeletable($org);
        if ($why !== null) {
            throw HttpException::conflict('not_deletable', $why);
        }
        $locations = $this->locations($org);
        $this->db->transaction(function () use ($org, $locations): void {
            foreach (self::SELF_REFERENCES as $table => $column) {
                $this->db->query("UPDATE $table SET $column = NULL WHERE organization_id = ? AND $column IS NOT NULL", [$org]);
            }
            $this->db->query('DELETE FROM POS_email_tokens WHERE user_id IN (SELECT id FROM POS_users WHERE organization_id = ?)', [$org]);
            $this->deleteForLocations('POS_ticket_counters', $locations);
            $this->deleteForLocations('POS_order_counters', $locations);
            // Wederzijdse verwijzingen (o.a. gebruikers die door een gebruiker werden aangemaakt): tijdelijk zonder controle,
            // binnen één organisatie (samengestelde sleutels: geen verwijzingen naar andere organisaties).
            $this->db->query('SET FOREIGN_KEY_CHECKS = 0');
            try {
                // Facturen blijven 7 jaar (boekhouding van HorecaPOS), los van de organisatie: momentopname staat erin.
                $this->db->query('UPDATE POS_invoices SET organization_id = NULL WHERE organization_id = ?', [$org]);
                foreach (self::TABLES as $table) {
                    if (!in_array($table, ['POS_platform_audit', 'POS_invoices'], true)) {
                        $this->db->query("DELETE FROM $table WHERE organization_id = ?", [$org]);
                    }
                }
                $this->db->query('DELETE FROM POS_organizations WHERE id = ?', [$org]);
            } finally {
                $this->db->query('SET FOREIGN_KEY_CHECKS = 1');
            }
        });

        return $name;
    }

    private function requireRecentExport(int $org): void
    {
        $at = $this->db->query('SELECT exported_at FROM POS_subscriptions WHERE organization_id = ?', [$org])->fetchColumn();
        if (!is_string($at) || $this->date($at)->getTimestamp() < $this->clock->now()->getTimestamp() - self::EXPORT_VALID_SECONDS) {
            throw HttpException::conflict('export_required', 'Download eerst de volledige export (minder dan 24 uur oud).');
        }
    }

    private function deleteForOrg(string $table, int $org): void
    {
        if (isset(self::SELF_REFERENCES[$table])) {
            $this->db->query("DELETE FROM $table WHERE organization_id = ? AND " . self::SELF_REFERENCES[$table] . ' IS NOT NULL', [$org]);
        }
        $this->db->query("DELETE FROM $table WHERE organization_id = ?", [$org]);
    }

    /** @param list<int> $locations */
    private function deleteForLocations(string $table, array $locations): void
    {
        if ($locations !== []) {
            $this->db->query("DELETE FROM $table WHERE location_id IN (" . implode(',', array_fill(0, count($locations), '?')) . ')', $locations);
        }
    }

    /** @return list<int> */
    private function locations(int $org): array
    {
        return array_map('intval', $this->db->query('SELECT id FROM POS_locations WHERE organization_id = ?', [$org])->fetchAll(PDO::FETCH_COLUMN));
    }

    private function name(int $org): string
    {
        $name = $this->db->query('SELECT name FROM POS_organizations WHERE id = ?', [$org])->fetchColumn();
        if ($name === false) {
            throw HttpException::notFound();
        }

        return (string) $name;
    }

    private function date(string $db): \DateTimeImmutable
    {
        return new \DateTimeImmutable($db, new \DateTimeZone('UTC'));
    }
}
