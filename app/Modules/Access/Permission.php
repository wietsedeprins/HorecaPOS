<?php

declare(strict_types=1);

namespace App\Modules\Access;

/**
 * Permissiecatalogus. Rechten leven in de code (ze hebben pas betekenis als de code ze
 * controleert); rollen en welke rechten ze bundelen zijn data (POS_roles, POS_role_permissions).
 */
final class Permission
{
    public const ORGANIZATION_MANAGE = 'organization.manage';
    public const USERS_VIEW = 'users.view';
    public const USERS_MANAGE = 'users.manage';
    public const ROLES_MANAGE = 'roles.manage';
    public const DEVICES_MANAGE = 'devices.manage';
    public const AUDIT_VIEW = 'audit.view';
    public const BACKOFFICE_ACCESS = 'backoffice.access';
    public const POS_ACCESS = 'pos.access';
    public const KDS_ACCESS = 'kds.access';
    public const CATALOG_MANAGE = 'catalog.manage';
    public const CATALOG_AVAILABILITY = 'catalog.availability';
    public const ORDERS_CREATE = 'orders.create';
    public const ORDERS_VOID = 'orders.void';
    public const KDS_BUMP = 'kds.bump';
    public const FLOOR_MANAGE = 'floor.manage';
    public const PAYMENTS_TAKE = 'payments.take';
    public const ORDERS_DISCOUNT = 'orders.discount';
    public const PAYMENTS_REFUND = 'payments.refund';
    public const CASH_DRAWER = 'cash.drawer';
    public const REPORTS_VIEW = 'reports.view';
    public const REPORTS_CLOSE_DAY = 'reports.close_day';
    public const PRINTERS_MANAGE = 'printers.manage';
    public const TERMINALS_MANAGE = 'terminals.manage';
    public const STOCK_MANAGE = 'stock.manage';
    public const CLUB_MANAGE = 'club.manage';
    /** Sprint 12: een nieuw lid aanmaken aan de kassa (bv. bij het lidgeld). */
    public const MEMBERS_REGISTER = 'members.register';

    /** @return array<string, string> code => omschrijving */
    public static function catalog(): array
    {
        return [
            self::ORGANIZATION_MANAGE => 'Gegevens uitbater en vestigingen beheren',
            self::USERS_VIEW => 'Personeel bekijken',
            self::USERS_MANAGE => 'Personeel aanmaken, wijzigen, PIN instellen, uitschakelen',
            self::ROLES_MANAGE => 'Rollen en rechten beheren',
            self::DEVICES_MANAGE => 'Toestellen koppelen en intrekken',
            self::AUDIT_VIEW => 'Audit-log bekijken',
            self::BACKOFFICE_ACCESS => 'Aanmelden in de back-office',
            self::POS_ACCESS => 'Aanmelden op de kassa',
            self::KDS_ACCESS => 'Aanmelden op een keuken-/barscherm',
            self::CATALOG_MANAGE => 'Catalogus beheren (producten, prijzen, extra\'s, allergenen)',
            self::CATALOG_AVAILABILITY => 'Producten uitverkocht zetten',
            self::ORDERS_CREATE => 'Bestellen, versturen en tafels overzetten',
            self::ORDERS_VOID => 'Verstuurde regels en bestellingen annuleren',
            self::KDS_BUMP => 'Status op het keukenscherm wijzigen',
            self::FLOOR_MANAGE => 'Zones en tafels beheren',
            self::PAYMENTS_TAKE => 'Rekening tonen, afrekenen, splitsen en samenvoegen',
            self::ORDERS_DISCOUNT => 'Korting geven zonder goedkeuring',
            self::PAYMENTS_REFUND => 'Terugbetalen zonder goedkeuring',
            self::CASH_DRAWER => 'Kassalade openen/sluiten, storten en opnemen',
            self::REPORTS_VIEW => 'X-rapport, tickets en rapporten bekijken',
            self::REPORTS_CLOSE_DAY => 'Dag afsluiten (Z-rapport)',
            self::PRINTERS_MANAGE => 'Printers, print-bridge en printroutes beheren',
            self::TERMINALS_MANAGE => 'Betaalterminal en aanbieder (SumUp) beheren, betalingen zonder ticket afhandelen',
            self::STOCK_MANAGE => 'Voorraad: leveringen, tellingen, minimum en verbruik per variant',
            self::CLUB_MANAGE => 'Evenementen, drankkaarten, kascategorieën, vrijwilligers en leden beheren',
            self::MEMBERS_REGISTER => 'Nieuwe leden aanmaken aan de kassa',
        ];
    }

    public static function exists(string $permission): bool
    {
        return array_key_exists($permission, self::catalog());
    }

    /**
     * Standaardrollen voor een nieuwe organisatie (goedgekeurd in het datamodelvoorstel § 5).
     *
     * @return array<string, array{name: string, permissions: list<string>}>
     */
    public static function roleTemplates(): array
    {
        return [
            'owner' => ['name' => 'Eigenaar', 'permissions' => array_keys(self::catalog())],
            'manager' => ['name' => 'Manager', 'permissions' => [
                self::USERS_VIEW, self::USERS_MANAGE, self::DEVICES_MANAGE, self::AUDIT_VIEW,
                self::BACKOFFICE_ACCESS, self::POS_ACCESS, self::KDS_ACCESS,
                self::CATALOG_MANAGE, self::CATALOG_AVAILABILITY,
                self::ORDERS_CREATE, self::ORDERS_VOID, self::KDS_BUMP, self::FLOOR_MANAGE,
                self::PAYMENTS_TAKE, self::ORDERS_DISCOUNT, self::PAYMENTS_REFUND, self::CASH_DRAWER,
                self::REPORTS_VIEW, self::REPORTS_CLOSE_DAY, self::PRINTERS_MANAGE, self::TERMINALS_MANAGE, self::STOCK_MANAGE, self::CLUB_MANAGE,
                self::MEMBERS_REGISTER,
            ]],
            'waiter' => ['name' => 'Bediening', 'permissions' => [self::POS_ACCESS, self::ORDERS_CREATE, self::PAYMENTS_TAKE]],
            'bar' => ['name' => 'Bar', 'permissions' => [self::POS_ACCESS, self::KDS_ACCESS, self::CATALOG_AVAILABILITY, self::ORDERS_CREATE, self::KDS_BUMP, self::PAYMENTS_TAKE, self::CASH_DRAWER]],
            'kitchen' => ['name' => 'Keuken', 'permissions' => [self::KDS_ACCESS, self::CATALOG_AVAILABILITY, self::KDS_BUMP]],
        ];
    }
}
