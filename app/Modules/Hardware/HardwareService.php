<?php

declare(strict_types=1);

namespace App\Modules\Hardware;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Config;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Modules\Qr\QrService;
use App\Services\Mail\MailQueue;
use App\Services\Security\RateLimiter;

/**
 * Sprint 16: hardware.
 *  A  aanraden: één catalogus (platformbeheer) met label getest/compatibel/niet ondersteund en een
 *     algemene partnerlink (rel="sponsored"), voor iedereen zichtbaar;
 *  B  pakketten kopen en C  pakketten huren (donderdag tot maandag): zie HardwareOrderService en
 *     RentalService, elk achter een eigen schakelaar in .env;
 *  advies op maat in Beheer, op basis van de huidige configuratie van de vereniging;
 *  aanvragen via de publieke website zonder account (alleen een aanvraag, geen betaling).
 */
final class HardwareService
{
    public const CATEGORIES = ['tablet', 'phone', 'stand', 'printer', 'kitchen_printer', 'mobile_printer', 'kitchen_screen', 'bridge', 'drawer', 'terminal', 'scanner', 'internet', 'accessory'];
    public const LABELS = ['tested', 'compatible', 'unsupported'];
    public const IMAGE_MAX = 500 * 1024;
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private HardwareRepository $repo,
        private Database $db,
        private Config $config,
        private ClockInterface $clock,
        private MailQueue $mail,
        private RateLimiter $limiter,
    ) {
    }

    public function salesEnabled(): bool
    {
        return (bool) $this->config->get('saas.hardware_sales', false);
    }

    public function rentalEnabled(): bool
    {
        return (bool) $this->config->get('saas.hardware_rental', false);
    }

    // ---------------------------------------------------------------- catalogus (A)

    /**
     * Catalogus voor Beheer of de website. Teksten in de gevraagde taal (terugval: Nederlands).
     *
     * @return array{products: list<array<string, mixed>>, bundles: list<array<string, mixed>>, sales: bool, rental: bool}
     */
    public function catalog(string $lang): array
    {
        $text = static fn (array $r): ?string => $r['text_' . $lang] ?? null ?: $r['text_nl'];
        $products = array_map(static fn (array $p): array => [
            'id' => $p['id'], 'category' => $p['category'], 'name' => $p['name'], 'text' => $text($p), 'label' => $p['label'],
            'tested_on' => $p['tested_on'], 'direct_print' => $p['direct_print'], 'link_url' => $p['link_url'], 'link_shop' => $p['link_shop'],
            'image' => $p['has_image'] ? '/hardware/img/' . $p['id'] : null,
        ], $this->repo->products(true));
        $kinds = array_merge($this->salesEnabled() ? ['sale'] : [], $this->rentalEnabled() ? ['rental'] : []);
        $bundles = [];
        foreach ($kinds as $kind) {
            foreach ($this->repo->bundles($kind, true) as $b) {
                $bundles[] = ['id' => $b['id'], 'kind' => $b['kind'], 'name' => $b['name'], 'text' => $text($b), 'price_cents' => $b['price_cents'],
                    'deposit_cents' => $b['deposit_cents'], 'shipping_cents' => $b['shipping_cents'], 'can_ship' => $b['can_ship'], 'can_pickup' => $b['can_pickup'],
                    'items' => array_map(static fn (array $i): array => ['name' => $i['name'], 'quantity' => $i['quantity'], 'category' => $i['category']], $b['items'])];
            }
        }

        return ['products' => $products, 'bundles' => $bundles, 'sales' => $this->salesEnabled(), 'rental' => $this->rentalEnabled()];
    }

    /** @return array{0: string, 1: string}|null */
    public function image(int $id): ?array
    {
        return $this->repo->image($id);
    }

    // ---------------------------------------------------------------- advies op maat

    /**
     * Wat ontbreekt of beter kan, afgeleid uit de huidige configuratie (geen kassagegevens).
     *
     * @return list<array{code: string, title: string, text: string, categories: list<string>}>
     */
    public function advice(int $org): array
    {
        $count = fn (string $sql): int => (int) $this->db->query($sql, [$org])->fetchColumn();
        $printers = $count('SELECT COUNT(*) FROM POS_printers WHERE organization_id = ? AND is_active = 1');
        $bridgePrinters = $count("SELECT COUNT(*) FROM POS_printers WHERE organization_id = ? AND is_active = 1 AND driver = 'bridge'");
        $posDevices = $count("SELECT COUNT(*) FROM POS_devices WHERE organization_id = ? AND status = 'active' AND type IN ('pos', 'tablet', 'handheld')");
        $terminals = $count('SELECT COUNT(*) FROM POS_payment_terminals WHERE organization_id = ? AND is_active = 1');
        // Afdelingen (bv. keuken) zonder printer en zonder keukenscherm.
        $bareAreas = $count(
            "SELECT COUNT(*) FROM POS_production_areas a WHERE a.organization_id = ? AND a.is_active = 1
               AND NOT EXISTS (SELECT 1 FROM POS_print_routes r WHERE r.organization_id = a.organization_id AND r.production_area_id = a.id AND r.printer_id IS NOT NULL)
               AND NOT EXISTS (SELECT 1 FROM POS_device_production_areas d JOIN POS_devices v ON v.organization_id = d.organization_id AND v.id = d.device_id
                                WHERE d.organization_id = a.organization_id AND d.production_area_id = a.id AND v.status = 'active')",
        );
        $o = $this->db->query('SELECT feature_members, feature_events FROM POS_organizations WHERE id = ?', [$org])->fetch() ?: [];
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('Y-m-d');
        $soon = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Brussels'))->modify('+30 days')->format('Y-m-d');
        $event = (bool) ($o['feature_events'] ?? false)
            ? $this->db->query('SELECT name, starts_on FROM POS_events WHERE organization_id = ? AND starts_on BETWEEN ? AND ? ORDER BY starts_on LIMIT 1', [$org, $today, $soon])->fetch()
            : false;
        $qr = (bool) $this->db->query('SELECT module_qr OR module_qr_complimentary FROM POS_subscriptions WHERE organization_id = ?', [$org])->fetchColumn();

        $advice = [];
        if ($posDevices === 0) {
            $advice[] = ['code' => 'tablet', 'title' => 'Nog geen kassatoestel', 'text' => 'Een tablet (10 à 11 inch) op een stevige standaard aan de toog is de eenvoudigste kassa. Een gsm volstaat om aan tafel op te nemen.', 'categories' => ['tablet', 'stand', 'phone']];
        }
        if ($printers === 0) {
            $advice[] = ['code' => 'printer', 'title' => 'Nog geen bonprinter', 'text' => 'Met een netwerkbonprinter krijg je tickets en bonnen voor toog en keuken. Een Epson met Server Direct Print werkt zonder pc.', 'categories' => ['printer', 'kitchen_printer']];
        } elseif ($bridgePrinters > 0) {
            $advice[] = ['code' => 'direct', 'title' => 'Printen zonder pc', 'text' => 'Je printers drukken nu af via een pc (print-bridge). Een Epson TM-m30III haalt de bonnen zelf op via internet: dan hoeft er geen pc aan te staan. Een TM-m30III die je al hebt, kun je omzetten bij Toestellen → Printers.', 'categories' => ['printer']];
        }
        if ($bareAreas > 0) {
            $advice[] = ['code' => 'kitchen', 'title' => 'Afdeling zonder printer of scherm', 'text' => 'Minstens één afdeling (bv. de keuken) krijgt bestellingen nergens te zien. Kies een keukenprinter (tegen hitte en vet) of een keukenscherm.', 'categories' => ['kitchen_printer', 'kitchen_screen']];
        }
        if ($terminals === 0) {
            $advice[] = ['code' => 'terminal', 'title' => 'Nog geen betaalterminal', 'text' => 'Met een gekoppelde betaalterminal (SumUp of Mollie) wordt het bedrag automatisch doorgestuurd: geen tikfouten meer.', 'categories' => ['terminal']];
        }
        if ((bool) ($o['feature_members'] ?? false)) {
            $advice[] = ['code' => 'scanner', 'title' => 'Lidkaarten sneller scannen', 'text' => 'Met een QR-scanner aan de kassa lees je lidkaarten en digitale drankkaarten sneller dan met de camera van de tablet.', 'categories' => ['scanner']];
        }
        if ($qr) {
            $advice[] = ['code' => 'internet', 'title' => 'Betrouwbaar internet voor QR-bestellen', 'text' => 'Gasten bestellen via hun eigen gsm, de kassa ontvangt ze via internet. Een 4G-router als reserve houdt alles aan de gang als de wifi uitvalt.', 'categories' => ['internet']];
        }
        if ($event !== false) {
            $advice[] = ['code' => 'rental', 'title' => 'Evenement op ' . (new \DateTimeImmutable((string) $event['starts_on']))->format('d/m'),
                'text' => '"' . $event['name'] . '" komt eraan. Extra kassa\'s en printers nodig? '
                    . ($this->rentalEnabled() ? 'Huur een evenementenkoffer van donderdag tot maandag.' : 'Vraag ons naar de mogelijkheden.'), 'categories' => ['tablet', 'mobile_printer', 'internet']];
        }

        return $advice;
    }

    // ---------------------------------------------------------------- aanvragen via de website (V7)

    /**
     * Aanvraag zonder account: geen betaling, alleen een e-mail naar platformbeheer.
     *
     * @param array<string, mixed> $data
     * @return array{ok: true}
     */
    public function request(array $data, string $ip): array
    {
        // Honeypot: robots vullen het verborgen veld in; wij doen alsof het gelukt is.
        if (is_string($data['website'] ?? null) && trim($data['website']) !== '') {
            return ['ok' => true];
        }
        if ($this->limiter->lockedFor('hw-request:' . $ip) > 0) {
            throw HttpException::tooManyAttempts($this->limiter->lockedFor('hw-request:' . $ip));
        }
        $in = new Input($data);
        $kind = (string) $in->oneOf('kind', ['order', 'rental', 'advice'], true);
        $r = [
            'kind' => $kind,
            'bundle_id' => $in->int('bundle_id', false, 1),
            'name' => $in->string('name', true, 80, 2),
            'email' => $in->email('email', true),
            'organization' => $in->string('organization', false, 120),
            'phone' => $in->string('phone', false, 30),
            'wanted_date' => $in->string('wanted_date', false, 10),
            'message' => $in->string('message', false, 1000),
            'lang' => $in->oneOf('lang', ['nl', 'fr', 'en'], false) ?? 'nl',
        ];
        if ($r['wanted_date'] !== null && \DateTimeImmutable::createFromFormat('!Y-m-d', $r['wanted_date']) === false) {
            $in->addError('wanted_date', 'Ongeldige datum.');
        }
        $bundle = null;
        if ($r['bundle_id'] !== null) {
            $bundle = $this->repo->bundle($r['bundle_id']);
            $want = $kind === 'rental' ? 'rental' : 'sale';
            if ($bundle === null || !$bundle['is_active'] || $bundle['kind'] !== $want || $kind === 'advice') {
                $in->addError('bundle_id', 'Onbekend pakket.');
            }
        }
        $in->validate();
        $this->limiter->hit('hw-request:' . $ip, 5, 3600, 3600);
        $r['ip_prefix'] = QrService::ipPrefix($ip);
        $r['created_at'] = SystemClock::toDb($this->clock->now());
        $id = $this->repo->insertRequest($r);

        $kindText = ['order' => 'Kopen', 'rental' => 'Huren', 'advice' => 'Advies'][$kind];
        $body = "Nieuwe hardware-aanvraag #$id ($kindText) via de website.\n\n"
            . 'Naam: ' . $r['name'] . "\nE-mail: " . $r['email'] . "\n"
            . ($r['organization'] !== null ? 'Vereniging: ' . $r['organization'] . "\n" : '')
            . ($r['phone'] !== null ? 'Telefoon: ' . $r['phone'] . "\n" : '')
            . ($bundle !== null ? 'Pakket: ' . $bundle['name'] . "\n" : '')
            . ($r['wanted_date'] !== null ? 'Gewenste datum: ' . $r['wanted_date'] . "\n" : '')
            . 'Taal: ' . $r['lang'] . "\n"
            . ($r['message'] !== null ? "\nBericht:\n" . $r['message'] . "\n" : '')
            . "\nBekijk en beantwoord in Platformbeheer → Hardware.\n";
        foreach ($this->db->query("SELECT email FROM POS_platform_users WHERE status = 'active'")->fetchAll(\PDO::FETCH_COLUMN) as $email) {
            $this->mail->enqueue(null, (string) $email, 'HorecaPOS: hardware-aanvraag #' . $id, $body);
        }

        return ['ok' => true];
    }

    // ---------------------------------------------------------------- platformbeheer

    /** @return array<string, mixed> */
    public function admin(): array
    {
        return [
            'products' => $this->repo->products(false),
            'bundles' => $this->repo->bundles(null, false),
            'units' => $this->repo->units(),
            'requests' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'], 'kind' => $r['kind'], 'bundle' => $r['bundle'], 'name' => $r['name'], 'email' => $r['email'],
                'organization' => $r['organization'], 'phone' => $r['phone'], 'wanted_date' => $r['wanted_date'], 'message' => $r['message'],
                'lang' => $r['lang'], 'created_at' => $r['created_at'], 'handled_at' => $r['handled_at'],
            ], $this->repo->requests()),
            'sales' => $this->salesEnabled(),
            'rental' => $this->rentalEnabled(),
        ];
    }

    /** @param array<string, mixed> $data */
    public function saveProduct(?int $id, array $data): int
    {
        if ($id !== null && $this->repo->product($id) === null) {
            throw HttpException::notFound();
        }
        $in = new Input($data);
        $p = [
            'category' => $in->oneOf('category', self::CATEGORIES, true),
            'name' => $in->string('name', true, 80, 2),
            'text_nl' => $in->string('text_nl', false, 400),
            'text_fr' => $in->string('text_fr', false, 400),
            'text_en' => $in->string('text_en', false, 400),
            'label' => $in->oneOf('label', self::LABELS, false) ?? 'compatible',
            'tested_on' => $in->string('tested_on', false, 10),
            'direct_print' => ($data['direct_print'] ?? false) === true,
            'link_url' => $in->string('link_url', false, 500),
            'link_shop' => $in->string('link_shop', false, 60),
            'sort_order' => $in->int('sort_order', false, 0, 9999) ?? 0,
            'is_active' => ($data['is_active'] ?? true) !== false,
        ];
        // Alleen gewone https-links (geen javascript: of data:).
        if ($p['link_url'] !== null && (!str_starts_with($p['link_url'], 'https://') || filter_var($p['link_url'], FILTER_VALIDATE_URL) === false)) {
            $in->addError('link_url', 'Een volledige https://-link.');
        }
        if ($p['tested_on'] !== null && \DateTimeImmutable::createFromFormat('!Y-m-d', $p['tested_on']) === false) {
            $in->addError('tested_on', 'Ongeldige datum.');
        }
        $in->validate();

        return $this->repo->saveProduct($id, $p);
    }

    /** Foto als data-URL of base64; alleen JPEG, PNG of WebP tot 500 kB; null wist de foto. */
    public function saveImage(int $id, ?string $data): void
    {
        if ($this->repo->product($id) === null) {
            throw HttpException::notFound();
        }
        if ($data === null || $data === '') {
            $this->repo->setImage($id, null, null);

            return;
        }
        $raw = base64_decode((string) preg_replace('#^data:image/[a-z]+;base64,#', '', $data), true);
        $info = $raw !== false && $raw !== '' ? @getimagesizefromstring($raw) : false;
        if ($raw === false || strlen($raw) > self::IMAGE_MAX) {
            throw \App\Core\Http\ValidationException::field('image', 'Een foto van maximaal 500 kB.');
        }
        if ($info === false || !in_array($info['mime'] ?? '', self::IMAGE_TYPES, true)) {
            throw \App\Core\Http\ValidationException::field('image', 'Alleen JPEG, PNG of WebP.');
        }
        $this->repo->setImage($id, $raw, (string) $info['mime']);
    }

    /** @param array<string, mixed> $data */
    public function saveBundle(?int $id, array $data): int
    {
        if ($id !== null && $this->repo->bundle($id) === null) {
            throw HttpException::notFound();
        }
        $in = new Input($data);
        $b = [
            'kind' => $in->oneOf('kind', ['sale', 'rental'], true),
            'name' => $in->string('name', true, 80, 2),
            'text_nl' => $in->string('text_nl', false, 600),
            'text_fr' => $in->string('text_fr', false, 600),
            'text_en' => $in->string('text_en', false, 600),
            'price_cents' => $in->int('price_cents', true, 0, 10_000_000),
            'deposit_cents' => $in->int('deposit_cents', false, 0, 10_000_000) ?? 0,
            'shipping_cents' => $in->int('shipping_cents', false, 0, 100_000) ?? 0,
            'can_ship' => ($data['can_ship'] ?? true) !== false,
            'can_pickup' => ($data['can_pickup'] ?? true) !== false,
            'is_active' => ($data['is_active'] ?? true) !== false,
            'sort_order' => $in->int('sort_order', false, 0, 9999) ?? 0,
        ];
        $items = [];
        foreach ($in->list('items', true, 30) ?? [] as $i => $item) {
            $pid = is_array($item) ? ($item['product_id'] ?? null) : null;
            $qty = is_array($item) ? ($item['quantity'] ?? 1) : null;
            if (!is_int($pid) || !is_int($qty) || $qty < 1 || $qty > 20 || $this->repo->product($pid) === null || isset($items[$pid])) {
                $in->addError("items.$i", 'Ongeldig toestel of aantal.');
                continue;
            }
            $items[$pid] = ['product_id' => $pid, 'quantity' => $qty];
        }
        if ($items === []) {
            $in->addError('items', 'Minstens één toestel.');
        }
        if (!$b['can_ship'] && !$b['can_pickup']) {
            $in->addError('can_pickup', 'Verzenden of afhalen (of allebei).');
        }
        $in->validate();

        return $this->repo->saveBundle($id, $b, array_values($items));
    }

    /** @param array<string, mixed> $data */
    public function saveUnit(?int $id, array $data): int
    {
        $in = new Input($data);
        $productId = (int) $in->int('product_id', true, 1);
        $serial = (string) $in->string('serial', true, 60, 1);
        $state = $in->oneOf('state', ['available', 'maintenance', 'sold', 'retired'], false) ?? 'available';
        $note = $in->string('note', false, 200);
        $in->validate();
        if ($this->repo->product($productId) === null) {
            throw \App\Core\Http\ValidationException::field('product_id', 'Onbekend toestel.');
        }
        try {
            return $this->repo->saveUnit($id, $productId, $serial, $state, $note);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw \App\Core\Http\ValidationException::field('serial', 'Dit serienummer bestaat al voor dit toestel.');
            }
            throw $e;
        }
    }

    public function handleRequest(int $id): void
    {
        if (!$this->repo->handleRequest($id, SystemClock::toDb($this->clock->now()))) {
            throw HttpException::notFound();
        }
    }

    /** Opruimen (TaskRunner): aanvragen ouder dan een jaar. */
    public function prune(): int
    {
        return $this->repo->pruneRequests(SystemClock::toDb($this->clock->now()->modify('-1 year')));
    }
}
