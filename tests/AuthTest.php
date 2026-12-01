<?php

/** Signing in with a key ID and secret: short-lived tokens that renew themselves, and signed requests. */

declare(strict_types=1);

use MetricSensei\AdminClient;
use MetricSensei\ApiError;
use MetricSensei\GatewayClient;
use MetricSensei\KeyCredentials;
use MetricSensei\MetricSensei;
use MetricSensei\SigV4;

/** A time the test moves by hand. */
final class Clock
{
    public function __construct(public float $now)
    {
    }
}

/** The shared signature cases (made with botocore). @return array<string, mixed> */
function sig_cases(): array
{
    return json_decode((string) file_get_contents(__DIR__ . '/sigv4_cases.json'), true);
}

function make_keys(Clock $clock, bool $sign = false): KeyCredentials
{
    return new KeyCredentials('msk_u_0123456789abcdef', 's3cret/with+chars=', $sign, SigV4::REGION, fn (): float => $clock->now);
}

/** @return array<string, mixed> */
function token_answer(string $token, int $lasts): array
{
    return ['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => $lasts];
}

/** @return array<string, mixed> */
function error_answer(string $code): array
{
    return ['error' => ['code' => $code, 'message' => $code . ' happened', 'request_id' => 'r']];
}

/** @param array<string, mixed> $options */
function admin_on(FakeTransport $fake, array $options): AdminClient
{
    return new AdminClient($fake->options($options));
}

/** The error a call throws (fails the test when it throws none). */
function caught(callable $call): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e;
    }
    throw new RuntimeException('nothing was thrown');
}

function is_exchange(array $sent): bool
{
    return str_ends_with($sent['path'], '/oauth/token');
}

function test_signatures_match_the_shared_cases(): void
{
    $cases = sig_cases();
    foreach ($cases['cases'] as $case) {
        $out = SigV4::headers($case['method'], $case['url'], $case['headers'], $case['body'], $cases['key_id'], $cases['secret'], $case['region'], (float) $cases['now']);
        check($out['Authorization'] === $case['authorization'], $case['name'] . ': ' . $out['Authorization']);
        check($out['X-Amz-Date'] === $case['x_amz_date'] && $out['X-Amz-Content-Sha256'] === $case['content_sha256'], $case['name']);
    }
}

function test_the_secret_is_swapped_for_a_token_once_and_kept(): void
{
    $fake = new FakeTransport();
    $fake->reply(200, token_answer('msst_one', 1800));
    $client = admin_on($fake, ['credentials' => make_keys(new Clock(1_000_000))]);
    $client->listClients();
    $client->listClients();
    check(count($fake->sent) === 3, 'sent ' . count($fake->sent));
    $exchange = $fake->sent[0];
    check($exchange['method'] === 'POST' && is_exchange($exchange) && $exchange['body'] === 'grant_type=client_credentials');
    [$user, $password] = explode(':', base64_decode(explode(' ', $exchange['headers']['authorization'])[1]), 2);
    check(urldecode($user) === 'msk_u_0123456789abcdef' && urldecode($password) === 's3cret/with+chars=', 'basic');
    foreach (array_slice($fake->sent, 1) as $sent) {
        check($sent['headers']['authorization'] === 'Bearer msst_one');
        check(!str_contains(json_encode($sent), 's3cret'), 'the secret travelled');
    }
}

function test_a_token_is_renewed_a_minute_before_it_runs_out(): void
{
    $clock = new Clock(1_000_000);
    $fake = new FakeTransport();
    $fake->reply(200, token_answer('msst_one', 900));
    $client = admin_on($fake, ['credentials' => make_keys($clock)]);
    $client->listClients();
    $clock->now += 839;
    $client->listClients();
    $clock->now += 2;
    $fake->reply(200, token_answer('msst_two', 1800));
    $client->listClients();
    $used = array_map(fn ($s) => $s['headers']['authorization'], array_values(array_filter($fake->sent, fn ($s) => !is_exchange($s))));
    check($used === ['Bearer msst_one', 'Bearer msst_one', 'Bearer msst_two'], implode(',', $used));
}

function test_an_unknown_token_is_renewed_once_and_the_call_tried_again(): void
{
    $fake = new FakeTransport();
    $fake->reply(200, token_answer('msst_one', 1800));
    $fake->reply(401, error_answer('unauthorized'));
    $fake->reply(200, token_answer('msst_two', 1800));
    $fake->reply(200, ['clients' => []]);
    $answer = admin_on($fake, ['credentials' => make_keys(new Clock(1_000_000))])->listClients();
    check($answer->body === '{"clients":[]}' && count($fake->sent) === 4);
    check($fake->sent[3]['headers']['authorization'] === 'Bearer msst_two');
}

function test_only_one_renewal_per_call(): void
{
    $fake = new FakeTransport();
    $fake->reply(200, token_answer('msst_one', 1800));
    $fake->reply(401, error_answer('unauthorized'));
    $fake->reply(200, token_answer('msst_two', 1800));
    $fake->reply(401, error_answer('unauthorized'));
    $error = caught(fn () => admin_on($fake, ['credentials' => make_keys(new Clock(1_000_000))])->listClients());
    check($error instanceof ApiError && $error->errorCode === 'unauthorized' && $error->kind() === 'authentication');
    check(count($fake->sent) === 4);
}

function test_a_suspended_or_expired_key_is_never_retried(): void
{
    foreach (['key_suspended', 'key_expired', 'key_retired', 'bad_signature'] as $code) {
        $fake = new FakeTransport();
        $fake->reply(200, token_answer('msst_one', 1800));
        $fake->reply(401, error_answer($code));
        $error = caught(fn () => admin_on($fake, ['credentials' => make_keys(new Clock(1_000_000))])->listClients());
        check($error instanceof ApiError && $error->errorCode === $code && count($fake->sent) === 2, $code);
    }
}

function test_a_refused_secret_uses_oauths_own_error(): void
{
    $fake = new FakeTransport();
    $fake->reply(401, ['error' => 'invalid_client', 'error_description' => "That key ID and secret don't match."]);
    $error = caught(fn () => admin_on($fake, ['credentials' => make_keys(new Clock(1_000_000))])->listClients());
    check($error instanceof ApiError && $error->errorCode === 'invalid_client' && str_contains($error->plainMessage, "don't match"));
    check(count($fake->sent) === 1);
}

function test_both_apis_share_one_token(): void
{
    $fake = new FakeTransport();
    $fake->reply(200, token_answer('msst_one', 1800));
    $ms = new MetricSensei($fake->options(['keyId' => 'msk_u_0123456789abcdef', 'secret' => 's', 'client' => 'acme']));
    $ms->admin->listClients();
    $ms->gateway->listConnections();
    $ms->forClient('other')->gateway->listConnections();
    $exchanges = count(array_filter($fake->sent, 'is_exchange'));
    check($exchanges === 1, "exchanges {$exchanges}");
    check(($fake->sent[2]['headers']['metric-sensei-client'] ?? '') === 'acme');
    check(($fake->sent[3]['headers']['metric-sensei-client'] ?? '') === 'other');
    check(!isset($fake->sent[1]['headers']['metric-sensei-client']), 'the Admin API got the client header');
}

function test_signed_requests_carry_no_token_and_sign_every_try(): void
{
    $cases = sig_cases();
    $clock = new Clock((float) $cases['now']);
    $fake = new FakeTransport();
    $fake->onWait = function () use ($clock): void {
        $clock->now += 1;
    };
    $fake->reply(503, ['error' => ['code' => 'unavailable', 'message' => 'x', 'retryable' => true]]);
    $client = new GatewayClient($fake->options(['credentials' => make_keys($clock, true), 'client' => 'acme']));
    $client->listConnections();
    check(count($fake->sent) === 2);
    foreach ($fake->sent as $sent) {
        $auth = $sent['headers']['authorization'];
        check(str_starts_with($auth, 'AWS4-HMAC-SHA256 Credential=msk_u_0123456789abcdef/') && str_contains($auth, 'metric-sensei-client'), $auth);
        check($sent['headers']['x-amz-content-sha256'] === $cases['cases'][0]['content_sha256']);
    }
    check($fake->sent[0]['headers']['x-amz-date'] !== $fake->sent[1]['headers']['x-amz-date'], 'the retry was not signed again');
}

function test_a_signed_request_puts_the_query_in_the_address_as_signed(): void
{
    $cases = sig_cases();
    $fake = new FakeTransport();
    $client = admin_on($fake, ['credentials' => make_keys(new Clock((float) $cases['now']), true)]);
    $client->listClients(['limit' => 5, 'cursor' => 'a/b c']);
    $sent = $fake->sent[0];
    check(str_ends_with($sent['url'], '/clients?limit=5&cursor=a%2Fb%20c'), $sent['url']);
    $plain = array_filter($sent['headers'], fn ($v, $k) => $k !== 'authorization' && !str_starts_with($k, 'x-amz-'), ARRAY_FILTER_USE_BOTH);
    $want = SigV4::headers('GET', $sent['url'], $plain, '', $cases['key_id'], $cases['secret'], SigV4::REGION, (float) $cases['now']);
    check($sent['headers']['authorization'] === $want['Authorization'] && str_contains($want['Authorization'], 'metric-sensei-version'));
}

function test_a_replayed_signature_is_signed_again_once(): void
{
    $fake = new FakeTransport();
    $fake->reply(401, error_answer('replayed_request'));
    $fake->reply(200, ['ok' => true]);
    admin_on($fake, ['credentials' => make_keys(new Clock(1_000_000), true)])->listClients();
    check(count($fake->sent) === 2);
}

function test_signature_required_is_returned_as_it_is(): void
{
    $fake = new FakeTransport();
    $fake->reply(200, token_answer('msst_one', 1800));
    $fake->reply(403, error_answer('signature_required'));
    $error = caught(fn () => admin_on($fake, ['credentials' => make_keys(new Clock(1_000_000))])->listClients());
    check($error instanceof ApiError && $error->errorCode === 'signature_required' && $error->kind() === 'permission_denied');
}

function test_keys_come_from_the_environment(): void
{
    putenv('METRICSENSEI_KEY_ID=msk_s_0011223344556677');
    putenv('METRICSENSEI_SECRET=from-env');
    $fake = new FakeTransport();
    $fake->reply(200, token_answer('msst_env', 1800));
    admin_on($fake, [])->listClients();
    check($fake->sent[1]['headers']['authorization'] === 'Bearer msst_env');
}

function test_no_sign_in_at_all_is_refused(): void
{
    check(caught(fn () => new AdminClient([])) instanceof InvalidArgumentException, 'no sign-in was accepted');
    check(caught(fn () => new AdminClient(['keyId' => 'msk_u_1'])) instanceof InvalidArgumentException, 'a key ID alone was accepted');
}

function test_the_secret_is_never_shown(): void
{
    $keys = make_keys(new Clock(0));
    $keys->remember(token_answer('msst_kept', 1800));
    ob_start();
    var_dump($keys);
    print_r($keys);
    $shown = ob_get_clean() . (string) $keys . var_export($keys, true) . json_encode($keys);
    check(!str_contains($shown, 's3cret') && !str_contains($shown, 'msst_kept'), $shown);
    check(caught(fn () => serialize($keys)) instanceof LogicException, 'serialized');
}

function test_plain_http_is_refused(): void
{
    check(caught(fn () => new AdminClient(['token' => 't', 'baseUrl' => 'http://api.example.com'])) instanceof InvalidArgumentException);
    new AdminClient(['token' => 't', 'baseUrl' => 'http://localhost:8080']);
}
