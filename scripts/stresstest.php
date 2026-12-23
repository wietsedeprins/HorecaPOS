<?php

declare(strict_types=1);

/*
 * HorecaPOS - stresstest met echte bestellingen en betalingen.
 *
 * Elke gesimuleerde kassa koppelt zich als toestel, meldt een medewerker aan met de PIN, opent
 * de lade en verkoopt dan in een lus: bestelling doorsturen, afrekenen (cash of kaart via de
 * SIMULATOR-terminal) en de status opvragen, zoals een echte kassa. Op het einde volgt een
 * overzicht van antwoordtijden en fouten per stap.
 *
 * LET OP: dit maakt ECHTE tickets aan (ze tellen in de rapporten en het journaal). Gebruik het
 * alleen op de testomgeving (APP_ENV=staging) of op een installatie die nadien toch wordt
 * overschreven. Zonder --ook-productie weigert het script elke omgeving zonder testbanner.
 * Een echte betaalterminal wordt nooit gebruikt: kaartbetalingen alleen met de simulator.
 *
 * Gebruik (op de server, in de map van de TESTomgeving):
 *   docker compose exec app php scripts/stresstest.php https://pos-test.example.be \
 *       --codes=ABCD-EFGH,IJKL-MNOP --medewerker="Stresstest" [opties]
 *
 * Opties:
 *   --codes=A,B,...     koppelcodes, één per gesimuleerde kassa (Beheer → Toestellen, type
 *                       Kassa of Tablet). Maximaal 10.
 *   --medewerker=NAAM   medewerker (tegel) waarmee elke kassa zich aanmeldt. De PIN wordt
 *                       gevraagd zonder hem te tonen, of komt uit de omgevingsvariabele STRESS_PIN.
 *   --duur=SECONDEN     standaard 300.
 *   --tempo=N           bestellingen per minuut per kassa (standaard 6). 0 = zo snel mogelijk.
 *   --kaart=PCT         aandeel kaartbetalingen via de simulator (standaard 30).
 *   --ook-productie     ook toelaten op een omgeving zonder testbanner (er wordt om bevestiging gevraagd).
 *
 * Er worden geen wachtwoorden, PIN's of sleutels bewaard of getoond.
 */

const MAX_KASSAS = 10;
const UA = 'HorecaPOS-stresstest/1';

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!function_exists('curl_init')) {
    fwrite(STDERR, "De PHP-uitbreiding curl ontbreekt.\n");
    exit(1);
}

if (($argv[1] ?? '') === '--worker') {
    exit(worker(json_decode((string) stream_get_contents(STDIN), true) ?: []));
}
exit(main($argv));

// ------------------------------------------------------------------------------------- hoofd

function main(array $argv): int
{
    $base = '';
    $opt = ['codes' => '', 'medewerker' => '', 'duur' => '300', 'tempo' => '6', 'kaart' => '30', 'ook-productie' => false];
    foreach (array_slice($argv, 1) as $a) {
        if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $a, $m)) {
            if (!array_key_exists($m[1], $opt)) {
                return fail("Onbekende optie --{$m[1]}.");
            }
            $opt[$m[1]] = isset($m[2]) ? $m[2] : true;
        } elseif ($base === '') {
            $base = rtrim($a, '/');
        } else {
            return fail("Onbekend argument: $a");
        }
    }
    if (!preg_match('#^https?://[^/\s]+$#', $base)) {
        return fail('Gebruik: php scripts/stresstest.php https://pos-test.example.be --codes=ABCD-EFGH --medewerker="Naam" [--duur=300] [--tempo=6] [--kaart=30]');
    }
    $codes = array_values(array_filter(array_map('trim', explode(',', (string) $opt['codes'])), 'strlen'));
    if ($codes === [] || count($codes) > MAX_KASSAS) {
        return fail('Geef 1 tot ' . MAX_KASSAS . ' koppelcodes met --codes=A,B,... (één per kassa).');
    }
    if (trim((string) $opt['medewerker']) === '') {
        return fail('Geef de medewerker met --medewerker="Naam" (zoals op de tegel van de kassa).');
    }
    foreach (['duur' => [10, 7200], 'tempo' => [0, 120], 'kaart' => [0, 100]] as $k => [$min, $max]) {
        if (!ctype_digit((string) $opt[$k]) || (int) $opt[$k] < $min || (int) $opt[$k] > $max) {
            return fail("--$k moet een geheel getal tussen $min en $max zijn.");
        }
    }

    // Veiligheid: alleen een testomgeving, tenzij uitdrukkelijk anders gevraagd.
    $page = (new Client($base))->request('GET', '/kassa');
    if ($page['status'] !== 200) {
        return fail("$base/kassa antwoordt met HTTP {$page['status']}. Klopt het adres?");
    }
    $staging = str_contains($page['raw'], 'class="env-staging"');
    if (!$staging) {
        if ($opt['ook-productie'] !== true) {
            return fail("$base is GEEN testomgeving (geen testbanner). Dit script maakt echte tickets aan.\n"
                . 'Alleen als die gegevens nadien toch verdwijnen (bv. productie vóór de overstap): voeg --ook-productie toe.');
        }
        echo "Dit is GEEN testomgeving. Er worden echte tickets aangemaakt die in rapporten en journaal tellen.\n";
        echo 'Typ PRODUCTIE om toch door te gaan: ';
        if (trim((string) fgets(STDIN)) !== 'PRODUCTIE') {
            return fail('Gestopt.');
        }
    }

    $pin = getenv('STRESS_PIN');
    if ($pin === false || $pin === '') {
        $pin = askHidden('PIN van ' . $opt['medewerker'] . ' (wordt niet getoond): ');
    }
    if (!preg_match('/^\d{4,6}$/', $pin)) {
        return fail('De PIN moet uit 4 tot 6 cijfers bestaan.');
    }

    $dir = sys_get_temp_dir() . '/horecapos-stress-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700);
    $duration = (int) $opt['duur'];
    $startAt = time() + 30; // tijd om te koppelen en aan te melden
    $end = $startAt + $duration;
    printf("Stresstest op %s%s: %d kassa('s), %d s, %s, %d%% kaart.\n", $base, $staging ? ' (testomgeving)' : '', count($codes), $duration,
        (int) $opt['tempo'] === 0 ? 'zo snel mogelijk' : $opt['tempo'] . ' bestellingen/min per kassa', (int) $opt['kaart']);

    $procs = [];
    foreach ($codes as $i => $code) {
        $cfg = ['id' => $i + 1, 'base' => $base, 'code' => $code, 'staff' => $opt['medewerker'], 'pin' => $pin, 'end' => $end,
            'start_after' => $startAt, 'tempo' => (int) $opt['tempo'], 'card' => (int) $opt['kaart'], 'out' => "$dir/k" . ($i + 1)];
        $p = proc_open([PHP_BINARY, __FILE__, '--worker'], [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
        if (!is_resource($p)) {
            return fail('Kon geen werkproces starten.');
        }
        fwrite($pipes[0], (string) json_encode($cfg));
        fclose($pipes[0]);
        $procs[] = $p;
        if ($i === 0) {
            // Eerst één kassa: bij een foute PIN of medewerker stoppen we, zodat de PIN niet
            // door elke kassa opnieuw fout wordt ingegeven (en de medewerker geblokkeerd raakt).
            while (proc_get_status($p)['running'] && !is_file("$dir/k1.json")) {
                usleep(200000);
            }
            $first = json_decode((string) @file_get_contents("$dir/k1.json"), true) ?: [];
            if (empty($first['ready'])) {
                proc_close($p);
                echo "De eerste kassa kon niet starten; de andere worden niet gekoppeld (hun codes blijven bruikbaar).\n";
                report($dir, $duration);
                array_map('unlink', glob("$dir/*") ?: []);
                rmdir($dir);

                return 1;
            }
        }
        usleep(200000);
    }
    $pin = '';
    $tty = function_exists('stream_isatty') && stream_isatty(STDERR);
    $shown = 0;
    while (array_filter($procs, static fn ($p) => proc_get_status($p)['running'])) {
        $left = max(0, $end - time());
        if ($tty) {
            fprintf(STDERR, "\r  bezig... nog %3d s ", $left);
        } elseif (time() - $shown >= 30) {
            fprintf(STDERR, "  bezig... nog %d s\n", $left);
            $shown = time();
        }
        sleep(1);
    }
    if ($tty) {
        fprintf(STDERR, "\r%30s\r", '');
    }
    foreach ($procs as $p) {
        proc_close($p);
    }
    report($dir, $duration);
    array_map('unlink', glob("$dir/*") ?: []);
    rmdir($dir);

    return 0;
}

function report(string $dir, int $duration): void
{
    $rows = [];
    $sum = ['orders' => 0, 'tickets' => 0, 'cents' => 0, 'card_ok' => 0, 'card_declined' => 0, 'cash' => 0, 'errors' => []];
    $ready = 0;
    foreach (glob("$dir/k*.log") ?: [] as $f) {
        foreach (file($f, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            [$action, $status, $ms] = explode(' ', $line) + [null, null, null];
            $rows[$action][] = [(int) $status, (float) $ms];
        }
    }
    foreach (glob("$dir/k*.json") ?: [] as $f) {
        $s = json_decode((string) file_get_contents($f), true) ?: [];
        $ready += !empty($s['ready']) ? 1 : 0;
        foreach (['orders', 'tickets', 'cents', 'card_ok', 'card_declined', 'cash'] as $k) {
            $sum[$k] += (int) ($s[$k] ?? 0);
        }
        foreach ($s['errors'] ?? [] as $e) {
            $sum['errors'][] = 'kassa ' . ($s['id'] ?? '?') . ': ' . $e;
        }
    }

    echo "\nResultaat\n=========\n";
    printf("Kassa's actief: %d\n", $ready);
    printf("Bestellingen: %d, tickets: %d (cash %d, kaart %d, kaart geweigerd %d), omzet %s\n",
        $sum['orders'], $sum['tickets'], $sum['cash'], $sum['card_ok'], $sum['card_declined'], euro($sum['cents']));
    printf("Tempo: %.1f tickets per minuut in totaal\n", $duration > 0 ? $sum['tickets'] * 60 / $duration : 0);

    echo "\nStap                     aantal  fouten   mediaan       95%        max\n";
    $allErr = 0;
    $allN = 0;
    $worst95 = 0.0;
    foreach (['koppelen', 'aanmelden', 'lade', 'kaart', 'doorsturen', 'terminal-start', 'terminal-status', 'afrekenen', 'status'] as $action) {
        if (!isset($rows[$action])) {
            continue;
        }
        $n = count($rows[$action]);
        $err = count(array_filter($rows[$action], static fn ($r) => $r[0] < 200 || $r[0] >= 400));
        $t = array_column($rows[$action], 1);
        sort($t);
        $p50 = $t[(int) floor(($n - 1) * 0.5)];
        $p95 = $t[(int) floor(($n - 1) * 0.95)];
        $allErr += $err;
        $allN += $n;
        if (in_array($action, ['doorsturen', 'afrekenen', 'status'], true)) {
            $worst95 = max($worst95, $p95);
        }
        printf("%-22s %7d %7d %7.0f ms %7.0f ms %7.0f ms\n", $action, $n, $err, $p50, $p95, end($t));
    }
    $codes = [];
    foreach ($rows as $list) {
        foreach ($list as [$st]) {
            $codes[$st] = ($codes[$st] ?? 0) + 1;
        }
    }
    ksort($codes);
    echo 'HTTP-codes: ' . implode(', ', array_map(static fn ($c, $n) => ($c === 0 ? 'geen antwoord' : $c) . "=$n", array_keys($codes), $codes)) . "\n";

    if ($sum['errors']) {
        echo "\nMeldingen en eerste fouten:\n";
        foreach (array_slice(array_unique($sum['errors']), 0, 10) as $e) {
            echo "  - $e\n";
        }
    }

    echo "\nBeoordeling: ";
    if ($ready === 0 || $sum['tickets'] === 0) {
        echo "NIET GESLAAGD - er werd niets verkocht (zie de fouten hierboven).\n";
    } elseif ($allErr === 0 && $worst95 < 1000) {
        printf("GESLAAGD - geen fouten, 95%% van de verkoopstappen binnen %.0f ms.\n", $worst95);
    } elseif ($allErr <= max(1, (int) ($allN * 0.01)) && $worst95 < 2000) {
        printf("AANVAARDBAAR - %d fout(en) op %d verzoeken, 95%% binnen %.0f ms. Bekijk de fouten.\n", $allErr, $allN, $worst95);
    } else {
        printf("NIET GESLAAGD - %d fout(en) op %d verzoeken, 95%% binnen %.0f ms.\n", $allErr, $allN, $worst95);
    }
    echo "Ter vergelijking: een drukke avond met 3 kassa's is ongeveer 1 ticket per minuut per kassa.\n";
    echo "\nNadien: trek de testtoestellen in (Beheer → Toestellen). De tickets blijven in de testomgeving;\n"
        . "maak ze leeg met docker/copy-prod-to-test.sh (vanuit de map van prod) als je opnieuw wilt beginnen.\n";
}

// ------------------------------------------------------------------------------------- werker

function worker(array $cfg): int
{
    $id = (int) ($cfg['id'] ?? 0);
    $log = fopen($cfg['out'] . '.log', 'w');
    $state = ['id' => $id, 'ready' => false, 'orders' => 0, 'tickets' => 0, 'cents' => 0, 'card_ok' => 0, 'card_declined' => 0, 'cash' => 0, 'errors' => []];
    $save = static function () use (&$state, $cfg): void {
        file_put_contents($cfg['out'] . '.json', (string) json_encode($state));
    };
    $c = new Client((string) $cfg['base'], static function (string $action, int $status, float $ms) use ($log): void {
        fwrite($log, sprintf("%s %d %.1f\n", $action, $status, $ms));
    });
    $error = static function (string $where, array $r) use (&$state, $save): void {
        $msg = $r['json']['error']['message'] ?? $r['json']['error']['code'] ?? ($r['status'] === 0 ? 'geen antwoord (' . $r['raw'] . ')' : 'HTTP ' . $r['status']);
        $state['errors'][] = "$where: $msg";
        $save();
    };

    try {
        $r = $c->request('GET', '/api/v1/auth/csrf', null, 'koppelen');
        $c->csrf = (string) ($r['json']['data']['csrf_token'] ?? '');
        $r = $c->request('POST', '/api/v1/device/pair', ['code' => $cfg['code']], 'koppelen');
        if ($r['status'] !== 200) {
            $error('koppelen', $r);
            return 1;
        }
        $type = (string) ($r['json']['data']['device']['type'] ?? '');
        if (!in_array($type, ['pos', 'tablet', 'handheld'], true)) {
            $state['errors'][] = "koppelen: dit toestel is van type '$type', kies Kassa of Tablet.";
            $save();
            return 1;
        }
        $r = $c->request('GET', '/api/v1/device', null, 'koppelen');
        $staffId = null;
        foreach ($r['json']['data']['tiles'] ?? [] as $t) {
            if (mb_strtolower(trim((string) $t['display_name'])) === mb_strtolower(trim((string) $cfg['staff']))) {
                $staffId = (int) $t['id'];
            }
        }
        if ($staffId === null) {
            $state['errors'][] = 'aanmelden: geen tegel "' . $cfg['staff'] . '" op deze kassa (wel: '
                . implode(', ', array_map(static fn ($t) => $t['display_name'], $r['json']['data']['tiles'] ?? [])) . ').';
            $save();
            return 1;
        }
        $login = static function () use ($c, $cfg, $staffId, $error): bool {
            $r = $c->request('POST', '/api/v1/device/staff/login', ['user_id' => $staffId, 'pin' => $cfg['pin']], 'aanmelden');
            if ($r['status'] !== 200) {
                $error('aanmelden', $r);
                return false;
            }
            $c->csrf = (string) ($r['json']['data']['csrf_token'] ?? $c->csrf);

            return true;
        };
        if (!$login()) {
            return 1;
        }
        $cfg['pin'] = '';

        $r = $c->request('GET', '/api/v1/pos/cash', null, 'lade');
        if (($r['json']['data']['session'] ?? null) === null) {
            $r = $c->request('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 0], 'lade');
            if ($r['status'] >= 400) {
                $error('lade openen', $r);
                return 1;
            }
        }
        $r = $c->request('GET', '/api/v1/pos/terminal', null, 'lade');
        $simulator = ($r['json']['data']['terminal']['simulator'] ?? false) === true;
        if ((int) $cfg['card'] > 0 && !$simulator) {
            $state['errors'][] = 'kaart: geen simulator-terminal aan deze kassa gekoppeld; alleen cash.';
        }

        $r = $c->request('GET', '/api/v1/catalog', null, 'kaart');
        $data = $r['json']['data'] ?? [];
        $groups = [];
        foreach ($data['modifier_groups'] ?? [] as $g) {
            $groups[(int) $g['id']] = (int) ($g['min_select'] ?? $g['min'] ?? 0);
        }
        $variants = [];
        foreach ($data['products'] ?? [] as $p) {
            if (!empty($p['is_deposit']) || !empty($p['is_token_card']) || !empty($p['is_membership'])) {
                continue;
            }
            foreach ($p['modifier_group_ids'] ?? [] as $gid) {
                if (($groups[(int) $gid] ?? 0) > 0) {
                    continue 2; // verplichte keuze (bv. bakwijze): overslaan
                }
            }
            foreach ($p['variants'] as $v) {
                if (!empty($v['is_available']) && (int) $v['price_cents'] > 0 && ($v['deposit'] ?? null) === null) {
                    $variants[] = ['id' => (int) $v['id'], 'price' => (int) $v['price_cents']];
                }
            }
        }
        if ($variants === []) {
            $state['errors'][] = 'kaart: geen artikels zonder verplichte keuze of waarborg gevonden.';
            $save();
            return 1;
        }
        $isMember = (bool) ($data['members']['required'] ?? false);
        $state['ready'] = true;
        $save();

        // Iedereen tegelijk laten starten.
        while (time() < (int) $cfg['start_after']) {
            usleep(200000);
        }
        $interval = (int) $cfg['tempo'] > 0 ? 60 / (int) $cfg['tempo'] : 0;
        $next = microtime(true) + ($interval > 0 ? mt_rand(0, (int) ($interval * 1000)) / 1000 : 0);

        while (time() < (int) $cfg['end']) {
            if ($interval > 0) {
                while (microtime(true) < $next && time() < (int) $cfg['end']) {
                    usleep(100000);
                    if (mt_rand(0, 29) === 0) {
                        $c->request('GET', '/api/v1/pos/status', null, 'status');
                    }
                }
                $next += $interval;
                if (time() >= (int) $cfg['end']) {
                    break;
                }
            }

            $card = $simulator && mt_rand(1, 100) <= (int) $cfg['card'];
            [$lines, $total] = pickLines($variants, $card);
            $orderUuid = uuid7();
            $send = ['batch_uuid' => uuid7(), 'lines' => $lines,
                'order' => ['order_type' => 'counter', 'table_id' => null, 'is_member' => $isMember]];
            $r = $c->request('POST', "/api/v1/pos/orders/$orderUuid/sends", $send, 'doorsturen');
            if ($r['status'] === 401 && $login()) {
                $r = $c->request('POST', "/api/v1/pos/orders/$orderUuid/sends", $send, 'doorsturen');
            }
            if ($r['status'] >= 400 || $r['status'] === 0) {
                $error('doorsturen', $r);
                continue;
            }
            $state['orders']++;
            $view = $r['json']['data'] ?? [];
            $total = (int) ($view['outstanding_cents'] ?? $total);
            $pay = [];
            foreach ($view['sends'] ?? [] as $s) {
                foreach ($s['lines'] as $l) {
                    $pay[] = ['order_line_id' => (int) $l['id'], 'quantity' => (int) $l['quantity']];
                }
            }

            $payments = [['method' => 'cash', 'tendered_cents' => $total]];
            if ($card) {
                $tp = uuid7();
                $r = $c->request('POST', '/api/v1/pos/terminal-payments', ['uuid' => $tp, 'amount_cents' => $total, 'tip_cents' => 0, 'description' => 'Stresstest'], 'terminal-start');
                $status = (string) ($r['json']['data']['status'] ?? '');
                $until = microtime(true) + 30;
                while ($r['status'] < 400 && $status === 'pending' && microtime(true) < $until) {
                    sleep(1);
                    $r = $c->request('GET', "/api/v1/pos/terminal-payments/$tp", null, 'terminal-status');
                    $status = (string) ($r['json']['data']['status'] ?? '');
                }
                if ($status === 'succeeded') {
                    $payments = [['method' => 'card', 'amount_cents' => $total, 'tip_cents' => 0, 'terminal_payment_uuid' => $tp]];
                } else {
                    $state['card_declined']++;
                    if ($r['status'] >= 400) {
                        $error('terminal', $r);
                    }
                    if ($status === 'pending') {
                        $c->request('POST', "/api/v1/pos/terminal-payments/$tp/cancel", [], 'terminal-status');
                    }
                }
            }
            $ticket = ['ticket_uuid' => uuid7(), 'lines' => $pay, 'payments' => $payments];
            $r = $c->request('POST', '/api/v1/pos/tickets', $ticket, 'afrekenen');
            if ($r['status'] === 401 && $login()) {
                $r = $c->request('POST', '/api/v1/pos/tickets', $ticket, 'afrekenen');
            }
            if ($r['status'] >= 400 || $r['status'] === 0) {
                $error('afrekenen', $r);
                continue;
            }
            $state['tickets']++;
            $state['cents'] += $total;
            $payments[0]['method'] === 'card' ? $state['card_ok']++ : $state['cash']++;
            $c->request('GET', '/api/v1/pos/status', null, 'status');
            if ($state['tickets'] % 5 === 0) {
                $save();
            }
        }
        $c->request('POST', '/api/v1/device/staff/lock', [], 'aanmelden');
    } catch (Throwable $e) {
        $state['errors'][] = 'onverwacht: ' . $e->getMessage();
    } finally {
        $save();
        fclose($log);
    }

    return 0;
}

/** @param list<array{id: int, price: int}> $variants @return array{0: list<array<string, mixed>>, 1: int} */
function pickLines(array $variants, bool $card): array
{
    for ($try = 0; $try < 20; $try++) {
        $lines = [];
        $total = 0;
        $n = mt_rand(1, 4);
        for ($i = 0; $i < $n; $i++) {
            $v = $variants[mt_rand(0, count($variants) - 1)];
            $q = mt_rand(1, 3);
            $lines[] = ['uuid' => uuid7(), 'variant_id' => $v['id'], 'quantity' => $q, 'modifier_ids' => [], 'note' => null, 'charged_unit_cents' => $v['price']];
            $total += $q * $v['price'];
        }
        // De simulator weigert bedragen die op 13 cent eindigen; die niet gebruiken voor kaart.
        if (!$card || $total % 100 !== 13) {
            break;
        }
    }

    return [$lines, $total];
}

// ------------------------------------------------------------------------------------- hulp

final class Client
{
    public string $csrf = '';
    /** @var array<string, string> */
    private array $cookies = [];
    private CurlHandle $ch;

    /** @param null|callable(string, int, float): void $recorder */
    public function __construct(private string $base, private $recorder = null)
    {
        $this->ch = curl_init();
    }

    /** @return array{status: int, json: array<string, mixed>, raw: string} */
    public function request(string $method, string $path, ?array $body = null, ?string $action = null): array
    {
        $headers = ['Accept: application/json', 'User-Agent: ' . UA];
        if ($this->cookies) {
            $headers[] = 'Cookie: ' . implode('; ', array_map(static fn ($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        }
        if ($method !== 'GET') {
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        curl_reset($this->ch);
        curl_setopt_array($this->ch, [
            CURLOPT_URL => $this->base . $path,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => function ($ch, string $h): int {
                if (preg_match('/^set-cookie:\s*([^=;\s]+)=([^;]*)/i', $h, $m)) {
                    $this->cookies[$m[1]] = $m[2];
                }

                return strlen($h);
            },
        ]);
        if ($body !== null) {
            curl_setopt($this->ch, CURLOPT_POSTFIELDS, (string) json_encode($body));
        }
        $raw = curl_exec($this->ch);
        $status = (int) curl_getinfo($this->ch, CURLINFO_RESPONSE_CODE);
        $ms = (float) curl_getinfo($this->ch, CURLINFO_TOTAL_TIME) * 1000;
        if ($raw === false) {
            $raw = curl_error($this->ch);
            $status = 0;
        }
        if ($action !== null && $this->recorder !== null) {
            ($this->recorder)($action, $status, $ms);
        }
        $json = json_decode((string) $raw, true);

        return ['status' => $status, 'json' => is_array($json) ? $json : [], 'raw' => (string) $raw];
    }
}

function uuid7(): string
{
    $b = random_bytes(16);
    $ms = (int) (microtime(true) * 1000);
    for ($i = 5; $i >= 0; $i--) {
        $b[$i] = chr($ms & 0xff);
        $ms >>= 8;
    }
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x70);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);

    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
}

function askHidden(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $tty = @posix_isatty(STDIN) || (function_exists('stream_isatty') && stream_isatty(STDIN));
    if ($tty) {
        shell_exec('stty -echo 2>/dev/null');
    }
    $v = trim((string) fgets(STDIN));
    if ($tty) {
        shell_exec('stty echo 2>/dev/null');
    }
    fwrite(STDOUT, "\n");

    return $v;
}

function euro(int $cents): string
{
    return '€ ' . number_format($cents / 100, 2, ',', '.');
}

function fail(string $msg): int
{
    fwrite(STDERR, $msg . "\n");

    return 1;
}
