<?php

/**
 * What sends one HTTP request. CurlTransport is the default; tests pass a fake, and you may pass your own (for
 * example one built on a PSR-18 client). A transport must never follow redirects: one could carry the token to
 * another host.
 */

declare(strict_types=1);

namespace MetricSensei;

interface Transport
{
    /**
     * Send one request and return its answer. Throws TransportException when no answer came (no network, DNS, a
     * timeout); an error answer (4xx, 5xx) is an answer, not an exception.
     *
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string} header names in lower case
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array;
}
