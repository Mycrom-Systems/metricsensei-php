<?php

/**
 * The HTTP side both clients share: sign-in headers, version pinning, errors, retries, paging and job polling.
 * AdminClient and GatewayClient (generated from the APIs' contracts) are thin: each method names its address and
 * arguments and hands them to call() here.
 *
 * Options (all optional; an array with these keys):
 * - keyId + secret: an API key. The secret is swapped for a short-lived token that renews itself.
 * - signRequests: sign every request with the key instead (Signature Version 4).
 * - token: a fixed token, or a Closure returning a fresh one for each request.
 * - credentials: a Credentials object shared with other clients (they then share one short-lived token).
 * - client: the client whose data you want (gateway only; may be left out with a key limited to one client).
 * - baseUrl: the API's address, if not production. version: the API version to pin (default: the one this SDK
 *   was made for; "latest" follows the latest). maxRetries (default 2), timeout (seconds, default 30),
 *   transport (a Transport), userAgent (added to the User-Agent header), sleep (a callable(float) for tests).
 * With no sign-in given, METRICSENSEI_KEY_ID and METRICSENSEI_SECRET (or METRICSENSEI_TOKEN) are read from the
 * environment.
 */

declare(strict_types=1);

namespace MetricSensei;

abstract class BaseClient
{
    public const VERSION_HEADER = 'Metric-Sensei-Version';
    public const CLIENT_HEADER = 'Metric-Sensei-Client';
    public const IDEMPOTENCY_HEADER = 'Idempotency-Key';
    /** The version of this package. */
    public const SDK_VERSION = '2026.1205.18';
    /** The longest single wait between tries, in seconds, whatever Retry-After says. */
    private const MAX_RETRY_WAIT = 60.0;
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

    /** The API's address. */
    public readonly string $baseUrl;
    /** The pinned API version (null means the latest). */
    public readonly ?string $version;
    /** How this client signs in (never shows a secret or a token). */
    public readonly Credentials $credentials;
    /** The client whose data the gateway reads. */
    public ?string $client;

    private int $maxRetries;
    private float $timeout;
    private Transport $transport;
    private ?string $userAgent;
    /** @var callable(float): void */
    private $sleep;

    /** This API's production address. */
    abstract protected static function defaultBaseUrl(): string;

    /** The API version this SDK was made for. */
    abstract protected static function defaultVersion(): string;

    /** Whether this API reads the Metric-Sensei-Client header. */
    abstract protected static function sendsClient(): bool;

    /**
     * @param array<string, mixed> $options see the class's description
     */
    public function __construct(array $options = [])
    {
        $this->credentials = self::credentialsFrom($options);
        $base = rtrim((string) ($options['baseUrl'] ?? ''), '/');
        $this->baseUrl = $base !== '' ? $base : static::defaultBaseUrl();
        self::httpsOnly($this->baseUrl);
        $version = $options['version'] ?? null;
        $this->version = match ($version) {
            null, '' => static::defaultVersion(),
            'latest' => null,
            default => (string) $version,
        };
        $this->client = isset($options['client']) ? (string) $options['client'] : null;
        $this->maxRetries = max(0, (int) ($options['maxRetries'] ?? 2));
        $this->timeout = (float) ($options['timeout'] ?? 30.0);
        $this->transport = $options['transport'] ?? new CurlTransport();
        $this->userAgent = isset($options['userAgent']) ? (string) $options['userAgent'] : null;
        $this->sleep = $options['sleep'] ?? static function (float $seconds): void {
            usleep((int) ($seconds * 1_000_000));
        };
    }

    /**
     * The sign-in a client was given: credentials, else a key ID and secret, else a token, else the environment.
     *
     * @param array<string, mixed> $options
     */
    public static function credentialsFrom(array $options): Credentials
    {
        if (($options['credentials'] ?? null) instanceof Credentials) {
            return $options['credentials'];
        }
        $sign = (bool) ($options['signRequests'] ?? false);
        $region = (string) ($options['region'] ?? SigV4::REGION);
        if (($options['keyId'] ?? '') !== '' || ($options['secret'] ?? '') !== '') {
            return new KeyCredentials((string) ($options['keyId'] ?? ''), (string) ($options['secret'] ?? ''), $sign, $region);
        }
        $token = $options['token'] ?? null;
        if ($token instanceof \Closure || (\is_string($token) && $token !== '')) {
            return new BearerAuth($token);
        }
        $envKey = getenv('METRICSENSEI_KEY_ID');
        $envSecret = getenv('METRICSENSEI_SECRET');
        if (\is_string($envKey) && $envKey !== '' && \is_string($envSecret) && $envSecret !== '') {
            return new KeyCredentials($envKey, $envSecret, $sign, $region);
        }
        $envToken = getenv('METRICSENSEI_TOKEN');
        if (\is_string($envToken) && $envToken !== '') {
            return new BearerAuth($envToken);
        }
        throw new \InvalidArgumentException('Sign in with keyId and secret (or a token): none was given.');
    }

    /** Refuse a plain http address (other than this computer), which would send the token unencrypted. */
    private static function httpsOnly(string $url): void
    {
        $parts = parse_url($url);
        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        if ($host !== '' && ($scheme === 'https' || ($scheme === 'http' && \in_array($host, self::LOCAL_HOSTS, true)))) {
            return;
        }
        throw new \InvalidArgumentException(sprintf('The API address must start with https:// (got %s).', $url));
    }

    /** The User-Agent header: this package and its version, then yours. */
    protected function agent(): string
    {
        return 'metricsensei-php/' . self::SDK_VERSION . ($this->userAgent !== null ? ' ' . $this->userAgent : '');
    }

    /** @return array<string, string> the headers every call carries apart from the sign-in */
    protected function baseHeaders(): array
    {
        $headers = ['Accept' => 'application/json', 'User-Agent' => $this->agent()];
        if ($this->version !== null) {
            $headers[self::VERSION_HEADER] = $this->version;
        }
        if (static::sendsClient() && $this->client !== null && $this->client !== '') {
            $headers[self::CLIENT_HEADER] = $this->client;
        }
        return $headers;
    }

    /**
     * Run one operation and return its answer. A create or a send gets an Idempotency-Key (yours in
     * $options['idempotencyKey'], or a new one), the same for every try, so a retry is never done twice.
     *
     * @param array{method: string, path: string, pathParams?: list<string>, query?: list<string>,
     *     headers?: list<string>, body?: list<string>, wholeBody?: bool, extraBody?: bool, takesKey?: bool} $spec
     * @param array<string, mixed> $params the operation's arguments, keyed by the contract's own names ("body"
     *     holds a body that isn't a plain object, "extraBody" further free fields of one that is; null is left out)
     * @param array{idempotencyKey?: string} $options
     */
    public function call(array $spec, array $params = [], array $options = []): Response
    {
        $path = $spec['path'];
        foreach ($spec['pathParams'] ?? [] as $name) {
            $value = $params[$name] ?? null;
            if ($value === null || $value === '') {
                throw new \InvalidArgumentException($name . ' is required.');
            }
            $path = str_replace('{' . $name . '}', rawurlencode(self::text($value)), $path);
        }
        $pairs = [];
        foreach ($spec['query'] ?? [] as $name) {
            self::addQuery($pairs, $name, $params[$name] ?? null);
        }
        $headers = $this->baseHeaders();
        foreach ($spec['headers'] ?? [] as $name) {
            if (isset($params[$name])) {
                $headers[$name] = self::text($params[$name]);
            }
        }
        $body = null;
        if ($spec['wholeBody'] ?? false) {
            if (\array_key_exists('body', $params) && $params['body'] !== null) {
                $body = self::encodeJson($params['body']);
            }
        } elseif (($spec['body'] ?? []) !== [] || ($spec['extraBody'] ?? false)) {
            $payload = [];
            if (($spec['extraBody'] ?? false) && \is_array($params['extraBody'] ?? null)) {
                $payload = $params['extraBody'];
            }
            foreach ($spec['body'] ?? [] as $name) {
                if (\array_key_exists($name, $params) && $params[$name] !== null) {
                    $payload[$name] = $params[$name];
                }
            }
            $body = self::encodeJson($payload === [] ? new \stdClass() : $payload);
        }
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        if ($spec['takesKey'] ?? false) {
            $headers[self::IDEMPOTENCY_HEADER] = $options['idempotencyKey'] ?? self::uuid();
        }
        // The query is written exactly as the signature reads it (%20, never +), so a signed request is sent byte
        // for byte as signed.
        $url = $this->baseUrl . $path;
        if ($pairs !== []) {
            $url .= '?' . implode('&', array_map(static fn (array $p): string => SigV4::encode($p[0]) . '=' . SigV4::encode($p[1]), $pairs));
        }
        return $this->send($spec['method'], $url, $headers, $body);
    }

    /**
     * Send a request, trying again after retryable errors: an answer whose error says retryable, a 429, a 502,
     * 503 or 504, and a request that got no answer. The wait is Retry-After when given, else it doubles from half
     * a second.
     *
     * @param array<string, string> $headers
     */
    protected function send(string $method, string $url, array $headers, ?string $body): Response
    {
        $renewed = false;
        $safe = self::guarded($method, $headers);
        for ($attempt = 0; ; $attempt++) {
            [$token, $sent] = $this->signedIn($method, $url, $headers, $body);
            try {
                $answer = $this->transport->send($method, $url, $sent, $body, $this->timeout);
            } catch (TransportException $e) {
                if ($attempt >= $this->maxRetries || !$safe) {
                    throw new ConnectionError('No answer: ' . $e->getMessage(), 0, $e);
                }
                ($this->sleep)(self::backoff($attempt));
                continue;
            }
            if ($answer['status'] >= 200 && $answer['status'] < 300) {
                return new Response($answer['status'], $answer['headers'], $answer['body']);
            }
            $error = ApiError::from($answer['status'], self::parse($answer['body']), $answer['headers']);
            if (!$renewed && $this->again($error, $token)) {
                $renewed = true;
                $attempt--; // signing in again is not one of the retries
                continue;
            }
            if ($attempt >= $this->maxRetries || !self::retryable($error) || (!$safe && $error->status !== 429)) {
                throw $error;
            }
            ($this->sleep)(self::waitFor($error, $attempt));
        }
    }

    /**
     * Whether sending a request twice is safe: anything but a PATCH, or a PATCH carrying an Idempotency-Key. A
     * PATCH may add to what is there, so without a key one that may have run is never sent again; only one a 429
     * turned away (nothing was done) is.
     *
     * @param array<string, string> $headers
     */
    private static function guarded(string $method, array $headers): bool
    {
        if (strtoupper($method) !== 'PATCH') {
            return true;
        }
        foreach (array_keys($headers) as $name) {
            if (strtolower((string) $name) === 'idempotency-key') {
                return true;
            }
        }
        return false;
    }

    /** Whether an error is worth another try. */
    private static function retryable(ApiError $e): bool
    {
        return $e->retryable || \in_array($e->status, [429, 502, 503, 504], true);
    }

    /** The wait before the next try after $e. */
    private static function waitFor(ApiError $e, int $attempt): float
    {
        $asked = $e->retryAfter();
        return $asked !== null ? max(0.0, min($asked, self::MAX_RETRY_WAIT)) : self::backoff($attempt);
    }

    /**
     * One try's headers with its sign-in, and the token used (so a refusal forgets it).
     *
     * @param array<string, string> $headers
     * @return array{0: ?string, 1: array<string, string>}
     */
    private function signedIn(string $method, string $url, array $headers, ?string $body): array
    {
        $auth = $this->credentials;
        if ($auth instanceof KeyCredentials) {
            if ($auth->signRequests) {
                return [null, $auth->sign($method, $url, $headers, $body ?? '')];
            }
            $token = $auth->current() ?? $auth->remember($this->exchange($auth));
            return [$token, $headers + ['Authorization' => 'Bearer ' . $token]];
        }
        if ($auth instanceof BearerAuth) {
            $token = $auth->token();
            return [$token, $headers + ['Authorization' => 'Bearer ' . $token]];
        }
        throw new \LogicException('Unknown credentials.');
    }

    /** True when the sign-in, not the request, was the trouble and one more try signed in afresh can work. */
    private function again(ApiError $e, ?string $token): bool
    {
        $auth = $this->credentials;
        if (!$auth instanceof KeyCredentials) {
            return false;
        }
        if ($auth->signRequests) {
            return $e->errorCode === 'replayed_request';
        }
        if ($e->errorCode !== 'unauthorized') {
            return false;
        }
        $auth->forget($token);
        return true;
    }

    /**
     * Swap the secret for a short-lived token: the answer of POST /oauth/token (tried again after no answer, a
     * 429 or a 5xx; a refused secret is an error at once).
     */
    private function exchange(KeyCredentials $auth): mixed
    {
        [$url, $headers, $body] = $auth->exchangeRequest($this->baseUrl, $this->agent());
        for ($attempt = 0; ; $attempt++) {
            try {
                $answer = $this->transport->send('POST', $url, $headers, $body, $this->timeout);
            } catch (TransportException $e) {
                if ($attempt >= $this->maxRetries) {
                    throw new ConnectionError('No answer: ' . $e->getMessage(), 0, $e);
                }
                ($this->sleep)(self::backoff($attempt));
                continue;
            }
            if ($answer['status'] >= 200 && $answer['status'] < 300) {
                return self::parse($answer['body']);
            }
            $error = ApiError::from($answer['status'], self::parse($answer['body']), $answer['headers']);
            if ($attempt >= $this->maxRetries || !self::retryable($error)) {
                throw $error;
            }
            ($this->sleep)(self::waitFor($error, $attempt));
        }
    }

    /**
     * GET an address the API gave us (a job's status_url), which must be on this API's host: the token is never
     * sent anywhere else.
     */
    public function getUrl(string $url): Response
    {
        $base = parse_url($this->baseUrl);
        $origin = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
        $target = str_starts_with($url, '/') && !str_starts_with($url, '//') ? $origin . $url : $url;
        $parts = parse_url($target);
        if (($parts['scheme'] ?? '') !== $base['scheme'] || ($parts['host'] ?? '') !== $base['host']
            || ($parts['port'] ?? null) !== ($base['port'] ?? null)) {
            throw new \InvalidArgumentException(sprintf('%s is not on %s; refusing to send the token there.', $url, $origin));
        }
        return $this->send('GET', $target, $this->baseHeaders(), null);
    }

    /**
     * Walk every item of a list, fetching page after page (cursor in, next_cursor out).
     *
     * @param callable(array<string, mixed>): Response $page one page's call
     * @param string|null $key the answer's field that holds the items; null means the one field that is a list
     * @param array<string, mixed> $params
     * @return \Generator<int, mixed>
     */
    public function paginate(callable $page, ?string $key, array $params = []): \Generator
    {
        while (true) {
            $found = $page($params)->json();
            if (!\is_array($found)) {
                return;
            }
            $field = $key ?? self::listField($found);
            foreach ($found[$field] ?? [] as $item) {
                yield $item;
            }
            $next = $found['next_cursor'] ?? null;
            if (!\is_string($next) || $next === '' || ($found['has_more'] ?? true) === false) {
                return;
            }
            $params['cursor'] = $next;
        }
    }

    /**
     * Wait for background work to finish and return its job object. Operations that start work which carries on
     * after the answer answer {job: {id, status, status_url, result_url}}; pass that answer. status_url is read
     * every $pollInterval seconds until the status is done or failed.
     *
     * @return array<string, mixed>
     */
    public function waitForJob(Response|array $answer, float $timeout = 600.0, float $pollInterval = 2.0, bool $keepFailed = false): array
    {
        $top = $answer instanceof Response ? $answer->json() : $answer;
        $job = \is_array($top) && \is_array($top['job'] ?? null) ? $top['job'] : $top;
        if (!\is_array($job) || !\is_string($job['status_url'] ?? null)) {
            throw new \InvalidArgumentException('This answer has no job (no status_url).');
        }
        $waited = 0.0;
        while (!\in_array($job['status'] ?? null, ['done', 'failed'], true)) {
            if ($waited >= $timeout) {
                throw new JobTimeoutError($job);
            }
            ($this->sleep)($pollInterval);
            $waited += $pollInterval;
            $latest = $this->getUrl($job['status_url'])->json();
            if (!\is_array($latest) || !\is_array($latest['job'] ?? null)) {
                $job['status'] = 'done'; // no work running any more: nothing left to wait for
                break;
            }
            $job = array_merge($job, $latest['job']);
        }
        if (($job['status'] ?? null) === 'failed' && !$keepFailed) {
            throw new JobFailedError($job);
        }
        return $job;
    }

    /**
     * Read the result of finished background work: what its result_url answers.
     *
     * @param array<string, mixed> $job
     */
    public function jobResult(array $job): Response
    {
        if (!\is_string($job['result_url'] ?? null)) {
            throw new \InvalidArgumentException('This job has no result_url.');
        }
        return $this->getUrl($job['result_url']);
    }

    /**
     * Add one query argument: null dropped, true/false as text, a list comma-joined, a map spread as further
     * arguments (sorted by name).
     *
     * @param list<array{0: string, 1: string}> $pairs
     */
    private static function addQuery(array &$pairs, string $name, mixed $value): void
    {
        if ($value === null) {
            return;
        }
        if (\is_array($value) && array_is_list($value)) {
            $pairs[] = [$name, implode(',', array_map([self::class, 'text'], $value))];
            return;
        }
        if (\is_array($value)) {
            ksort($value, SORT_STRING);
            foreach ($value as $key => $item) {
                self::addQuery($pairs, (string) $key, $item);
            }
            return;
        }
        $pairs[] = [$name, self::text($value)];
    }

    /** A value as the APIs read it in an address: numbers without exponents, true/false. */
    public static function text(mixed $value): string
    {
        if (\is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (\is_float($value)) {
            if ($value == floor($value) && abs($value) < 1e15) {
                return (string) (int) $value;
            }
            return rtrim(rtrim(number_format($value, 15, '.', ''), '0'), '.');
        }
        return (string) $value;
    }

    /** JSON as the APIs read it: slashes and non-ASCII text left as they are. */
    public static function encodeJson(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /** An answer's body: parsed JSON (objects as arrays), null when empty, the text itself when it isn't JSON. */
    public static function parse(string $body): mixed
    {
        if ($body === '') {
            return null;
        }
        try {
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $body;
        }
    }

    /** The wait before the next try: 0.5 s, 1 s, 2 s ... with a little spread. */
    private static function backoff(int $attempt): float
    {
        return min(self::MAX_RETRY_WAIT, 0.5 * (2 ** $attempt)) * (1 + mt_rand() / mt_getrandmax() / 4);
    }

    /**
     * The one field of a page that is a list.
     *
     * @param array<string, mixed> $page
     */
    private static function listField(array $page): string
    {
        $lists = array_keys(array_filter($page, static fn (mixed $v): bool => \is_array($v) && array_is_list($v)));
        if (\count($lists) !== 1) {
            sort($lists);
            throw new \UnexpectedValueException("Can't tell which field holds the items (lists: " . implode(', ', $lists) . '); page through it yourself.');
        }
        return (string) $lists[0];
    }

    /** A random version 4 UUID. */
    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = \chr(\ord($b[6]) & 0x0f | 0x40);
        $b[8] = \chr(\ord($b[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
