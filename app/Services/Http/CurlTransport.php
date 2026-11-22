<?php

declare(strict_types=1);

namespace App\Services\Http;

/**
 * HTTP via de curl-extensie, of via PHP-streams als curl ontbreekt. Korte time-outs: de hosting
 * heeft maar 4 PHP-processen, een hangend verzoek mag er geen lang bezet houden.
 */
final class CurlTransport implements HttpTransport
{
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeoutSeconds = 8): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSeconds),
                CURLOPT_TIMEOUT => $timeoutSeconds,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            ]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
            $response = curl_exec($ch);
            if ($response === false) {
                $error = curl_error($ch);
                throw new TransportException('Geen verbinding met de betaalaanbieder (' . $error . ').');
            }

            return ['status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => (string) $response];
        }

        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $lines),
            'content' => $body ?? '',
            'timeout' => $timeoutSeconds,
            'ignore_errors' => true,
            'follow_location' => 0,
        ]]);
        $response = @file_get_contents($url, false, $context);
        if ($response === false) {
            throw new TransportException('Geen verbinding met de betaalaanbieder.');
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }

        return ['status' => $status, 'body' => $response];
    }
}
