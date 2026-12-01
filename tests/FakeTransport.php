<?php

/** A fake transport for the tests: answers from a queue of prepared answers (200 {} once it is empty). */

declare(strict_types=1);

use MetricSensei\Transport;
use MetricSensei\TransportException;

final class FakeTransport implements Transport
{
    /** @var list<array{method: string, url: string, path: string, query: array<string, string>, headers: array<string, string>, body: ?string}> */
    public array $sent = [];
    /** @var list<array{status: int, body: mixed, headers: array<string, string>}|null> null means no answer */
    private array $queue = [];
    /** @var list<float> */
    public array $waits = [];
    /** @var (callable(): void)|null */
    public $onWait = null;

    /** Queue one answer. */
    public function reply(int $status, mixed $body, array $headers = []): void
    {
        $this->queue[] = ['status' => $status, 'body' => $body, 'headers' => $headers];
    }

    /** Queue a request that gets no answer. */
    public function fail(): void
    {
        $this->queue[] = null;
    }

    /** {@inheritDoc} */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        $parts = parse_url($url);
        $query = [];
        foreach (explode('&', $parts['query'] ?? '') as $item) {
            if ($item !== '') {
                [$name, $value] = array_pad(explode('=', $item, 2), 2, '');
                $query[rawurldecode($name)] = rawurldecode($value);
            }
        }
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower($name)] = $value;
        }
        $this->sent[] = [
            'method' => $method,
            'url' => $url,
            'path' => $parts['scheme'] . '://' . $parts['host'] . ($parts['path'] ?? ''),
            'query' => $query,
            'headers' => $lower,
            'body' => $body,
        ];
        $next = $this->queue === [] ? ['status' => 200, 'body' => new stdClass(), 'headers' => []] : array_shift($this->queue);
        if ($next === null) {
            throw new TransportException('connection reset');
        }
        $payload = $next['body'] === null || $next['status'] === 204 ? '' : json_encode($next['body']);
        return ['status' => $next['status'], 'headers' => $next['headers'], 'body' => $payload];
    }

    /** Record a wait instead of waiting. */
    public function sleep(float $seconds): void
    {
        $this->waits[] = $seconds;
        if ($this->onWait !== null) {
            ($this->onWait)();
        }
    }

    /**
     * Client options on this fake.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function options(array $options): array
    {
        return $options + ['transport' => $this, 'sleep' => fn (float $s) => $this->sleep($s)];
    }
}
