<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;

/**
 * Sprint 26: vertalingen (Frans, Engels) van wat de klant op de kiosk leest: categorieën,
 * producten (naam en beschrijving), varianten, extra's, menu's en hun onderdelen. Het Nederlands
 * blijft de hoofdtekst; zonder vertaling toont de kiosk het Nederlands. Bonnen en keukenbonnen
 * blijven in het Nederlands.
 */
final class TranslationService
{
    public const LANGUAGES = ['fr', 'en'];
    /** entity => [tabel, velden die vertaald kunnen worden] */
    private const ENTITIES = [
        'category' => ['POS_categories', ['name']],
        'product' => ['POS_products', ['name', 'description']],
        'variant' => ['POS_product_variants', ['name']],
        'modifier_group' => ['POS_modifier_groups', ['name']],
        'modifier' => ['POS_modifiers', ['name']],
        'menu' => ['POS_menus', ['name', 'description']],
        'menu_slot' => ['POS_menu_slots', ['name']],
    ];
    private const MAX_ITEMS = 500;

    public function __construct(
        private Database $db,
        private CatalogRepository $catalog,
        private Authorizer $authz,
        private AuditLogger $audit,
    ) {
    }

    /**
     * Alles wat vertaald kan worden, met het Nederlands en de bestaande vertalingen. on_kiosk =
     * de klant ziet het op de kiosk (om eerst die te vertalen).
     *
     * @return list<array<string, mixed>>
     */
    public function adminList(AuthContext $ctx): array
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        $org = $ctx->organizationId;
        $t = $this->all($org);
        $rows = [];
        $add = static function (string $entity, array $r, ?string $context, bool $onKiosk) use (&$rows, $t): void {
            $fields = self::ENTITIES[$entity][1];
            foreach ($fields as $f) {
                $nl = $r[$f] ?? null;
                if ($nl === null || trim((string) $nl) === '') {
                    continue;
                }
                $rows[] = [
                    'entity' => $entity, 'id' => (int) $r['id'], 'field' => $f, 'context' => $context, 'on_kiosk' => $onKiosk,
                    'nl' => (string) $nl, 'fr' => $t[$entity][(int) $r['id']]['fr'][$f] ?? null, 'en' => $t[$entity][(int) $r['id']]['en'][$f] ?? null,
                ];
            }
        };
        $kioskProducts = [];
        foreach ($this->db->query("SELECT id, name, description, on_kiosk, contains_alcohol FROM POS_products WHERE organization_id = ? AND status = 'active' ORDER BY name", [$org])->fetchAll() as $p) {
            $kioskProducts[(int) $p['id']] = (bool) $p['on_kiosk'] && !(bool) $p['contains_alcohol'];
        }
        foreach ($this->db->query('SELECT c.id, c.name, EXISTS(SELECT 1 FROM POS_products p WHERE p.organization_id = c.organization_id AND p.category_id = c.id AND p.on_kiosk = 1 AND p.contains_alcohol = 0 AND p.status = \'active\') AS k
                                     FROM POS_categories c WHERE c.organization_id = ? AND c.is_active = 1 ORDER BY c.sort_order, c.name', [$org])->fetchAll() as $c) {
            $add('category', $c, null, (bool) $c['k']);
        }
        foreach ($this->db->query("SELECT id, name, description FROM POS_products WHERE organization_id = ? AND status = 'active' ORDER BY name", [$org])->fetchAll() as $p) {
            $add('product', $p, null, $kioskProducts[(int) $p['id']] ?? false);
        }
        foreach ($this->db->query("SELECT v.id, v.name, v.product_id, p.name AS product FROM POS_product_variants v JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id
                                    WHERE v.organization_id = ? AND v.status = 'active' AND p.status = 'active' AND v.name IS NOT NULL ORDER BY p.name, v.sort_order", [$org])->fetchAll() as $v) {
            $add('variant', $v, (string) $v['product'], $kioskProducts[(int) $v['product_id']] ?? false);
        }
        foreach ($this->db->query('SELECT id, name FROM POS_modifier_groups WHERE organization_id = ? AND is_active = 1 ORDER BY name', [$org])->fetchAll() as $g) {
            $add('modifier_group', $g, null, true);
        }
        foreach ($this->db->query("SELECT m.id, m.name, g.name AS grp FROM POS_modifiers m JOIN POS_modifier_groups g ON g.organization_id = m.organization_id AND g.id = m.group_id
                                    WHERE m.organization_id = ? AND m.status = 'active' AND g.is_active = 1 ORDER BY g.name, m.name", [$org])->fetchAll() as $m) {
            $add('modifier', $m, (string) $m['grp'], true);
        }
        foreach ($this->db->query("SELECT id, name, description, on_kiosk FROM POS_menus WHERE organization_id = ? AND status = 'active' ORDER BY name", [$org])->fetchAll() as $m) {
            $add('menu', $m, null, (bool) $m['on_kiosk']);
        }
        foreach ($this->db->query("SELECT s.id, s.name, m.name AS menu, m.on_kiosk FROM POS_menu_slots s JOIN POS_menus m ON m.organization_id = s.organization_id AND m.id = s.menu_id
                                    WHERE s.organization_id = ? AND m.status = 'active' ORDER BY m.name, s.position", [$org])->fetchAll() as $s) {
            $add('menu_slot', $s, (string) $s['menu'], (bool) $s['on_kiosk']);
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $data items[{entity, id, field, language, text}] (lege tekst = vertaling wissen)
     * @return int aantal gewijzigde vertalingen
     */
    public function save(AuthContext $ctx, array $data): int
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        $org = $ctx->organizationId;
        $in = new Input($data);
        $items = $in->list('items', true, self::MAX_ITEMS) ?? [];
        $in->validate();
        $clean = [];
        $errors = [];
        foreach ($items as $i => $raw) {
            $ii = new Input(is_array($raw) ? $raw : []);
            $entity = (string) $ii->oneOf('entity', array_keys(self::ENTITIES), true);
            $id = (int) $ii->int('id', true, 1);
            $field = (string) $ii->oneOf('field', ['name', 'description'], true);
            $language = (string) $ii->oneOf('language', self::LANGUAGES, true);
            $text = $ii->string('text', false, 255);
            try {
                $ii->validate();
            } catch (ValidationException $e) {
                foreach ($e->errors() as $f => $m) {
                    $errors["items.$i.$f"] = $m;
                }
                continue;
            }
            [$table, $fields] = self::ENTITIES[$entity];
            if (!in_array($field, $fields, true)) {
                $errors["items.$i.field"] = 'Dit veld kan niet vertaald worden.';
                continue;
            }
            if ($this->db->query("SELECT 1 FROM $table WHERE organization_id = ? AND id = ?", [$org, $id])->fetchColumn() === false) {
                $errors["items.$i.id"] = 'Onbekend.';
                continue;
            }
            $text = $text !== null ? trim($text) : '';
            if ($field === 'name' && mb_strlen($text) > 100) {
                $errors["items.$i.text"] = 'Hoogstens 100 tekens.';
                continue;
            }
            $clean[] = [$entity, $id, $field, $language, $text];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        if ($clean === []) {
            return 0;
        }
        $this->db->transaction(function () use ($org, $clean): void {
            foreach ($clean as [$entity, $id, $field, $language, $text]) {
                if ($text === '') {
                    $this->db->query('DELETE FROM POS_translations WHERE organization_id = ? AND entity = ? AND entity_id = ? AND field = ? AND language = ?', [$org, $entity, $id, $field, $language]);
                } else {
                    $this->db->query('INSERT INTO POS_translations (organization_id, entity, entity_id, field, language, text) VALUES (?, ?, ?, ?, ?, ?)
                                      ON DUPLICATE KEY UPDATE text = VALUES(text)', [$org, $entity, $id, $field, $language, $text]);
                }
            }
            $this->catalog->bumpVersion($org);
        });
        $this->audit->record($org, 'catalog.translations_saved', null, $ctx->userId, null, 'catalog', null, ['count' => count($clean)]);

        return count($clean);
    }

    /**
     * Alle vertalingen van een organisatie (voor de kiosk).
     *
     * @return array<string, array<int, array<string, array<string, string>>>> entity => id => taal => veld => tekst
     */
    public function all(int $org): array
    {
        $out = [];
        foreach ($this->db->query('SELECT entity, entity_id, field, language, text FROM POS_translations WHERE organization_id = ?', [$org])->fetchAll() as $r) {
            $out[(string) $r['entity']][(int) $r['entity_id']][(string) $r['language']][(string) $r['field']] = (string) $r['text'];
        }

        return $out;
    }

    /** Opruimen bij het definitief verwijderen van iets uit de catalogus. */
    public function forget(int $org, string $entity, int $id): void
    {
        if (!isset(self::ENTITIES[$entity])) {
            throw HttpException::notFound();
        }
        $this->db->query('DELETE FROM POS_translations WHERE organization_id = ? AND entity = ? AND entity_id = ?', [$org, $entity, $id]);
    }
}
