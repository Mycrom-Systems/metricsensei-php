<?php

/** The default Transport, on PHP's curl extension. It never follows redirects and speaks only http(s). */

declare(strict_types=1);

namespace MetricSensei;

final class CurlTransport implements Transport
{
    /** {@inheritDoc} */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new TransportException('Could not start a request.');
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $lines[] = 'Expect:'; // no "100 continue" round trip before a body
        $answerHeaders = [];
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) (min($timeout, 10.0) * 1000),
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$answerHeaders): int {
                $parts = explode(':', $line, 2);
                if (\count($parts) === 2) {
                    $answerHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return \strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $read = curl_exec($handle);
        if ($read === false) {
            $error = curl_error($handle);
            curl_close($handle);
            throw new TransportException($error !== '' ? $error : 'No answer.');
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        return ['status' => $status, 'headers' => $answerHeaders, 'body' => (string) $read];
    }
}
