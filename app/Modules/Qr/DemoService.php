<?php

declare(strict_types=1);

namespace App\Modules\Qr;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Modules\Auth\EmailTokens;
use App\Services\Security\SecretBox;

/**
 * Sprint 15 (idee 2, "Scan mij"): een demovereniging voor de startpagina.
 *
 *  - Geen gebruikers: niemand kan erop aanmelden; alleen de QR-bestelpagina van de demotafel.
 *  - Een QR-bestelling wordt meteen "bevestigd" en na 20 seconden "klaar"; er ontstaat geen echte
 *    bestelling, keukenbon of ticket.
 *  - Elke nacht worden de demobestellingen en de audit-log van de demo gewist (periodieke taak).
 */
final class DemoService
{
    public const READY_AFTER_SECONDS = 20;
    private const NAME = 'Café De Proef (demo)';
    private const TABLE = 'Demo';

    public function __construct(
        private Database $db,
        private SecretBox $secrets,
        private EmailTokens $links,
        private ClockInterface $clock,
    ) {
    }

    public function demoId(): ?int
    {
        $id = $this->db->query('SELECT id FROM POS_organizations WHERE is_demo = 1 ORDER BY id LIMIT 1')->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public static function isDemo(Database $db, int $org): bool
    {
        return (int) $db->query('SELECT is_demo FROM POS_organizations WHERE id = ?', [$org])->fetchColumn() === 1;
    }

    /**
     * Demovereniging aanmaken (platformbeheer). Bestaat ze al, dan gebeurt er niets.
     *
     * @return array{organization_id: int, created: bool}
     */
    public function create(): array
    {
        $existing = $this->demoId();
        if ($existing !== null) {
            return ['organization_id' => $existing, 'created' => false];
        }

        return $this->db->transaction(function (): array {
            $this->db->query("INSERT INTO POS_organizations (name, vat_regime, is_demo, feature_tokens, feature_members) VALUES (?, 'exempt', 1, 0, 0)", [self::NAME]);
            $org = (int) $this->db->pdo()->lastInsertId();
            $this->db->query('INSERT INTO POS_locations (organization_id, name, qr_ordering_enabled, qr_requires_confirmation, qr_only_when_open, qr_max_amount_cents) VALUES (?, ?, 1, 0, 0, 5000)', [$org, 'Café De Proef']);
            $loc = (int) $this->db->pdo()->lastInsertId();
            $this->db->query("INSERT INTO POS_production_areas (organization_id, name, sort_order) VALUES (?, 'Bar', 1), (?, 'Keuken', 2)", [$org, $org]);
            $bar = (int) $this->db->query("SELECT id FROM POS_production_areas WHERE organization_id = ? AND name = 'Bar'", [$org])->fetchColumn();
            $kitchen = (int) $this->db->query("SELECT id FROM POS_production_areas WHERE organization_id = ? AND name = 'Keuken'", [$org])->fetchColumn();
            $this->db->query("INSERT INTO POS_floor_areas (organization_id, location_id, name, sort_order) VALUES (?, ?, 'Zaal', 1)", [$org, $loc]);
            $area = (int) $this->db->pdo()->lastInsertId();
            $this->db->query('INSERT INTO POS_tables (organization_id, location_id, floor_area_id, name, seats) VALUES (?, ?, ?, ?, 4)', [$org, $loc, $area, self::TABLE]);
            $table = (int) $this->db->pdo()->lastInsertId();
            $this->db->query('INSERT INTO POS_subscriptions (organization_id, trial_ends_at, complimentary, module_qr_complimentary) VALUES (?, ?, 1, 1)', [$org, SystemClock::toDb($this->clock->now())]);

            $catalog = [
                ['Dranken', '#B45309', [
                    ['Pils', 'Vers getapt, 25 cl', 250, $bar, []],
                    ['Cola Zero', '33 cl', 220, $bar, []],
                    ['Cava', 'Per glas', 450, $bar, ['sulphites']],
                    ['Koffie', 'Met een koekje', 220, $bar, ['gluten', 'milk']],
                ]],
                ['Hapjes', '#0E7490', [
                    ['Kaasblokjes', 'Jonge kaas met mosterd', 450, $kitchen, ['milk', 'mustard']],
                    ['Croque monsieur', 'Met slaatje', 650, $kitchen, ['gluten', 'milk']],
                    ['Portie bitterballen', '8 stuks', 600, $kitchen, ['gluten', 'milk']],
                ]],
            ];
            foreach ($catalog as $ci => [$cat, $color, $products]) {
                $this->db->query('INSERT INTO POS_categories (organization_id, name, color, sort_order) VALUES (?, ?, ?, ?)', [$org, $cat, $color, $ci + 1]);
                $catId = (int) $this->db->pdo()->lastInsertId();
                foreach ($products as $pi => [$name, $desc, $price, $areaId, $allergens]) {
                    $this->db->query("INSERT INTO POS_products (organization_id, category_id, production_area_id, name, description, tax_label_eat_in, tax_label_take_away, sort_order) VALUES (?, ?, ?, ?, ?, 'D', 'D', ?)",
                        [$org, $catId, $areaId, $name, $desc, $pi + 1]);
                    $pid = (int) $this->db->pdo()->lastInsertId();
                    $this->db->query('INSERT INTO POS_product_variants (organization_id, product_id, price_cents) VALUES (?, ?, ?)', [$org, $pid, $price]);
                    foreach ($allergens as $a) {
                        $this->db->query("INSERT INTO POS_product_allergens (organization_id, product_id, allergen, level) VALUES (?, ?, ?, 'contains')", [$org, $pid, $a]);
                    }
                }
            }
            $this->tableCode($org, $table);

            return ['organization_id' => $org, 'created' => true];
        });
    }

    /** Link naar de bestelpagina van de demotafel, of null als er geen demo is. */
    public function link(): ?string
    {
        $org = $this->demoId();
        if ($org === null) {
            return null;
        }
        $t = $this->db->query('SELECT id FROM POS_tables WHERE organization_id = ? AND is_active = 1 ORDER BY id LIMIT 1', [$org])->fetchColumn();

        return $t === false ? null : $this->links->link('/t/' . $this->tableCode($org, (int) $t));
    }

    /** Nachtelijke opruiming: alle demobestellingen en de audit-log van de demo weg. */
    public function reset(): int
    {
        $org = $this->demoId();
        if ($org === null) {
            return 0;
        }
        $n = $this->db->query('DELETE FROM POS_guest_order_lines WHERE organization_id = ?', [$org])->rowCount();
        $n += $this->db->query('DELETE FROM POS_guest_orders WHERE organization_id = ?', [$org])->rowCount();
        $n += $this->db->query('DELETE FROM POS_audit_log WHERE organization_id = ?', [$org])->rowCount();

        return $n;
    }

    private function tableCode(int $org, int $tableId): string
    {
        $enc = $this->db->query('SELECT qr_token_encrypted FROM POS_tables WHERE organization_id = ? AND id = ?', [$org, $tableId])->fetchColumn();
        if (is_string($enc) && $enc !== '') {
            return $this->secrets->decrypt((string) base64_decode($enc, true), 'qr-table');
        }
        $code = QrService::TOKEN_PREFIX . rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        $this->db->query('UPDATE POS_tables SET qr_token_hash = ?, qr_token_encrypted = ? WHERE organization_id = ? AND id = ?',
            [hash('sha256', $code), base64_encode($this->secrets->encrypt($code, 'qr-table')), $org, $tableId]);

        return $code;
    }
}
