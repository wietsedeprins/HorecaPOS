<?php

declare(strict_types=1);

namespace App\Services\Http;

/** Uitgaande HTTP-verzoeken (betaalaanbieder). In tests vervangen door een nep-transport. */
interface HttpTransport
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     * @throws TransportException bij een netwerkfout of time-out
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeoutSeconds = 8): array;
}
