<?php

/**
 * An error answer. Both APIs answer every failure with one object,
 * {"error": {code, message, request_id, field, retryable, provider_status}}; its fields are here, and kind()
 * names the class (bad_request, authentication, payment_required, permission_denied, not_found, conflict,
 * rate_limit, server, other).
 *
 * Codes worth knowing: 401 unauthorized (renewed once by itself), invalid_client (a key ID and secret that don't
 * match), key_suspended, key_expired, key_retired, bad_signature; 403 ip_not_allowed, signature_required.
 */

declare(strict_types=1);

namespace MetricSensei;

class ApiError extends \RuntimeException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?string $requestId = null,
        public readonly ?string $field = null,
        public readonly bool $retryable = false,
        public readonly ?int $providerStatus = null,
        public readonly mixed $body = null,
        public readonly array $headers = [],
    ) {
        parent::__construct(sprintf('%s (%d): %s', $errorCode, $status, $message), $status);
        $this->plainMessage = $message;
    }

    /** The API's own message, without the code and status. */
    public readonly string $plainMessage;

    /** Reads an error answer (both APIs' error object, or OAuth's own shape from the token address). */
    public static function from(int $status, mixed $body, array $headers): self
    {
        $found = [];
        if (\is_array($body)) {
            if (\is_string($body['error'] ?? null)) {
                $found = ['code' => $body['error'], 'message' => $body['error_description'] ?? null];
            } elseif (\is_array($body['error'] ?? null)) {
                $found = $body['error'];
            }
        }
        $text = static fn (mixed $v): ?string => \is_string($v) && $v !== '' ? $v : null;
        return new self(
            $status,
            $text($found['code'] ?? null) ?? 'http_error',
            $text($found['message'] ?? null) ?? sprintf('The API answered HTTP %d.', $status),
            $text($found['request_id'] ?? null) ?? ($headers['metric-sensei-request-id'] ?? null),
            $text($found['field'] ?? null),
            ($found['retryable'] ?? false) === true,
            is_numeric($found['provider_status'] ?? null) ? (int) $found['provider_status'] : null,
            $body,
            $headers,
        );
    }

    /** The class of error, from its status. */
    public function kind(): string
    {
        return match (true) {
            $this->status === 400 => 'bad_request',
            $this->status === 401 => 'authentication',
            $this->status === 402 => 'payment_required',
            $this->status === 403 => 'permission_denied',
            $this->status === 404 => 'not_found',
            $this->status === 409 => 'conflict',
            $this->status === 429 => 'rate_limit',
            $this->status >= 500 => 'server',
            default => 'other',
        };
    }

    /** The wait in seconds the Retry-After header asks for, or null without one. */
    public function retryAfter(): ?float
    {
        $asked = $this->headers['retry-after'] ?? null;
        return is_numeric($asked) ? (float) $asked : null;
    }
}
