<?php

/**
 * Signature Version 4, the way both APIs check it: service and region "metricsensei".
 *
 * The canonical request follows AWS's rules for services other than S3: the path is encoded once more (the APIs
 * accept it encoded once or twice), the query is decoded, re-encoded and sorted, and the payload hash is the real
 * body's SHA-256 (never UNSIGNED-PAYLOAD, which is refused). Besides host, x-amz-date and x-amz-content-sha256,
 * content-type, idempotency-key, metric-sensei-client and metric-sensei-version are signed when a request
 * carries them, so nobody on the way can change which client, version or idempotency key it names.
 */

declare(strict_types=1);

namespace MetricSensei;

final class SigV4
{
    /** The service name both APIs check. */
    public const SERVICE = 'metricsensei';
    /** The region in a signature's scope: always "metricsensei". */
    public const REGION = 'metricsensei';
    private const SIGNED_EXTRA = ['content-type', 'idempotency-key', 'metric-sensei-client', 'metric-sensei-version'];

    /** RFC 3986 encoding as SigV4 wants it: everything but A-Z a-z 0-9 - _ . ~ as %XX. */
    public static function encode(string $value, bool $keepSlash = false): string
    {
        $out = rawurlencode($value);
        return $keepSlash ? str_replace('%2F', '/', $out) : $out;
    }

    /** A query string in SigV4's canonical form: each name and value decoded, encoded again, sorted. */
    public static function canonicalQuery(string $query): string
    {
        $pairs = [];
        foreach (explode('&', $query) as $item) {
            if ($item === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $item, 2), 2, '');
            $pairs[] = [self::encode(urldecode($name)), self::encode(urldecode($value))];
        }
        usort($pairs, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return implode('&', array_map(static fn (array $p): string => $p[0] . '=' . $p[1], $pairs));
    }

    /**
     * $headers plus X-Amz-Date, X-Amz-Content-Sha256 and the Authorization header.
     *
     * @param array<string, string> $headers
     * @param float $now the time to sign at, in seconds
     * @return array<string, string>
     */
    public static function headers(
        string $method,
        string $url,
        array $headers,
        string $body,
        string $keyId,
        #[\SensitiveParameter] string $secret,
        string $region,
        float $now,
    ): array {
        $parts = parse_url($url);
        $amzDate = gmdate('Ymd\THis\Z', (int) floor($now));
        $day = substr($amzDate, 0, 8);
        $payload = hash('sha256', $body);
        $scheme = $parts['scheme'] ?? 'https';
        $host = strtolower($parts['host'] ?? '');
        if (isset($parts['port']) && !(($scheme === 'https' && $parts['port'] === 443) || ($scheme === 'http' && $parts['port'] === 80))) {
            $host .= ':' . $parts['port'];
        }
        $out = [];
        foreach ($headers as $name => $value) {
            if (!\in_array(strtolower((string) $name), ['authorization', 'x-amz-date', 'x-amz-content-sha256'], true)) {
                $out[(string) $name] = $value;
            }
        }
        $out['X-Amz-Date'] = $amzDate;
        $out['X-Amz-Content-Sha256'] = $payload;
        $signed = ['host' => $host, 'x-amz-date' => $amzDate, 'x-amz-content-sha256' => $payload];
        foreach ($out as $name => $value) {
            $lower = strtolower($name);
            if (\in_array($lower, self::SIGNED_EXTRA, true)) {
                $signed[$lower] = trim((string) preg_replace('/\s+/', ' ', $value));
            }
        }
        ksort($signed, SORT_STRING);
        $canonicalHeaders = '';
        foreach ($signed as $name => $value) {
            $canonicalHeaders .= $name . ':' . $value . "\n";
        }
        $names = implode(';', array_keys($signed));
        $path = $parts['path'] ?? '';
        $canonical = implode("\n", [
            strtoupper($method),
            self::encode($path === '' ? '/' : $path, true),
            self::canonicalQuery($parts['query'] ?? ''),
            $canonicalHeaders,
            $names,
            $payload,
        ]);
        $scope = $day . '/' . $region . '/' . self::SERVICE . '/aws4_request';
        $toSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonical)]);
        $key = 'AWS4' . $secret;
        foreach ([$day, $region, self::SERVICE, 'aws4_request'] as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }
        $out['Authorization'] = sprintf(
            'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
            $keyId,
            $scope,
            $names,
            hash_hmac('sha256', $toSign, $key),
        );
        return $out;
    }
}
