<?php

declare(strict_types=1);

namespace Componenta\Reflection\Benchmarks\Structural;

use Componenta\Reflection\Reflection;
use Componenta\Reflection\ReflectionType;
use ReflectionClass;
use ReflectionParameter;

$root = $argv[1] ?? dirname(__DIR__);
$iterations = (int) ($argv[2] ?? 5000);
require $root . '/vendor/autoload.php';
require __DIR__ . '/structural-fixtures.php';

$unionParameter = new ReflectionParameter(static fn (int|string|float|array $value) => null, 0);
$intersectionParameter = new ReflectionParameter(static fn (A&B $value) => null, 0);
$dnfParameter = new ReflectionParameter(static fn ((A&B)|(A&C)|null $value) => null, 0);
$union = $unionParameter->getType();
$intersection = $intersectionParameter->getType();
$dnf = $dnfParameter->getType();
$both = new Both();
$onlyC = new OnlyC();

$large = Reflection::class(Large::class);
$small = Reflection::class(Small::class);
$nativeLarge = new ReflectionClass(Large::class);
$cases = [
    'structure.union_reused' => [static fn () => ReflectionType::match($union, 2.5, true), true],
    'structure.intersection_reused' => [static fn () => ReflectionType::match($intersection, $both, true), true],
    'structure.dnf_reused' => [static fn () => ReflectionType::match($dnf, $both, true), true],
    'structure.dnf_reused_miss' => [static fn () => ReflectionType::match($dnf, $onlyC, true), false],
    'structure.dnf_reused_names' => [static fn () => ReflectionType::getTypeNames($dnf), [A::class, B::class, C::class, 'null']],
    'structure.union_fresh' => [static fn () => ReflectionType::match($unionParameter->getType(), 2.5, true), true],
    'structure.intersection_fresh' => [static fn () => ReflectionType::match($intersectionParameter->getType(), $both, true), true],
    'structure.dnf_fresh' => [static fn () => ReflectionType::match($dnfParameter->getType(), $both, true), true],
    'deep.small_has' => [static fn () => Reflection::hasDeepMetadata($small, Flag::class), true],
    'deep.small_first' => [static fn () => Reflection::getFirstDeepMetadata($small, Flag::class)->value, 'small'],
    'deep.large_first' => [static fn () => Reflection::getFirstDeepMetadata($large, LateFlag::class)::class, LateFlag::class],
    'deep.large_has' => [static fn () => Reflection::hasDeepMetadata($large, LateFlag::class), true],
    'deep.large_miss' => [static fn () => Reflection::hasDeepMetadata($large, MissingFlag::class), false],
    'deep.large_distinct_miss' => [static function () use ($large) {
        static $sequence = 0;
        return Reflection::hasDeepMetadata($large, 'MissingUnique' . ++$sequence);
    }, false],
    'deep.large_named' => [static fn () => count(Reflection::getDeepMetadata($large, Flag::class)), 37],
    'deep.large_all' => [static fn () => count(Reflection::getDeepMetadata($large)), 38],
    'deep.large_borrowed' => [static fn () => count(Reflection::getDeepMetadata($nativeLarge, Flag::class)), 37],
    'deep.small_cold_has' => [static function () {
        Reflection::clearReflectors();
        return Reflection::hasDeepMetadata(Reflection::class(Small::class), Flag::class);
    }, true],
    'deep.large_cold_first' => [static function () {
        Reflection::clearReflectors();
        return Reflection::getFirstDeepMetadata(Reflection::class(Large::class), LateFlag::class)::class;
    }, LateFlag::class],
    'deep.large_cold_all' => [static function () {
        Reflection::clearReflectors();
        return count(Reflection::getDeepMetadata(Reflection::class(Large::class)));
    }, 38],
];

$results = [];
foreach ($cases as $name => [$operation, $expected]) {
    // Isolate cold short lookup, full-index lookup and borrowed reflector
    // scenarios from the previous benchmark case.
    Reflection::clearReflectors();
    if ($operation() !== $expected) {
        throw new \RuntimeException('Unexpected result: ' . $name);
    }
    for ($i = 0; $i < 200; ++$i) {
        $operation();
    }
    gc_collect_cycles();
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $operation();
    }
    $results[$name] = (hrtime(true) - $start) / $iterations;
}
echo json_encode($results, JSON_THROW_ON_ERROR) . PHP_EOL;
