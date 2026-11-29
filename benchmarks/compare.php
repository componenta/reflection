<?php

declare(strict_types=1);

$base = $argv[1] ?? throw new InvalidArgumentException('Baseline checkout is required.');
$head = $argv[2] ?? dirname(__DIR__);
$rounds = (int) ($argv[3] ?? 5);
$iterations = (int) ($argv[4] ?? 100000);
$suite = $argv[5] ?? 'public-api';
if (!in_array($suite, ['public-api', 'type-api', 'unified-api', 'structural-api'], true)) {
    throw new InvalidArgumentException('Unknown benchmark suite.');
}
if ($rounds < 3 || $rounds % 2 === 0 || $iterations < 1000) {
    throw new InvalidArgumentException('Use an odd number of at least 3 rounds and at least 1000 iterations.');
}

function measure(string $root, int $iterations, string $suite): array
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/' . $suite . '.php')
        . ' ' . escapeshellarg($root) . ' ' . $iterations;
    exec($command, $output, $status);
    if ($status !== 0) {
        throw new RuntimeException('Benchmark process failed: ' . $root);
    }
    $result = json_decode(implode("\n", $output), true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($result) || $result === []) {
        throw new RuntimeException('Benchmark returned no cases: ' . $root);
    }
    foreach ($result as $case => $timing) {
        if (!is_string($case) || (!is_float($timing) && !is_int($timing)) || !is_finite((float) $timing) || $timing <= 0) {
            throw new RuntimeException('Invalid benchmark measurement: ' . $root);
        }
    }
    return $result;
}

function median(array $samples): float
{
    sort($samples, SORT_NUMERIC);
    return $samples[intdiv(count($samples), 2)];
}

$results = ['base' => [], 'head' => []];
$expectedCases = null;
for ($round = 0; $round < $rounds; ++$round) {
    // Alternate the process order to reduce warm-up and scheduling bias.
    $order = $round % 2 === 0 ? ['base' => $base, 'head' => $head] : ['head' => $head, 'base' => $base];
    foreach ($order as $name => $root) {
        $measurements = measure($root, $iterations, $suite);
        $expectedCases ??= array_keys($measurements);
        if (array_keys($measurements) !== $expectedCases) {
            throw new RuntimeException('Benchmark case order or coverage changed: ' . $root);
        }
        foreach ($measurements as $case => $value) {
            $results[$name][$case][] = $value;
        }
    }
}

printf("Suite %s; PHP %s; %d rounds; %d iterations per case; median ns/op\n", $suite, PHP_VERSION, $rounds, $iterations);
printf("%-36s %12s %12s %12s\n", 'Case', 'Baseline', 'Current', 'Change');
foreach ($results['base'] as $case => $samples) {
    $old = median($samples);
    $new = median($results['head'][$case]);
    printf("%-36s %12.1f %12.1f %+11.1f%%\n", $case, $old, $new, ($new / $old - 1) * 100);
}
