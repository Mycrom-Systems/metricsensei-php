<?php

/**
 * Every generated method, called once: it must send its operation's method, address and arguments.
 * tests/operations.json (written by the generator) lists each operation of both APIs with a made-up value for
 * every argument.
 */

declare(strict_types=1);

use MetricSensei\AdminClient;
use MetricSensei\ApiError;
use MetricSensei\BaseClient;
use MetricSensei\ConnectionError;
use MetricSensei\GatewayClient;

/** @return array<string, list<array<string, mixed>>> */
function operations(): array
{
    return json_decode((string) file_get_contents(__DIR__ . '/operations.json'), true);
}

function client_for(string $api, FakeTransport $fake): BaseClient
{
    $options = $fake->options(['token' => 'msst_test', 'client' => 'acme']);
    return $api === 'admin' ? new AdminClient($options) : new GatewayClient($options);
}

/** @return array<string, mixed> */
function params_of(array $entry, string $skip = ''): array
{
    $params = [];
    foreach ($entry['args'] as $arg) {
        if ($arg['wire'] !== $skip) {
            $params[$arg['key']] = $arg['sample'];
        }
    }
    return $params;
}

/** JSON-equal (objects compared without key order). */
function same(mixed $a, mixed $b): bool
{
    $norm = function (mixed $v) use (&$norm): mixed {
        if (is_array($v)) {
            if (!array_is_list($v)) {
                ksort($v);
            }
            return array_map($norm, $v);
        }
        return $v;
    };
    return json_encode($norm($a)) === json_encode($norm($b));
}

function test_every_method_sends_its_operation(): void
{
    foreach (operations() as $api => $entries) {
        foreach ($entries as $e) {
            $fake = new FakeTransport();
            if ($e['noContent'] ?? false) {
                $fake->reply(204, null);
            }
            $client = client_for($api, $fake);
            $client->{$e['name']}(params_of($e));
            check(count($fake->sent) === 1, $e['name']);
            $sent = $fake->sent[0];
            $body = $sent['body'] === null ? null : json_decode($sent['body'], true);
            if (isset($e['tool'])) {
                $want = [];
                foreach ($e['args'] as $arg) {
                    $want[$arg['wire']] = $arg['sample'];
                }
                check($sent['method'] === 'POST' && $sent['path'] === $client->baseUrl . '/tools/' . $e['tool'] && same($body, $want), $e['name']);
                continue;
            }
            $path = $e['path'];
            $query = [];
            $fields = [];
            $whole = null;
            $extra = null;
            foreach ($e['args'] as $arg) {
                switch ($arg['where']) {
                    case 'path':
                        $path = str_replace('{' . $arg['wire'] . '}', BaseClient::text($arg['sample']), $path);
                        break;
                    case 'query':
                        $query[$arg['wire']] = BaseClient::text($arg['sample']);
                        break;
                    case 'header':
                        check(($sent['headers'][strtolower($arg['wire'])] ?? null) === BaseClient::text($arg['sample']), $e['name'] . ' header');
                        break;
                    case 'body':
                        $fields[$arg['wire']] = $arg['sample'];
                        break;
                    case 'body_whole':
                        $whole = $arg;
                        break;
                    case 'body_extra':
                        $extra = $arg;
                        break;
                }
            }
            check($sent['method'] === $e['method'] && $sent['path'] === $client->baseUrl . $path, "{$e['name']}: {$sent['method']} {$sent['path']}");
            check(same($sent['query'], $query), $e['name'] . ' query ' . json_encode($sent['query']));
            if ($whole !== null) {
                check(same($body, $whole['sample']), $e['name'] . ' body');
            } elseif ($extra !== null || $fields !== []) {
                check(same($body, ($extra['sample'] ?? []) + $fields), $e['name'] . ' body ' . $sent['body']);
            } else {
                check($sent['body'] === null, $e['name'] . ' unexpected body');
            }
            check(isset($sent['headers']['idempotency-key']) === (bool) ($e['takesKey'] ?? false), $e['name'] . ' idempotency key');
        }
    }
}

function test_every_list_has_an_iterator_that_follows_the_cursor(): void
{
    foreach (operations() as $api => $entries) {
        foreach ($entries as $e) {
            if (!isset($e['iterator'])) {
                continue;
            }
            $key = ($e['listKey'] ?? '') !== '' ? $e['listKey'] : 'items';
            $fake = new FakeTransport();
            $fake->reply(200, [$key => [1, 2], 'next_cursor' => 'next-page', 'has_more' => true]);
            $fake->reply(200, [$key => [3], 'next_cursor' => null, 'has_more' => false]);
            $found = iterator_to_array(client_for($api, $fake)->{$e['iterator']}(params_of($e, 'cursor')), false);
            check($found === [1, 2, 3] && count($fake->sent) === 2, $e['iterator']);
            $cursor = isset($e['tool']) ? json_decode((string) $fake->sent[1]['body'], true)['cursor'] : ($fake->sent[1]['query']['cursor'] ?? null);
            check($cursor === 'next-page', $e['iterator'] . ' cursor');
        }
    }
}

function test_no_method_is_missing_from_the_list(): void
{
    $shared = array_map('strtolower', get_class_methods(BaseClient::class));
    foreach (operations() as $api => $entries) {
        $known = [];
        foreach ($entries as $e) {
            $known[] = $e['name'];
            if (isset($e['iterator'])) {
                $known[] = $e['iterator'];
            }
        }
        $class = new ReflectionClass(client_for($api, new FakeTransport()));
        $have = [];
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (!in_array(strtolower($method->name), $shared, true) && $method->name !== 'callTool') {
                $have[] = $method->name;
            }
        }
        sort($known);
        sort($have);
        check($known === $have, $api . ': ' . json_encode(array_values(array_diff($have, $known))) . json_encode(array_values(array_diff($known, $have))));
    }
}

function test_wait_for_job_polls_the_status_address(): void
{
    $fake = new FakeTransport();
    $fake->reply(200, ['job' => ['id' => 'j1', 'status' => 'running', 'status_url' => 'https://api.metricsensei.com/jobs/j1', 'result_url' => '/jobs/j1/result']]);
    $fake->reply(200, ['job' => ['status' => 'done']]);
    $fake->reply(200, ['rows' => [1]]);
    $client = client_for('admin', $fake);
    $started = $client->call(['method' => 'POST', 'path' => '/start']);
    $job = $client->waitForJob($started);
    check($job['status'] === 'done');
    check($client->jobResult($job)->body === '{"rows":[1]}');
    check(caught(fn () => $client->getUrl('https://elsewhere.example.com/x')) instanceof InvalidArgumentException, 'the token was sent to another host');
}

function test_retries_after_no_answer_then_gives_up(): void
{
    $fake = new FakeTransport();
    $fake->fail();
    $fake->fail();
    $fake->fail();
    $error = caught(fn () => client_for('admin', $fake)->call(['method' => 'GET', 'path' => '/x']));
    check($error instanceof ConnectionError && count($fake->sent) === 3 && count($fake->waits) === 2);
}

function test_a_create_keeps_one_idempotency_key_on_every_try(): void
{
    $fake = new FakeTransport();
    $fake->reply(503, ['error' => ['code' => 'unavailable', 'message' => 'x', 'retryable' => true]], ['retry-after' => '1']);
    $client = client_for('gateway', $fake);
    $client->callTool('search_tools', ['query' => 'ads'], ['idempotencyKey' => 'mine']);
    check($fake->sent[0]['headers']['idempotency-key'] === 'mine' && $fake->sent[1]['headers']['idempotency-key'] === 'mine');
    check($fake->waits === [1.0]);
}

function test_a_patch_without_a_key_is_sent_again_only_after_a_rate_limit(): void
{
    // A PATCH may add to what is there, so one that may have run (5xx, no answer) is never sent again without an
    // Idempotency-Key; a 429 says nothing was done, so that one is.
    $fake = new FakeTransport();
    $client = client_for('admin', $fake);
    $patch = ['method' => 'PATCH', 'path' => '/me/profile'];
    $fake->reply(503, ['error' => ['code' => 'unavailable', 'message' => 'x', 'retryable' => true]]);
    check(caught(fn () => $client->call($patch)) instanceof ApiError && count($fake->sent) === 1);
    $fake->fail();
    check(caught(fn () => $client->call($patch)) instanceof ConnectionError && count($fake->sent) === 2);
    $fake->reply(429, ['error' => ['code' => 'rate_limited', 'message' => 'x', 'retryable' => true]]);
    $client->call($patch);
    check(count($fake->sent) === 4);
    $fake->reply(503, ['error' => ['code' => 'unavailable', 'message' => 'x', 'retryable' => true]]);
    $client->call($patch + ['takesKey' => true]);
    check(count($fake->sent) === 6);
}
