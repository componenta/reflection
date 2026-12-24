<?php

declare(strict_types=1);

namespace Componenta\Reflection\Benchmarks\Structural;

use Componenta\Reflection\Reflection;
use Componenta\Reflection\ReflectionType;
use ReflectionParameter;
use WeakReference;

$root = $argv[1] ?? dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/structural-fixtures.php';

$parameter = new ReflectionParameter(static fn ((A&B)|(A&C)|null $value) => null, 0);
$both = new Both();
ReflectionType::match($parameter->getType(), $both, true);
ReflectionType::getTypeNames($parameter->getType());
Reflection::getDeepMetadata(Reflection::class(Large::class));
Reflection::clearReflectors();
gc_collect_cycles();

$types = [];
for ($i = 0; $i < 4096; ++$i) {
    $type = $parameter->getType();
    // Prime the native GC root buffer for the same set of union members.
    $type->getTypes();
    $types[] = $type;
}
unset($type);
$weak = WeakReference::create($types[0]);
gc_collect_cycles();
$start = memory_get_usage(false);
foreach ($types as $type) {
    ReflectionType::match($type, $both, true);
    ReflectionType::getTypeNames($type);
}
unset($type);
$retained = memory_get_usage(false) - $start;
Reflection::clearReflectors();
gc_collect_cycles();
$cleared = memory_get_usage(false) - $start;
printf("structure.4096_retained_type_cache %d bytes\n", $retained);
printf("structure.after_clear_with_types %d bytes\n", $cleared);
unset($types);
gc_collect_cycles();
if ($weak->get() !== null) {
    throw new \RuntimeException('The type cache retained its native key.');
}

$start = memory_get_usage(false);
$large = Reflection::class(Large::class);
$weak = WeakReference::create($large);
Reflection::getDeepMetadata($large);
printf("deep.large_index %d bytes\n", memory_get_usage(false) - $start);
for ($i = 0; $i < 4096; ++$i) {
    Reflection::hasDeepMetadata($large, 'Missing' . $i);
}
printf("deep.large_after_4096_misses %d bytes\n", memory_get_usage(false) - $start);
Reflection::clearReflectors();
unset($large);
gc_collect_cycles();
printf("deep.after_clear %d bytes\n", memory_get_usage(false) - $start);
if ($weak->get() !== null) {
    throw new \RuntimeException('Deep metadata retained its class reflector.');
}

$start = memory_get_usage(false);
$large = Reflection::class(Large::class);
for ($i = 0; $i < 17; ++$i) {
    Reflection::hasDeepMetadata($large, 'DistinctMissing' . $i);
}
printf("deep.short_after_17_distinct_misses %d bytes\n", memory_get_usage(false) - $start);
for ($i = 17; $i < 4096; ++$i) {
    Reflection::hasDeepMetadata($large, 'DistinctMissing' . $i);
}
printf("deep.short_after_4096_distinct_misses %d bytes\n", memory_get_usage(false) - $start);
Reflection::clearReflectors();
unset($large);
gc_collect_cycles();
printf("deep.short_after_clear %d bytes\n", memory_get_usage(false) - $start);
