<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Modules\Analytics\ArchiveService;

/**
 * Startcontrole (live-sprint L5): leest alleen, per punt ok / warn / fail met een korte uitleg en het
 * tabblad in Beheer waar je het oplost. Toont geen geheimen, paden of serverinstellingen.
 */
final class StartCheck
{
    public function __construct(
        private Database $db,
        private OrganizationSettings $settings,
        private ArchiveService $archive,
        private ClockInterface $clock,
        private ?\App\Modules\Auth\SecurityDigest $digest = null,
    ) {
    }

    /** @return list<array{key: string, status: string, title: string, detail: string, tab: ?string}> */
    public function run(int $org, int $loc, bool $https): array
    {
        $q = fn (string $sql, array $params): int => (int) $this->db->query($sql, $params)->fetchColumn();
        $items = [];
        $add = static function (string $key, string $status, string $title, string $detail, ?string $tab) use (&$items): void {
            $items[] = ['key' => $key, 'status' => $status, 'title' => $title, 'detail' => $detail, 'tab' => $tab];
        };

        // 1. Tweestapsverificatie voor wie de organisatie beheert.
        $owners = $this->db->query(
            "SELECT DISTINCT u.id, u.display_name, (m.confirmed_at IS NOT NULL) AS mfa
               FROM POS_users u
               JOIN POS_user_location_roles ulr ON ulr.organization_id = u.organization_id AND ulr.user_id = u.id
               JOIN POS_role_permissions rp ON rp.role_id = ulr.role_id AND rp.permission = 'organization.manage'
               LEFT JOIN POS_user_mfa m ON m.organization_id = u.organization_id AND m.user_id = u.id
              WHERE u.organization_id = ? AND u.status = 'active'",
            [$org],
        )->fetchAll();
        $without = array_values(array_filter($owners, static fn (array $o): bool => !(bool) $o['mfa']));
        $add('mfa', $without === [] ? 'ok' : 'fail', 'Tweestapsverificatie voor de eigenaar',
            $without === [] ? 'Ingesteld.' : 'Nog niet ingesteld voor: ' . implode(', ', array_column($without, 'display_name')) . '. Gebeurt bij de volgende aanmelding.', 'account');

        // 2. Btw-regime.
        $s = $this->settings->get($org);
        if ($s['vat_regime'] === OrganizationSettings::EXEMPT) {
            $add('vat', 'ok', 'Btw-regime', 'Niet btw-plichtig. Tickets: "' . $s['ticket_name'] . '".', 'settings');
        } else {
            $nonZero = $q("SELECT COUNT(*) FROM POS_products WHERE organization_id = ? AND status = 'active' AND (tax_label_eat_in <> 'D' OR tax_label_take_away <> 'D')", [$org]);
            $add('vat', $nonZero > 0 ? 'ok' : 'warn', 'Btw-regime',
                $nonZero > 0 ? 'Btw-plichtig.' : 'Btw-plichtig, maar alle producten staan op 0 %. Kijk dit na met je boekhouder.', 'settings');
        }

        // 3. Catalogus.
        $products = $q("SELECT COUNT(*) FROM POS_products WHERE organization_id = ? AND status = 'active'", [$org]);
        $noVariant = $q(
            "SELECT COUNT(*) FROM POS_products p WHERE p.organization_id = ? AND p.status = 'active'
                AND NOT EXISTS (SELECT 1 FROM POS_product_variants v WHERE v.organization_id = p.organization_id AND v.product_id = p.id AND v.status = 'active')",
            [$org],
        );
        $add('catalog', $products === 0 ? 'fail' : ($noVariant > 0 ? 'warn' : 'ok'), 'Catalogus',
            $products === 0 ? 'Nog geen producten.' : $products . ' producten' . ($noVariant > 0 ? ', waarvan ' . $noVariant . ' zonder prijs (variant).' : '.'), 'catalog');

        // 4. Zaalplan.
        $tables = $q('SELECT COUNT(*) FROM POS_tables WHERE organization_id = ? AND location_id = ? AND is_active = 1', [$org, $loc]);
        $add('floor', $tables > 0 ? 'ok' : 'warn', 'Zaalplan',
            $tables > 0 ? $tables . ' tafels.' : 'Geen tafels. Prima als je alleen aan de toog verkoopt; anders: tafels toevoegen.', 'floor');

        // 5. Toestellen.
        $pos = $q("SELECT COUNT(*) FROM POS_devices WHERE organization_id = ? AND location_id = ? AND status = 'active' AND type IN ('pos', 'tablet', 'handheld')", [$org, $loc]);
        $kds = $q("SELECT COUNT(*) FROM POS_devices WHERE organization_id = ? AND location_id = ? AND status = 'active' AND type = 'kds'", [$org, $loc]);
        $add('devices', $pos === 0 ? 'fail' : 'ok', 'Kassatoestellen',
            $pos === 0 ? 'Nog geen kassatoestel gekoppeld.' : $pos . ' kassatoestel(len)' . ($kds > 0 ? ', ' . $kds . ' keukenscherm(en).' : ', geen keukenscherm.'), 'devices');

        // 6. Personeel met PIN.
        $staff = $this->db->query(
            "SELECT DISTINCT u.id, u.display_name, (u.pin_hash IS NOT NULL) AS pin
               FROM POS_users u
               JOIN POS_user_location_roles ulr ON ulr.organization_id = u.organization_id AND ulr.user_id = u.id AND ulr.location_id = ?
               JOIN POS_role_permissions rp ON rp.role_id = ulr.role_id AND rp.permission = 'pos.access'
              WHERE u.organization_id = ? AND u.status = 'active'",
            [$loc, $org],
        )->fetchAll();
        $noPin = array_values(array_filter($staff, static fn (array $u): bool => !(bool) $u['pin']));
        $add('staff', $staff === [] || count($noPin) === count($staff) ? 'fail' : ($noPin !== [] ? 'warn' : 'ok'), 'Personeel met een PIN',
            $staff === [] ? 'Niemand mag de kassa gebruiken.' : (count($staff) - count($noPin)) . ' van ' . count($staff) . ' met PIN'
                . ($noPin !== [] ? '. Zonder PIN: ' . implode(', ', array_slice(array_column($noPin, 'display_name'), 0, 8)) . (count($noPin) > 8 ? ', …' : '') . '.' : '.'), 'users');

        // 7. Printers.
        $printers = $this->db->query('SELECT name, last_seen_at FROM POS_printers WHERE organization_id = ? AND location_id = ? AND is_active = 1', [$org, $loc])->fetchAll();
        if ($printers === []) {
            $add('printers', 'warn', 'Printers', 'Geen printers. Prima als je alleen met het keukenscherm werkt.', 'printers');
        } else {
            $limit = SystemClock::toDb($this->clock->now()->modify('-1 day'));
            $stale = array_values(array_filter($printers, static fn (array $p): bool => $p['last_seen_at'] === null || $p['last_seen_at'] < $limit));
            $unrouted = $q(
                "SELECT COUNT(*) FROM POS_production_areas a WHERE a.organization_id = ? AND a.is_active = 1
                    AND NOT EXISTS (SELECT 1 FROM POS_print_routes r WHERE r.organization_id = a.organization_id AND r.production_area_id = a.id)",
                [$org],
            );
            $add('printers', $stale !== [] || $unrouted > 0 ? 'warn' : 'ok', 'Printers',
                count($printers) . ' printer(s)'
                . ($stale !== [] ? '. Al een dag niet gezien: ' . implode(', ', array_column($stale, 'name')) . ' (staat de print-bridge aan?)' : '')
                . ($unrouted > 0 ? '. ' . $unrouted . ' afdeling(en) zonder route.' : '.'), 'printers');
        }

        // 8. Betaalterminal (geen verbinding met SumUp hier: alleen de koppeling).
        $terminals = $q("SELECT COUNT(*) FROM POS_payment_terminals WHERE organization_id = ? AND location_id = ? AND is_active = 1 AND status = 'paired'", [$org, $loc]);
        $linked = $q("SELECT COUNT(*) FROM POS_devices WHERE organization_id = ? AND location_id = ? AND status = 'active' AND payment_terminal_id IS NOT NULL", [$org, $loc]);
        $add('terminal', $terminals > 0 && $linked === 0 ? 'warn' : 'ok', 'Betaalterminal',
            $terminals === 0 ? 'Geen terminal gekoppeld: kaartbetalingen gaan via "Kaart manueel".'
                : ($linked === 0 ? 'Terminal gekoppeld, maar aan geen enkel kassatoestel gehangen.' : 'Gekoppeld, aan ' . $linked . ' kassatoestel(len). Test de status in Betaalterminal.'), 'terminals');

        // 9. Voorraad.
        $uncounted = $q(
            "SELECT COUNT(*) FROM POS_products p LEFT JOIN POS_stock_items s ON s.organization_id = p.organization_id AND s.location_id = ? AND s.product_id = p.id
              WHERE p.organization_id = ? AND p.status = 'active' AND s.last_counted_at IS NULL",
            [$loc, $org],
        );
        $add('stock', $uncounted > 0 ? 'warn' : 'ok', 'Voorraad geteld',
            $uncounted > 0 ? $uncounted . ' product(en) nog niet geteld. Geef een telling in, of laat het zo als je de voorraad niet opvolgt.' : 'Alles geteld.', 'stock');

        // 10. Archief.
        $a = $this->archive->status($org, $loc);
        $add('archive', !$a['has_data'] || $a['downloaded'] ? 'ok' : 'warn', 'Archief',
            ($a['has_data'] && !$a['downloaded'] ? 'Het archief van ' . $a['previous_month'] . ' is nog niet gedownload.' : 'In orde.')
            . ($a['last_download'] !== null ? ' Laatste download: ' . $a['last_download']['period'] . '.' : ''), 'analytics');

        // 11. Beveiligde verbinding (alleen ja/nee).
        $add('https', $https ? 'ok' : 'fail', 'Beveiligde verbinding (https)', $https ? 'In orde.' : 'Deze pagina is niet via https geopend.', null);

        // 12. Sprint 18 (B9): blokkades bij het aanmelden in de laatste 7 dagen.
        if ($this->digest !== null) {
            $locks = $this->digest->recentCount($org, $this->clock->now());
            $add('security', $locks > 0 ? 'warn' : 'ok', 'Blokkades bij het aanmelden',
                $locks > 0 ? $locks . ' blokkade(s) in de laatste 7 dagen (foute PIN of wachtwoord). Details in het auditlog; herken je ze niet, stel dan een nieuwe PIN of nieuw wachtwoord in.'
                    : 'Geen in de laatste 7 dagen.', 'users');
        }

        // 13. Proefgegevens.
        $tickets = $q('SELECT COUNT(*) FROM POS_tickets WHERE organization_id = ? AND location_id = ?', [$org, $loc]);
        $add('data', 'ok', 'Gegevens in de kassa',
            $tickets === 0 ? 'Nog geen tickets: je start met een lege kassa.'
                : $tickets . ' ticket(s). Zijn dit proefgegevens? Wis ze vóór de echte start met het nulstellingsscript (zie de handleiding).', null);

        return $items;
    }
}
