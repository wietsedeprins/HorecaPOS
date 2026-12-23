<?php

/**
 * HorecaPOS print-bridge (Sprint 5, beslissing F3): draait op een pc in de zaak die altijd aan staat.
 * Haalt printjobs op bij pos.omewiet.be (uitgaande HTTPS, elke 2 s) en stuurt ze naar de bonprinters
 * in het lokale netwerk: rechtstreeks via TCP 9100 ("raw") of via ePOS-Print over HTTP ("epos").
 *
 * Eén bestand, geen extra pakketten. Vereist PHP 8.1+ met de extensie openssl (voor HTTPS).
 *
 *   php print-bridge.php koppel https://pos.omewiet.be ABCD-EFGH   eenmalig: koppelen met de code uit Beheer → Toestellen
 *   php print-bridge.php start                                    blijft draaien (zie de handleiding voor automatisch starten)
 *   php print-bridge.php test 192.168.1.50 [raw|epos]             testbon rechtstreeks naar een printer, zonder server
 *   php print-bridge.php status                                   toont de koppeling (zonder geheimen)
 *
 * De koppeling (adres + toestelsleutel) staat in print-bridge.json naast dit bestand. Deel dat
 * bestand niet: wie het heeft, kan printjobs van je zaak ophalen. Intrekken kan in Beheer → Toestellen.
 */

declare(strict_types=1);

const BRIDGE_VERSION = '1.1'; // 1.1 (Sprint 26): papiersensor

if (PHP_SAPI !== 'cli') {
    exit(1);
}

final class Bridge
{
    private array $cookies = [];
    private ?string $csrf = null;
    private string $configFile;
    private string $logFile;
    private int $lastStatusCheck = 0;
    /** @var array<int, array{ok: bool, error: ?string}> */
    private array $statuses = [];
    private bool $lastBatchOk = true;

    public function __construct(string $dir)
    {
        $this->configFile = $dir . DIRECTORY_SEPARATOR . 'print-bridge.json';
        $this->logFile = $dir . DIRECTORY_SEPARATOR . 'print-bridge.log';
    }

    // ---------------------------------------------------------------- commando's

    public function pair(string $base, string $code): int
    {
        $base = rtrim($base, '/');
        if (!preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?(/.*)?$#', $base) && !preg_match('#^http://(127\.0\.0\.1|localhost)(:\d+)?#', $base)) {
            $this->say('Gebruik het https-adres van HorecaPOS, bv. https://pos.omewiet.be');

            return 1;
        }
        $this->cookies = [];
        $res = $this->http('POST', $base . '/api/v1/device/pair', ['code' => strtoupper(trim($code))], $base);
        if ($res['status'] !== 200 || !isset($this->cookies['horecapos_device'])) {
            $this->say('Koppelen mislukt (HTTP ' . $res['status'] . '): ' . ($res['json']['error']['message'] ?? 'onbekende fout'));

            return 1;
        }
        $type = $res['json']['data']['device']['type'] ?? '';
        if ($type !== 'print_bridge') {
            $this->say("Dit toestel is van type '$type'. Maak in Beheer → Toestellen een toestel van type 'Print-bridge' aan.");

            return 1;
        }
        $this->saveConfig(['base' => $base, 'device' => $this->cookies['horecapos_device'], 'name' => $res['json']['data']['device']['name'] ?? '']);
        $this->say('Gekoppeld als "' . ($res['json']['data']['device']['name'] ?? '') . '". Start nu: php print-bridge.php start');

        return 0;
    }

    public function status(): int
    {
        $c = $this->config();
        if ($c === null) {
            $this->say('Nog niet gekoppeld. Gebruik: php print-bridge.php koppel https://pos.omewiet.be CODE');

            return 1;
        }
        $this->say('Gekoppeld met ' . $c['base'] . ' als "' . $c['name'] . '" (versie ' . BRIDGE_VERSION . ', PHP ' . PHP_VERSION . ').');

        return 0;
    }

    public function test(string $address, string $transport): int
    {
        $bytes = "\x1B@\x1Bt\x13\x1Ba\x01\x1D!\x11TEST\n\x1D!\x00HorecaPOS print-bridge\n" . date('d/m/Y H:i:s') . "\n"
            . "Tekens: \x82 \x8A \x85 \x87 \xD5\n\x1Bd\x04";
        [$ok, $error] = $this->deliver($address, $transport, $bytes);
        $this->say($ok ? "Testbon verstuurd naar $address ($transport)." : "Mislukt: $error");

        return $ok ? 0 : 1;
    }

    public function run(): int
    {
        $c = $this->config();
        if ($c === null) {
            $this->say('Nog niet gekoppeld. Gebruik eerst: php print-bridge.php koppel https://pos.omewiet.be CODE');

            return 1;
        }
        $this->cookies = ['horecapos_device' => $c['device']];
        $this->log('Gestart (versie ' . BRIDGE_VERSION . ') voor ' . $c['base']);
        $wait = 2;
        $failures = 0;
        while (true) {
            try {
                $res = $this->post($c['base'], '/api/v1/print/bridge/poll', ['printers' => (object) $this->statuses]);
                if ($res['status'] === 401 || $res['status'] === 403) {
                    $this->log('Toegang geweigerd (HTTP ' . $res['status'] . '): is de bridge ingetrokken? Opnieuw koppelen nodig.');
                    sleep(60);
                    continue;
                }
                if (in_array($res['status'], [429, 503, 508], true)) {
                    $wait = max(5, (int) ($res['retry_after'] ?? 5)); // hosting vraagt om te wachten
                    $this->log("Server druk bezet (HTTP {$res['status']}), wacht {$wait} s.");
                    sleep($wait);
                    continue;
                }
                if ($res['status'] !== 200) {
                    throw new RuntimeException('HTTP ' . $res['status']);
                }
                $data = $res['json']['data'];
                $failures = 0;
                $this->checkPrinters($data['printers']);
                $this->lastBatchOk = true;
                foreach ($data['jobs'] as $job) {
                    $this->lastBatchOk = $this->handle($c['base'], $job) && $this->lastBatchOk;
                }
                $wait = $data['jobs'] !== [] && $this->lastBatchOk ? 0 : max(1, (int) ($data['poll_seconds'] ?? 2));
            } catch (Throwable $e) {
                $failures++;
                $wait = min(60, 2 ** min($failures, 5)); // 2, 4, 8, 16, 32, 60 s
                $this->log('Geen verbinding met de server (' . $e->getMessage() . '), nieuwe poging over ' . $wait . ' s.');
            }
            if ($wait > 0) {
                sleep($wait);
            }
        }
    }

    // ---------------------------------------------------------------- printen

    /** @return bool of de job geprint werd */
    private function handle(string $base, array $job): bool
    {
        $bytes = base64_decode((string) $job['content'], true);
        if ($bytes === false || $job['address'] === null) {
            $this->post($base, '/api/v1/print/bridge/jobs/' . $job['id'] . '/result', ['status' => 'failed', 'error' => 'Ongeldige job of geen printeradres']);

            return false;
        }
        [$ok, $error] = $this->deliver((string) $job['address'], (string) $job['transport'], $bytes);
        $this->statuses[(int) $job['printer_id']] = ['ok' => $ok, 'error' => $error];
        $this->log(sprintf('Job %d (%s) → %s: %s', $job['id'], $job['type'], $job['address'], $ok ? 'geprint' : 'MISLUKT: ' . $error));
        // Bevestigen; lukt dat niet, dan claimt de server de job na 30 s opnieuw (liever dubbel dan niet).
        for ($i = 0; $i < 3; $i++) {
            try {
                $r = $this->post($base, '/api/v1/print/bridge/jobs/' . $job['id'] . '/result', ['status' => $ok ? 'printed' : 'failed', 'error' => $error]);
                if ($r['status'] === 200 || $r['status'] === 404 || $r['status'] === 409) {
                    return $ok;
                }
            } catch (Throwable) {
            }
            sleep(1 + $i);
        }

        return $ok;
    }

    /** @return array{0: bool, 1: ?string} */
    private function deliver(string $address, string $transport, string $bytes): array
    {
        [$host, $port] = array_pad(explode(':', $address, 2), 2, null);
        if ($transport === 'epos') {
            return $this->deliverEpos($host, $port !== null ? (int) $port : 80, $bytes);
        }
        $fp = @stream_socket_client('tcp://' . $host . ':' . ($port ?? 9100), $errno, $errstr, 5);
        if ($fp === false) {
            return [false, "Printer niet bereikbaar ($errstr)"];
        }
        stream_set_timeout($fp, 10);
        $written = 0;
        while ($written < strlen($bytes)) {
            $n = @fwrite($fp, substr($bytes, $written));
            if ($n === false || $n === 0) {
                fclose($fp);

                return [false, 'Verbinding met de printer viel weg'];
            }
            $written += $n;
        }
        fclose($fp);

        return [true, null];
    }

    /** ePOS-Print: de ESC/POS-bytes in hex binnen <command> (Epson ePOS-Print XML). */
    private function deliverEpos(string $host, int $port, string $bytes): array
    {
        $xml = '<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'
            . '<epos-print xmlns="http://www.epson-pos.com/schemas/2011/03/epos-print"><command>' . bin2hex($bytes) . '</command></epos-print>'
            . '</s:Body></s:Envelope>';
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'timeout' => 15, 'ignore_errors' => true,
            'header' => "Content-Type: text/xml; charset=utf-8\r\nSOAPAction: \"\"\r\n", 'content' => $xml,
        ]]);
        $body = @file_get_contents('http://' . $host . ':' . $port . '/cgi-bin/epos/service.cgi?devid=local_printer&timeout=10000', false, $ctx);
        if ($body === false) {
            return [false, 'Printer niet bereikbaar via ePOS-Print'];
        }
        if (preg_match('/success="true"/', $body)) {
            return [true, null];
        }
        preg_match('/code="([^"]*)"/', $body, $m);

        return [false, 'Printer meldt: ' . ($m[1] ?? 'onbekende fout')];
    }

    /**
     * Sprint 26: papiersensor via ESC/POS "real-time status" (DLE EOT 4). Bit 5-6 (0x60) = papier
     * op, bit 2-3 (0x0C) = papier bijna op. Geen of een ongeldig antwoord (printer kent het niet):
     * null, dan blijft alleen "bereikbaar" gelden.
     */
    public static function paperStatus(?string $byte): ?string
    {
        if ($byte === null || strlen($byte) !== 1) {
            return null;
        }
        $b = ord($byte);
        if (($b & 0x93) !== 0x12) { // vaste bits van een statusbyte: 0xx1 xx10
            return null;
        }
        if (($b & 0x60) !== 0) {
            return 'Papier op';
        }

        return ($b & 0x0C) !== 0 ? 'Papier bijna op' : 'ok';
    }

    /** Elke 30 s: bereikbaarheid van elke printer en, bij een gewone netwerkprinter, het papier. */
    private function checkPrinters(array $printers): void
    {
        if (time() - $this->lastStatusCheck < 30) {
            return;
        }
        $this->lastStatusCheck = time();
        $known = [];
        foreach ($printers as $p) {
            $known[(int) $p['id']] = true;
            if ($p['address'] === null) {
                continue;
            }
            [$host, $port] = array_pad(explode(':', (string) $p['address'], 2), 2, null);
            $port = $port !== null ? (int) $port : ($p['transport'] === 'epos' ? 80 : 9100);
            $fp = @stream_socket_client("tcp://$host:$port", $errno, $errstr, 3);
            $paper = null;
            if ($fp !== false) {
                if ($p['transport'] !== 'epos') {
                    stream_set_timeout($fp, 1);
                    @fwrite($fp, "\x10\x04\x04");
                    $read = @fread($fp, 1);
                    $paper = self::paperStatus($read === false || $read === '' ? null : $read);
                }
                fclose($fp);
            }
            $error = match (true) {
                $fp === false => "Niet bereikbaar ($errstr)",
                $paper !== null && $paper !== 'ok' => $paper,
                default => null,
            };
            // "Papier bijna op" is een waarschuwing: de printer drukt nog af.
            $this->statuses[(int) $p['id']] = ['ok' => $fp !== false && $paper !== 'Papier op', 'error' => $error];
        }
        $this->statuses = array_intersect_key($this->statuses, $known);
    }

    // ---------------------------------------------------------------- http

    private function post(string $base, string $path, array $body): array
    {
        if ($this->csrf === null) {
            $this->csrf = (string) ($this->http('GET', $base . '/api/v1/auth/csrf', null, $base)['json']['data']['csrf_token'] ?? '');
        }
        $res = $this->http('POST', $base . $path, $body, $base);
        if ($res['status'] === 419) { // sessie verlopen: nieuw token en één keer opnieuw
            $this->csrf = null;
            $this->csrf = (string) ($this->http('GET', $base . '/api/v1/auth/csrf', null, $base)['json']['data']['csrf_token'] ?? '');
            $res = $this->http('POST', $base . $path, $body, $base);
        }

        return $res;
    }

    /** @return array{status: int, json: ?array, retry_after: ?int} */
    private function http(string $method, string $url, ?array $body, string $base): array
    {
        if ($method === 'POST' && $this->csrf === null && !str_ends_with($url, '/auth/csrf')) {
            $this->csrf = (string) ($this->http('GET', $base . '/api/v1/auth/csrf', null, $base)['json']['data']['csrf_token'] ?? '');
        }
        $headers = ['Accept: application/json', 'User-Agent: HorecaPOS-print-bridge/' . BRIDGE_VERSION];
        if ($this->cookies !== []) {
            $headers[] = 'Cookie: ' . implode('; ', array_map(static fn ($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'timeout' => 20, 'ignore_errors' => true, 'header' => implode("\r\n", $headers) . "\r\n",
            'content' => $body !== null ? json_encode($body, JSON_THROW_ON_ERROR) : '',
        ], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true] + $this->caFile()]);
        $http_response_header = [];
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false && $http_response_header === []) {
            throw new RuntimeException('geen antwoord van ' . parse_url($url, PHP_URL_HOST));
        }
        $status = 0;
        $retry = null;
        foreach ($http_response_header as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            } elseif (preg_match('/^Set-Cookie:\s*([^=;\s]+)=([^;]*)/i', $h, $m)) {
                if ($m[2] === '' || $m[2] === 'deleted') {
                    unset($this->cookies[$m[1]]);
                } else {
                    $this->cookies[$m[1]] = $m[2];
                }
            } elseif (preg_match('/^Retry-After:\s*(\d+)/i', $h, $m)) {
                $retry = (int) $m[1];
            }
        }
        $json = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (isset($json['data']['csrf_token'])) {
            $this->csrf = (string) $json['data']['csrf_token'];
        }

        return ['status' => $status, 'json' => is_array($json) ? $json : null, 'retry_after' => $retry];
    }

    /**
     * PHP op Windows kent standaard geen basiscertificaten: leg cacert.pem (https://curl.se/ca/cacert.pem)
     * naast dit bestand, of stel openssl.cafile in php.ini in.
     */
    private function caFile(): array
    {
        $file = dirname($this->configFile) . DIRECTORY_SEPARATOR . 'cacert.pem';

        return is_file($file) ? ['cafile' => $file] : [];
    }

    // ---------------------------------------------------------------- bestanden

    private function config(): ?array
    {
        if (!is_file($this->configFile)) {
            return null;
        }
        $c = json_decode((string) file_get_contents($this->configFile), true);

        return is_array($c) && isset($c['base'], $c['device']) ? $c : null;
    }

    private function saveConfig(array $c): void
    {
        file_put_contents($this->configFile, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        @chmod($this->configFile, 0600);
    }

    private function log(string $line): void
    {
        $line = date('Y-m-d H:i:s') . ' ' . $line;
        $this->say($line);
        if (is_file($this->logFile) && filesize($this->logFile) > 1_000_000) {
            @rename($this->logFile, $this->logFile . '.1'); // max. ±2 MB logboek
        }
        @file_put_contents($this->logFile, $line . PHP_EOL, FILE_APPEND);
    }

    private function say(string $line): void
    {
        fwrite(STDOUT, $line . PHP_EOL);
    }
}

$bridge = new Bridge(__DIR__);
$cmd = $argv[1] ?? '';
exit(match ($cmd) {
    'koppel', 'pair' => isset($argv[2], $argv[3]) ? $bridge->pair($argv[2], $argv[3]) : usage(1),
    'start', 'run' => $bridge->run(),
    'test' => isset($argv[2]) ? $bridge->test($argv[2], ($argv[3] ?? 'raw') === 'epos' ? 'epos' : 'raw') : usage(1),
    'status' => $bridge->status(),
    default => usage($cmd === '' ? 0 : 1),
});

function usage(int $code): int
{
    fwrite(STDOUT, "HorecaPOS print-bridge " . BRIDGE_VERSION . "\n  php print-bridge.php koppel https://pos.omewiet.be CODE\n  php print-bridge.php start\n  php print-bridge.php test 192.168.1.50 [raw|epos]\n  php print-bridge.php status\n");

    return $code;
}
