<?php

/** An answer: its status, headers (names in lower case) and body. json() reads the JSON. */

declare(strict_types=1);

namespace MetricSensei;

final class Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    /** The answer's JSON as PHP values (objects as arrays; null with no content; the text when it isn't JSON). */
    public function json(): mixed
    {
        return BaseClient::parse($this->body);
    }

    /** One header of the answer, or null. */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
