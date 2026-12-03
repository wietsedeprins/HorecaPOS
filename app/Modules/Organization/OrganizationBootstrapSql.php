<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Modules\Access\Permission;
use InvalidArgumentException;

/**
 * Bouwt SQL om een organisatie met eerste vestiging, standaardrollen en eigenaar aan te maken.
 *
 * Bedoeld voor productie zonder SSH en zonder publieke installatiepagina: het wachtwoord wordt
 * lokaal gehasht en alleen de hash komt in de SQL, die via phpMyAdmin wordt uitgevoerd.
 */
final class OrganizationBootstrapSql
{
    public static function build(string $organizationName, string $locationName, string $ownerDisplayName, string $ownerEmail, string $passwordHash): string
    {
        $q = [self::class, 'literal'];
        $lines = [
            '-- HorecaPOS: eerste organisatie, vestiging, standaardrollen en eigenaar.',
            '-- Uitvoeren in phpMyAdmin (tabblad SQL) op de HorecaPOS-database, NA alle migraties.',
            '-- Bevat geen wachtwoord, alleen een hash. Verwijder dit bestand na gebruik.',
            // Onafhankelijk van de tekenset van de client (anders wordt "é" verminkt).
            'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;',
            "SET time_zone = '+00:00';",
            'START TRANSACTION;',
            'INSERT INTO POS_organizations (name) VALUES (' . $q($organizationName) . ');',
            'SET @org_id = LAST_INSERT_ID();',
            'INSERT INTO POS_locations (organization_id, name) VALUES (@org_id, ' . $q($locationName) . ');',
            'SET @location_id = LAST_INSERT_ID();',
            // Sprint 10: de eerste organisatie (installatie door de uitbater zelf) is gratis.
            'INSERT INTO POS_subscriptions (organization_id, trial_ends_at, complimentary, module_qr_complimentary) VALUES (@org_id, UTC_TIMESTAMP(3), 1, 1);',
            "INSERT INTO POS_production_areas (organization_id, name, sort_order) VALUES (@org_id, 'Bar', 1), (@org_id, 'Keuken', 2);",
            "INSERT INTO POS_floor_areas (organization_id, location_id, name, sort_order) VALUES (@org_id, @location_id, 'Zaal', 1);",
        ];
        foreach (Permission::roleTemplates() as $code => $template) {
            $lines[] = 'INSERT INTO POS_roles (organization_id, code, name, is_system) VALUES (@org_id, ' . $q($code) . ', ' . $q($template['name']) . ', 1);';
            $lines[] = "SET @role_$code = LAST_INSERT_ID();";
            $values = array_map(static fn (string $p): string => "(@role_$code, " . self::literal($p) . ')', $template['permissions']);
            $lines[] = 'INSERT INTO POS_role_permissions (role_id, permission) VALUES ' . implode(', ', $values) . ';';
        }
        $lines[] = 'INSERT INTO POS_users (organization_id, display_name, email, password_hash, password_changed_at) VALUES (@org_id, '
            . $q($ownerDisplayName) . ', ' . $q(mb_strtolower($ownerEmail)) . ', ' . $q($passwordHash) . ', UTC_TIMESTAMP(3));';
        $lines[] = 'SET @owner_id = LAST_INSERT_ID();';
        $lines[] = 'INSERT INTO POS_user_location_roles (organization_id, user_id, location_id, role_id) VALUES (@org_id, @owner_id, @location_id, @role_owner);';
        $lines[] = "INSERT INTO POS_audit_log (organization_id, location_id, action, subject_type, subject_id, details) VALUES (@org_id, @location_id, 'organization.bootstrapped', 'user', @owner_id, '{\"via\":\"bootstrap-script\"}');";
        $lines[] = 'COMMIT;';

        return implode("\n", $lines) . "\n";
    }

    public static function resetPassword(string $email, string $passwordHash): string
    {
        $email = self::literal(mb_strtolower($email));
        $hash = self::literal($passwordHash);

        return implode("\n", [
            '-- HorecaPOS: wachtwoord opnieuw instellen (bv. eigenaar zonder toegang).',
            '-- Uitvoeren in phpMyAdmin. Alle bestaande sessies van deze gebruiker vervallen.',
            'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;',
            "SET time_zone = '+00:00';",
            'START TRANSACTION;',
            "UPDATE POS_users SET password_hash = $hash, password_changed_at = UTC_TIMESTAMP(3), session_version = session_version + 1 WHERE email = $email AND status = 'active';",
            "INSERT INTO POS_audit_log (organization_id, action, subject_type, subject_id, details) SELECT organization_id, 'user.password.reset_offline', 'user', id, '{\"via\":\"reset-script\"}' FROM POS_users WHERE email = $email AND status = 'active';",
            'COMMIT;',
            "-- Controle: moet precies 1 rij tonen.",
            "SELECT id, display_name, status, password_changed_at FROM POS_users WHERE email = $email;",
        ]) . "\n";
    }

    /** SQL om tweestapsverificatie van één gebruiker te wissen (telefoon én herstelcodes kwijt). */
    public static function resetMfa(string $email): string
    {
        $email = self::literal(mb_strtolower($email));

        return implode("\n", [
            '-- HorecaPOS: tweestapsverificatie opnieuw instellen (telefoon en herstelcodes kwijt).',
            '-- Uitvoeren in phpMyAdmin. Bij de volgende aanmelding moet MFA opnieuw ingesteld worden.',
            'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;',
            "SET time_zone = '+00:00';",
            'START TRANSACTION;',
            "DELETE c FROM POS_user_recovery_codes c JOIN POS_users u ON u.id = c.user_id WHERE u.email = $email;",
            "DELETE m FROM POS_user_mfa m JOIN POS_users u ON u.id = m.user_id WHERE u.email = $email;",
            "UPDATE POS_users SET session_version = session_version + 1 WHERE email = $email;",
            "INSERT INTO POS_audit_log (organization_id, action, subject_type, subject_id, details) SELECT organization_id, 'mfa.reset_offline', 'user', id, '{\"via\":\"reset-mfa-script\"}' FROM POS_users WHERE email = $email;",
            'COMMIT;',
            '-- Controle: moet 1 rij tonen met mfa = 0.',
            "SELECT u.id, u.display_name, (SELECT COUNT(*) FROM POS_user_mfa m WHERE m.user_id = u.id) AS mfa FROM POS_users u WHERE u.email = $email;",
        ]) . "\n";
    }

    /**
     * Veilige SQL-stringliteral. Backslashes en stuurtekens worden geweigerd (werkt daardoor
     * ongeacht NO_BACKSLASH_ESCAPES); enkele quotes worden verdubbeld.
     */
    public static function literal(string $value): string
    {
        if (preg_match('/[\\\\\x00-\x1F\x7F]/', $value)) {
            throw new InvalidArgumentException('Backslashes en stuurtekens zijn niet toegestaan.');
        }

        return "'" . str_replace("'", "''", $value) . "'";
    }
}
