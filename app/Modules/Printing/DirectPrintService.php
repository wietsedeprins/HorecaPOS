<?php

declare(strict_types=1);

namespace App\Modules\Printing;

use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Services\Security\RateLimiter;

/**
 * Sprint 16 (V6): printen zonder pc via Epson Server Direct Print.
 *
 * De printer roept zelf (via internet) elke paar seconden het ingestelde adres aan, met de geheime
 * sleutel in het adres:
 *  - ConnectionType=GetRequest: wij antwoorden met één bon als ePOS-Print-XML (PrintRequestInfo),
 *    of met een leeg antwoord als er niets is;
 *  - ConnectionType=SetResponse (ResponseFile = PrintResponseInfo): gelukt of niet, per printjobid.
 *
 * Dezelfde wachtrij als de print-bridge: minstens één keer geprint, opnieuw proberen met
 * oplopende wachttijd, reserveprinter, "printer reageert niet".
 */
final class DirectPrintService
{
    private const LEASE = 60;
    private const MAX_ATTEMPTS = 10;
    private const FAILOVER_AFTER = 120;

    public function __construct(
        private Database $db,
        private PrintRepository $repo,
        private RateLimiter $limiter,
    ) {
    }

    public static function newToken(): string
    {
        return 'E' . rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    }

    /** @return array<string, mixed> de printer bij deze sleutel (onbekende sleutels tellen als foute poging per IP) */
    public function printer(string $token, string $ip): array
    {
        if ($this->limiter->lockedFor('sdp:bad:' . $ip) > 0) {
            throw new HttpException(429, 'too_many_requests', 'Te veel pogingen.');
        }
        $row = preg_match('/^E[A-Za-z0-9_-]{30,40}$/', $token) === 1
            ? $this->db->query("SELECT * FROM POS_printers WHERE sdp_token_hash = ? AND driver = 'epson_sdp'", [hash('sha256', $token)])->fetch()
            : false;
        if ($row === false) {
            $this->limiter->hit('sdp:bad:' . $ip, 20, 600, 900);
            throw HttpException::notFound();
        }

        return $row;
    }

    /**
     * Eén aanroep van de printer. Geeft de XML terug om te antwoorden (leeg = niets te doen).
     *
     * @param array<string, mixed> $printer
     * @param array<string, mixed> $form velden van de printer (ConnectionType, ResponseFile …)
     */
    public function handle(array $printer, array $form): string
    {
        $org = (int) $printer['organization_id'];
        $printerId = (int) $printer['id'];
        $type = (string) ($form['ConnectionType'] ?? 'GetRequest');
        if ($type === 'SetResponse') {
            $this->results($org, $printerId, (string) ($form['ResponseFile'] ?? ''));

            return '';
        }
        // GetRequest: de printer is bereikbaar. Een uitgeschakelde printer krijgt niets.
        $this->repo->markPrinter($org, $printerId, true, null);
        if (!(bool) $printer['is_active']) {
            return '';
        }
        $jobs = $this->db->transaction(function () use ($org, $printer, $printerId): array {
            $this->repo->releaseExpired($org, [$printerId]);
            $this->repo->failover($org, (int) $printer['location_id'], self::FAILOVER_AFTER);

            return $this->repo->claim($org, [$printerId], 0, 1, self::LEASE);
        });
        if ($jobs === []) {
            return '';
        }
        $job = $jobs[0];
        $bytes = (string) base64_decode((string) $job['content'], true);

        return '<?xml version="1.0" encoding="utf-8"?>' . "\n"
            . '<PrintRequestInfo Version="2.00"><ePOSPrint><Parameter><devid>local_printer</devid><timeout>10000</timeout>'
            . '<printjobid>' . (int) $job['id'] . '</printjobid></Parameter><PrintData>'
            . '<epos-print xmlns="http://www.epson-pos.com/schemas/2011/03/epos-print"><command>' . bin2hex($bytes) . '</command></epos-print>'
            . '</PrintData></ePOSPrint></PrintRequestInfo>';
    }

    /** SetResponse: per printjobid gelukt of niet. */
    private function results(int $org, int $printerId, string $xml): void
    {
        if ($xml === '' || strlen($xml) > 100000) {
            return;
        }
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_use_internal_errors($prev);
        if ($doc === false) {
            return;
        }
        foreach ($doc->xpath('//*[local-name()="ePOSPrint"]') ?: [] as $item) {
            $id = (int) ((string) ($item->xpath('.//*[local-name()="printjobid"]')[0] ?? ''));
            $response = $item->xpath('.//*[local-name()="response"]')[0] ?? null;
            if ($id <= 0 || $response === null) {
                continue;
            }
            $ok = strtolower((string) ($response['success'] ?? 'false')) === 'true';
            $code = (string) ($response['code'] ?? '');
            $this->finish($org, $printerId, $id, $ok, $ok ? null : 'Printer meldt: ' . ($code !== '' ? $code : 'fout'));
        }
    }

    private function finish(int $org, int $printerId, int $jobId, bool $ok, ?string $error): void
    {
        $this->db->transaction(function () use ($org, $printerId, $jobId, $ok, $error): void {
            $job = $this->repo->job($org, $jobId, true);
            if ($job === null || (int) $job['printer_id'] !== $printerId || $job['status'] !== 'claimed') {
                return; // al verwerkt, of niet van deze printer
            }
            $this->repo->markPrinter($org, $printerId, $ok, $error);
            if ($ok) {
                $this->repo->finish($org, $jobId, 'printed', null);

                return;
            }
            $status = (int) $job['attempts'] >= self::MAX_ATTEMPTS ? 'failed' : 'pending';
            $this->repo->finish($org, $jobId, $status, $error, min(60, 5 * (int) $job['attempts']));
        });
    }
}
