<?php

/**
 * A fixed token (a short-lived msst_ token or an OAuth access token you got yourself), or a function that
 * returns a fresh one for each request. Sent as Authorization: Bearer.
 */

declare(strict_types=1);

namespace MetricSensei;

final class BearerAuth implements Credentials
{
    /** @var (callable(): string)|null */
    private $source;

    /**
     * @param string|\Closure(): string $token the token, or a function returning the one to send now
     */
    public function __construct(private string|\Closure $token)
    {
        if ($token instanceof \Closure) {
            $this->source = $token;
        }
    }

    /** The token to send now. */
    public function token(): string
    {
        return $this->source !== null ? (string) ($this->source)() : (string) $this->token;
    }

    /** Never shows the token. */
    public function __toString(): string
    {
        return 'BearerAuth(...)';
    }

    /** var_dump and print_r show no token either. @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['token' => '...'];
    }
}
