<?php

declare(strict_types=1);

namespace Componenta\Reflection\Benchmarks;

// Run once per process, before any application code loads Composer.
$autoload = ($argv[1] ?? dirname(__DIR__)) . '/vendor/autoload.php';
$opcache = function_exists('opcache_get_status')
    ? opcache_get_status(false)['memory_usage']['used_memory'] ?? null
    : null;
$before = memory_get_usage();
memory_reset_peak_usage();
$start = hrtime(true);
require $autoload;
$duration = hrtime(true) - $start;
$heap = memory_get_usage() - $before;
$peak = memory_get_peak_usage() - $before;

echo json_encode([
    'php' => PHP_VERSION,
    'elapsed_ns' => $duration,
    'live_bytes' => $heap,
    'peak_bytes' => $peak,
    'opcache_bytes' => $opcache === null ? null : opcache_get_status(false)['memory_usage']['used_memory'] - $opcache,
], JSON_THROW_ON_ERROR), PHP_EOL;
