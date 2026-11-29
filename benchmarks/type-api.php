<?php

declare(strict_types=1);

namespace Componenta\Reflection\Benchmarks;

use Componenta\Reflection\ReflectionType;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionType as NativeType;

$root = $argv[1] ?? dirname(__DIR__);
$iterations = (int) ($argv[2] ?? 100000);
require $root . '/vendor/autoload.php';

interface A {}
interface B {}
interface C {}
final class Both implements A, B {}
final class OnlyA implements A {}
final class OnlyC implements C {}
class ParentScope {}
final class ChildScope extends ParentScope
{
    public function accept(parent $value): void {}
}

function type(\Closure $fn): NativeType
{
    return new ReflectionFunction($fn)->getParameters()[0]->getType();
}

$int = type(static fn (int $v) => null);
$nullable = type(static fn (?int $v) => null);
$string = type(static fn (string $v) => null);
$union = type(static fn (int|string|float|array $v) => null);
$unique = type(static fn (int|array $v) => null);
$ambiguous = type(static fn (int|float $v) => null);
$intersection = type(static fn (A&B $v) => null);
$dnf = type(static fn ((A&B)|(A&C)|null $v) => null);
$withCallable = type(static fn (callable|array $v) => null);
$parent = new ReflectionMethod(ChildScope::class, 'accept')->getParameters()[0]->getType();
$scope = new ReflectionClass(ChildScope::class);
$both = new Both();
$onlyA = new OnlyA();
$onlyC = new OnlyC();
$parentObject = new ParentScope();
$stringable = new class implements \Stringable {
    public function __toString(): string { return 'text'; }
};
$numeric = '922.375e1';
$route = ['MissingBenchmarkClass', 'not_loaded'];

// Each fixture asserts the contract before timing. In particular, avoid
// comparing a faster but semantically different coercion implementation.
$cases = [
    'type.match.int' => [static fn () => ReflectionType::match($int, 42, true), true],
    'type.match.int_loose' => [static fn () => ReflectionType::match($int, $numeric), true],
    'type.match.nullable_null' => [static fn () => ReflectionType::match($nullable, null, true), true],
    'type.match.nullable_value' => [static fn () => ReflectionType::match($nullable, 42, true), true],
    'type.match.union_first' => [static fn () => ReflectionType::match($union, [], true), true],
    'type.match.union_last' => [static fn () => ReflectionType::match($union, 1.5, true), true],
    'type.match.union_miss' => [static fn () => ReflectionType::match($union, $both, true), false],
    'type.match.intersection' => [static fn () => ReflectionType::match($intersection, $both, true), true],
    'type.match.intersection_miss' => [static fn () => ReflectionType::match($intersection, $onlyA, true), false],
    'type.match.dnf' => [static fn () => ReflectionType::match($dnf, $both, true), true],
    'type.match.dnf_miss' => [static fn () => ReflectionType::match($dnf, $onlyC, true), false],
    'type.match.dnf_null' => [static fn () => ReflectionType::match($dnf, null, true), true],
    'type.match.relative_parent' => [static fn () => ReflectionType::match($parent, $parentObject, true, $scope), true],
    'type.can_coerce.union_match' => [static fn () => ReflectionType::canCoerce($unique, 42), true],
    'type.can_coerce.union_unique' => [static fn () => ReflectionType::canCoerce($unique, '42'), true],
    'type.can_coerce.union_ambiguous' => [static fn () => ReflectionType::canCoerce($ambiguous, '42'), false],
    'type.can_coerce.union_miss' => [static fn () => ReflectionType::canCoerce($unique, $onlyA), false],
    'type.can_coerce.callable_or_array' => [static fn () => ReflectionType::canCoerce($withCallable, $route), true],
    'type.can_coerce.dnf' => [static fn () => ReflectionType::canCoerce($dnf, $both), true],
    'type.coerce.union_unique' => [static fn () => ReflectionType::coerce($unique, '42'), 42],
    'type.coerce.union_unique_decimal' => [static fn () => ReflectionType::coerce($unique, $numeric), 9223],
    'type.coerce.union_match' => [static fn () => ReflectionType::coerce($union, '42'), '42'],
    'type.coerce.int_decimal' => [static fn () => ReflectionType::coerce($int, $numeric), 9223],
    'type.coerce.stringable' => [static fn () => ReflectionType::coerce($string, $stringable), 'text'],
    'type.coerce.callable_or_array' => [static fn () => ReflectionType::coerce($withCallable, $route), $route],
    'type.coerce.dnf' => [static fn () => ReflectionType::coerce($dnf, $both), $both],
    'type.names.int' => [static fn () => ReflectionType::getTypeNames($int), ['int']],
    'type.names.nullable' => [static fn () => ReflectionType::getTypeNames($nullable), ['int', 'null']],
    'type.names.union' => [static fn () => ReflectionType::getTypeNames($union), ['array', 'string', 'int', 'float']],
    'type.names.dnf' => [static fn () => ReflectionType::getTypeNames($dnf), [A::class, B::class, C::class, 'null']],
    'type.contains.named' => [static fn () => ReflectionType::contains($int, 'int'), true],
    'type.contains.nullable' => [static fn () => ReflectionType::contains($nullable, 'null'), true],
    'type.contains.dnf' => [static fn () => ReflectionType::contains($dnf, C::class), true],
    'type.contains.dnf_miss' => [static fn () => ReflectionType::contains($dnf, 'int'), false],
];

$results = [];
foreach ($cases as $name => [$operation, $expected]) {
    if ($operation() !== $expected) {
        throw new \RuntimeException('Unexpected result in ' . $name);
    }
    for ($i = 0; $i < 2000; ++$i) {
        $operation();
    }
    gc_collect_cycles();
    $started = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $operation();
    }
    $results[$name] = (hrtime(true) - $started) / $iterations;
}
echo json_encode($results, JSON_THROW_ON_ERROR) . PHP_EOL;
