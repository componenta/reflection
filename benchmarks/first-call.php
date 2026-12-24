<?php

declare(strict_types=1);

namespace Componenta\Reflection\Benchmarks;

use Attribute;
use Componenta\Reflection\Reflection;
use Componenta\Reflection\ReflectionType;
use ReflectionParameter;
use RuntimeException;

// Each checkpoint includes Composer and all preceding calls in this process.
$path = ($argv[1] ?? dirname(__DIR__)) . '/vendor/autoload.php';
$type = new ReflectionParameter(static fn (callable|array $value) => $value, 0)->getType();
$input = ['MissingType', 'run'];
$before = memory_get_usage();
memory_reset_peak_usage();
$start = hrtime(true);
require $path;
$loaded = hrtime(true);
$value = ReflectionType::coerce($type, $input);
$coerced = hrtime(true);
$function = Reflection::callable('strlen');
$reflected = hrtime(true);
$hasAttribute = Reflection::hasMetadata($function, Attribute::class);
$checked = hrtime(true);
$live = memory_get_usage() - $before;
$peak = memory_get_peak_usage() - $before;

if ($value !== $input || $function->getName() !== 'strlen' || $hasAttribute) {
    throw new RuntimeException('Unexpected result during the first reflection calls.');
}

echo json_encode([
    'load_ns' => $loaded - $start,
    'through_coerce_ns' => $coerced - $start,
    'through_callable_ns' => $reflected - $start,
    'through_metadata_ns' => $checked - $start,
    'live_bytes' => $live,
    'peak_bytes' => $peak,
], JSON_THROW_ON_ERROR), PHP_EOL;
