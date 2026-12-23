<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\ValidationException;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;

/**
 * Sprint 25: foto's van producten (voor de kiosk). In de databank, zodat ze mee in de back-up
 * gaan; hooguit 500 kB, alleen JPEG, PNG of WebP (de inhoud wordt gecontroleerd, niet de naam).
 */
final class ProductImages
{
    public const MAX_BYTES = 512_000;
    private const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private Database $db,
        private CatalogRepository $catalog,
        private Authorizer $authz,
        private AuditLogger $audit,
    ) {
    }

    /** @param ?string $data base64 (eventueel als data:-URL); null of leeg = foto wissen */
    public function save(AuthContext $ctx, int $productId, ?string $data): ?string
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        $org = $ctx->organizationId;
        if ($this->catalog->findProduct($org, $productId) === null) {
            throw HttpException::notFound();
        }
        if ($data === null || $data === '') {
            $this->db->query('DELETE FROM POS_product_images WHERE organization_id = ? AND product_id = ?', [$org, $productId]);
            $this->catalog->bumpVersion($org);
            $this->audit->record($org, 'catalog.product_image_deleted', null, $ctx->userId, null, 'product', $productId);

            return null;
        }
        $raw = base64_decode((string) preg_replace('#^data:image/[a-z]+;base64,#', '', $data), true);
        if ($raw === false || $raw === '' || strlen($raw) > self::MAX_BYTES) {
            throw ValidationException::field('image', 'Een foto van maximaal 500 kB.');
        }
        $info = @getimagesizefromstring($raw);
        if ($info === false || !in_array($info['mime'] ?? '', self::TYPES, true)) {
            throw ValidationException::field('image', 'Alleen JPEG, PNG of WebP.');
        }
        $version = substr(hash('sha256', $raw), 0, 12);
        $this->db->query(
            'INSERT INTO POS_product_images (organization_id, product_id, image, image_type, version) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE image = VALUES(image), image_type = VALUES(image_type), version = VALUES(version)',
            [$org, $productId, $raw, (string) $info['mime'], $version],
        );
        $this->catalog->bumpVersion($org);
        $this->audit->record($org, 'catalog.product_image_saved', null, $ctx->userId, null, 'product', $productId, ['bytes' => strlen($raw)]);

        return $version;
    }

    /** @return array{0: string, 1: string, 2: string}|null bytes, type, versie */
    public function get(int $org, int $productId): ?array
    {
        $r = $this->db->query('SELECT image, image_type, version FROM POS_product_images WHERE organization_id = ? AND product_id = ?', [$org, $productId])->fetch();

        return $r === false ? null : [(string) $r['image'], (string) $r['image_type'], (string) $r['version']];
    }

    /** @return array<int, string> product_id => versie */
    public function versions(int $org): array
    {
        $out = [];
        foreach ($this->db->query('SELECT product_id, version FROM POS_product_images WHERE organization_id = ?', [$org])->fetchAll() as $r) {
            $out[(int) $r['product_id']] = (string) $r['version'];
        }

        return $out;
    }
}
