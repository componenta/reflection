<?php

declare(strict_types=1);

namespace Componenta\Reflection\Benchmarks;

use Attribute;
use Componenta\Reflection\Reflection;
use ReflectionClass;
use ReflectionProperty;

$root = $argv[1] ?? dirname(__DIR__);
$count = (int) ($argv[2] ?? 4096);
if ($count < 16 || $count > 20000) {
    throw new \InvalidArgumentException('Use 16 to 20000 declarations.');
}
require $root . '/vendor/autoload.php';

#[Attribute]
final class Label {}
#[Label]
class AliasTarget
{
    public static function run(): void {}
}

// Load all symbols and alias strings before the memory baseline. The PHP
// symbol table itself is not part of the reflection cache under test.
$aliases = [];
$classes = [];
$functions = [];
for ($i = 0; $i < $count; ++$i) {
    $alias = __NAMESPACE__ . '\\Alias' . $i;
    class_alias(AliasTarget::class, $alias);
    $aliases[] = $alias;
    $class = 'Generated' . $i;
    $function = 'generatedFunction' . $i;
    eval('namespace ' . __NAMESPACE__ . '; class ' . $class
        . ' { public static function run(): void {} } function ' . $function . '(): void {}');
    $classes[] = __NAMESPACE__ . '\\' . $class;
    $functions[] = __NAMESPACE__ . '\\' . $function;
}

// Warm native types, library classes, and reflection infrastructure once.
Reflection::class(AliasTarget::class);
Reflection::callable([AliasTarget::class, 'run']);
Reflection::callable('strlen');
Reflection::clearReflectors();

function cacheCounts(): array
{
    $result = [];
    foreach (['classes', 'functions', 'methods', 'metadata'] as $name) {
        $value = new ReflectionProperty(Reflection::class, $name)->getValue();
        $result[$name] = $value === null ? 0 : count($value);
        if ($name === 'metadata') {
            $result['metadata_queries'] = 0;
            if ($value !== null) {
                foreach ($value as $entries) {
                    $result['metadata_queries'] += count($entries);
                }
            }
        }
    }
    return $result;
}

function runCase(string $name, iterable $items, \Closure $operation): void
{
    Reflection::clearReflectors();
    gc_collect_cycles();
    $start = memory_get_usage(false);
    foreach ($items as $item) {
        $operation($item);
    }
    $growth = memory_get_usage(false) - $start;
    $counts = cacheCounts();
    Reflection::clearReflectors();
    gc_collect_cycles();
    $retained = memory_get_usage(false) - $start;
    printf("%-24s %12d %12d %s\n", $name, $growth, $retained, json_encode($counts, JSON_THROW_ON_ERROR));
}

printf("PHP %s; %d preloaded symbols per case; bytes of live memory (not reserved allocator pages)\n", PHP_VERSION, $count);
printf("%-24s %12s %12s %s\n", 'Case', 'Growth', 'After clear', 'Cache entries');
runCase('unique.classes', $classes, static fn ($name) => Reflection::class($name));
runCase('unique.functions', $functions, static fn ($name) => Reflection::callable($name));
runCase('unique.methods', $classes, static fn ($name) => Reflection::callable([$name, 'run']));
runCase('alias.classes', $aliases, static fn ($name) => Reflection::class($name));
runCase('alias.methods', $aliases, static fn ($name) => Reflection::callable([$name, 'run']));
runCase('missing.classes', $classes, static fn ($name) => Reflection::class($name . 'Missing'));

// Composer's autoloader maintains its own negative lookup table. Repeat with
// registered loaders temporarily disabled, after all benchmark symbols exist.
$loaders = spl_autoload_functions();
foreach ($loaders as $loader) {
    spl_autoload_unregister($loader);
}
try {
    runCase('missing.no_autoload', $classes, static fn ($name) => Reflection::class($name . 'Absent'));
} finally {
    foreach ($loaders as $loader) {
        spl_autoload_register($loader);
    }
}
runCase('metadata.misses', $classes, static function ($name): void {
    Reflection::hasMetadata(Reflection::class(AliasTarget::class), $name);
});
