<?php

/**
 * A key ID and its secret, with the short-lived token they were last swapped for.
 *
 * - Short-lived tokens (the default): the secret is swapped at POST /oauth/token (OAuth 2.0 client credentials)
 *   for a token lasting 15 to 60 minutes, kept in memory, renewed about a minute before it runs out and once more
 *   if the API says it is no longer valid (code "unauthorized"). The secret itself only ever goes to /oauth/token.
 * - Signed requests ($signRequests): every try of every request is signed with Signature Version 4 (service and
 *   region "metricsensei"), so no reusable token travels at all.
 *
 * One KeyCredentials can be shared by several clients (MetricSensei does): they then share one token, because a
 * token works on both APIs.
 */

declare(strict_types=1);

namespace MetricSensei;

final class KeyCredentials implements Credentials
{
    /** How many seconds before a token runs out it is renewed. */
    public const RENEW_BEFORE = 60;

    /**
     * The secret, kept inside a function so that var_export, print_r and var_dump can't show it (they show a
     * closure's variables as nothing).
     *
     * @var \Closure(): string
     */
    private \Closure $secret;
    /** The kept short-lived token, held the same way. @var (\Closure(): string)|null */
    private ?\Closure $token = null;
    private float $until = 0.0;
    /** @var callable(): float */
    private $clock;

    /**
     * @param string $keyId the key's public ID (msk_u_... user key, msk_s_... server key)
     * @param string $secret the key's secret (mss_...), shown once when the key was made
     * @param bool $signRequests sign every request instead of using short-lived tokens (a key made before signing
     *     existed must be rotated once first)
     * @param string $region the region in signatures' scope: leave it as "metricsensei"
     * @param (callable(): float)|null $clock the time now in seconds (tests pass a fake)
     */
    public function __construct(
        public readonly string $keyId,
        #[\SensitiveParameter] string $secret,
        public readonly bool $signRequests = false,
        public readonly string $region = SigV4::REGION,
        ?callable $clock = null,
        public readonly int $renewBefore = self::RENEW_BEFORE,
    ) {
        if ($keyId === '' || $secret === '') {
            throw new \InvalidArgumentException('Both a key ID and its secret are required.');
        }
        $this->secret = static fn (): string => $secret;
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /** The time now, in seconds. */
    public function now(): float
    {
        return (float) ($this->clock)();
    }

    /** The kept token while it has more than renewBefore seconds left, else null (time to renew). */
    public function current(): ?string
    {
        if ($this->token !== null && $this->now() < $this->until - $this->renewBefore) {
            return ($this->token)();
        }
        return null;
    }

    /** Drop the kept token, only if it is still $token (a newer one is kept). */
    public function forget(?string $token): void
    {
        if ($token === null || ($this->token !== null && $token === ($this->token)())) {
            $this->token = null;
            $this->until = 0.0;
        }
    }

    /**
     * Keep the token from an exchange's answer and return it.
     *
     * @param mixed $answer the parsed answer of POST /oauth/token
     */
    public function remember(mixed $answer): string
    {
        $token = \is_array($answer) ? ($answer['access_token'] ?? null) : null;
        if (!\is_string($token) || $token === '') {
            throw new \UnexpectedValueException('The token answer has no access_token.');
        }
        $lasts = \is_array($answer) && is_numeric($answer['expires_in'] ?? null) ? (float) $answer['expires_in'] : 0.0;
        if ($lasts <= 0) {
            $lasts = 900.0; // a missing lifetime is read as the shortest the APIs give (15 minutes)
        }
        $this->token = static fn (): string => $token;
        $this->until = $this->now() + $lasts;
        return $token;
    }

    /**
     * The POST /oauth/token request that swaps the secret for a token, on $baseUrl's host. The key ID and secret
     * go by HTTP Basic, each form-encoded first (RFC 6749 2.3.1).
     *
     * @return array{0: string, 1: array<string, string>, 2: string} address, headers, body
     */
    public function exchangeRequest(string $baseUrl, string $userAgent): array
    {
        $parts = parse_url($baseUrl);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $basic = urlencode($this->keyId) . ':' . urlencode(($this->secret)());
        return [
            $origin . '/oauth/token',
            [
                'Authorization' => 'Basic ' . base64_encode($basic),
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Accept' => 'application/json',
                'User-Agent' => $userAgent,
            ],
            'grant_type=client_credentials',
        ];
    }

    /**
     * $headers plus the Signature Version 4 headers for this one try ($url holds the whole query string).
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public function sign(string $method, string $url, array $headers, string $body): array
    {
        return SigV4::headers($method, $url, $headers, $body, $this->keyId, ($this->secret)(), $this->region, $this->now());
    }

    /** Never shows the secret or the token. */
    public function __toString(): string
    {
        return sprintf('KeyCredentials(key_id=%s, sign_requests=%s)', $this->keyId, $this->signRequests ? 'true' : 'false');
    }

    /** var_dump and print_r show no secret or token either. @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['keyId' => $this->keyId, 'signRequests' => $this->signRequests, 'region' => $this->region];
    }

    /** A key is never serialized: that would write the secret out. */
    public function __serialize(): array
    {
        throw new \LogicException('KeyCredentials are never serialized (they hold a secret).');
    }
}
