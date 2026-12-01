<?php

/**
 * The package's tests, with no dependencies: `php tests/run.php`. Every test is a function named test_...; each
 * runs alone, and the run exits 1 when any fails. None of them ever calls the real APIs (FakeTransport answers).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
if (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
} else {
    spl_autoload_register(static function (string $class) use ($root): void {
        if (str_starts_with($class, 'MetricSensei\\')) {
            $file = $root . '/src/' . substr($class, strlen('MetricSensei\\')) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
}
require __DIR__ . '/FakeTransport.php';
require __DIR__ . '/AuthTest.php';
require __DIR__ . '/OperationsTest.php';

/** Fail the running test unless $ok. */
function check(bool $ok, string $what = 'check failed'): void
{
    if (!$ok) {
        throw new RuntimeException($what);
    }
}

$failed = 0;
$passed = 0;
foreach (get_defined_functions()['user'] as $name) {
    if (!str_starts_with($name, 'test_')) {
        continue;
    }
    foreach (['METRICSENSEI_KEY_ID', 'METRICSENSEI_SECRET', 'METRICSENSEI_TOKEN'] as $variable) {
        putenv($variable);
    }
    try {
        $name();
        $passed++;
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, "FAIL {$name}: " . get_class($e) . ': ' . $e->getMessage() . "\n");
    }
}
echo "{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
