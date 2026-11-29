<?php

declare(strict_types=1);

namespace Componenta\Reflection\Benchmarks\Contract;

use Componenta\Arrayable\Arrayable;
use Componenta\Reflection\ReflectionType;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionType as NativeType;
use Throwable;

require ($argv[1] ?? dirname(__DIR__)) . '/vendor/autoload.php';

interface A {}
interface B {}
interface C {}
final class Both implements A, B {}
final class OnlyA implements A {}
final class OnlyC implements C {}
final class StringValue implements \Stringable
{
    public function __toString(): string { return '42'; }
}
final class ArrayValue implements Arrayable
{
    public function toArray(): array { return ['key' => 42]; }
}
final class Invokable
{
    public function __invoke(): string { return 'invoked'; }
    public static function handle(): string { return 'handled'; }
}
class ParentScope {}
final class ChildScope extends ParentScope
{
    public function parentType(parent $value): void {}
    public function selfType(self $value): void {}
}

function type(\Closure $fn): NativeType
{
    return new ReflectionFunction($fn)->getParameters()[0]->getType();
}

function shape(mixed $value): mixed
{
    if (is_float($value)) {
        // Preserve NaN, infinities, negative zero and exact finite float bits.
        return ['float', bin2hex(pack('E', $value))];
    }
    if (is_array($value)) {
        return ['array', array_map(static fn ($item) => shape($item), $value)];
    }
    if (is_object($value)) {
        if ($value instanceof \stdClass) {
            return ['stdClass', shape(get_object_vars($value))];
        }
        return ['object', $value::class];
    }
    return [get_debug_type($value), is_resource($value) ? get_resource_type($value) : $value];
}

function observe(\Closure $operation): array
{
    $warnings = [];
    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = [$severity, $message];
        return true;
    });
    try {
        return ['ok', shape($operation()), $warnings];
    } catch (Throwable $error) {
        return ['error', $error::class, $error->getMessage(), $warnings];
    } finally {
        restore_error_handler();
    }
}

$types = [
    'int' => type(static fn (int $value) => null),
    'nullable_int' => type(static fn (?int $value) => null),
    'float' => type(static fn (float $value) => null),
    'nullable_float' => type(static fn (?float $value) => null),
    'string' => type(static fn (string $value) => null),
    'nullable_string' => type(static fn (?string $value) => null),
    'bool' => type(static fn (bool $value) => null),
    'true' => type(static fn (true $value) => null),
    'false' => type(static fn (false $value) => null),
    'null' => type(static fn (null $value) => null),
    'array' => type(static fn (array $value) => null),
    'nullable_array' => type(static fn (?array $value) => null),
    'object' => type(static fn (object $value) => null),
    'iterable' => type(static fn (iterable $value) => null),
    'mixed' => type(static fn (mixed $value) => null),
    'callable' => type(static fn (callable $value) => null),
    'class' => type(static fn (A $value) => null),
    'int_array' => type(static fn (int|array $value) => null),
    'int_float' => type(static fn (int|float $value) => null),
    'int_string' => type(static fn (int|string $value) => null),
    'int_array_null' => type(static fn (int|array|null $value) => null),
    'callable_int' => type(static fn (callable|int $value) => null),
    'callable_array' => type(static fn (callable|array $value) => null),
    'callable_string' => type(static fn (callable|string $value) => null),
    'int_float_array' => type(static fn (int|float|array $value) => null),
    'intersection' => type(static fn (A&B $value) => null),
    'dnf' => type(static fn ((A&B)|(A&C)|null $value) => null),
    'relative_parent' => new ReflectionMethod(ChildScope::class, 'parentType')->getParameters()[0]->getType(),
    'relative_self' => new ReflectionMethod(ChildScope::class, 'selfType')->getParameters()[0]->getType(),
];

$values = [
    'null' => static fn () => null,
    'false' => static fn () => false,
    'true' => static fn () => true,
    'zero' => static fn () => 0,
    'one' => static fn () => 1,
    'negative' => static fn () => -2,
    'int_max' => static fn () => PHP_INT_MAX,
    'int_min' => static fn () => PHP_INT_MIN,
    'float_zero' => static fn () => 0.0,
    'float_neg_zero' => static fn () => -0.0,
    'fraction' => static fn () => -1.9,
    'float_max' => static fn () => (float) PHP_INT_MAX,
    'float_min' => static fn () => (float) PHP_INT_MIN,
    'inf' => static fn () => INF,
    'neg_inf' => static fn () => -INF,
    'nan' => static fn () => NAN,
    'empty' => static fn () => '',
    'zero_string' => static fn () => '0',
    'int_string' => static fn () => '42',
    'leading_zeros' => static fn () => '0000042',
    'whitespace' => static fn () => " \t+42\n",
    'fraction_string' => static fn () => '-42.9',
    'leading_fraction' => static fn () => '.0001',
    'exp' => static fn () => '922.375e1',
    'huge_exp' => static fn () => '2e999999999999999999999',
    'tiny_exp' => static fn () => '-2e-999999999999999999999',
    'max_string' => static fn () => (string) PHP_INT_MAX,
    'min_string' => static fn () => (string) PHP_INT_MIN,
    'max_decimal' => static fn () => PHP_INT_MAX . '.0',
    'min_decimal' => static fn () => PHP_INT_MIN . '.0',
    'max_over' => static fn () => PHP_INT_MAX . '.1',
    'min_under' => static fn () => PHP_INT_MIN . '.1',
    'min_scientific' => static fn () => PHP_INT_MIN . '0e-1',
    'negative_zero' => static fn () => '-0.00000000000000001',
    'non_numeric' => static fn () => '12x',
    'hex' => static fn () => '0x10',
    'ordinary_string' => static fn () => 'abc',
    'function' => static fn () => 'strlen',
    'static_string' => static fn () => Invokable::class . '::handle',
    'empty_array' => static fn () => [],
    'assoc_array' => static fn () => ['x' => 1],
    'static_pair' => static fn () => [Invokable::class, 'handle'],
    'reversed_pair' => static fn () => [1 => 'handle', 0 => Invokable::class],
    'invalid_pair' => static fn () => [Invokable::class, 'missing'],
    'null_pair' => static fn () => [Invokable::class, null],
    'object' => static fn () => new \stdClass(),
    'both' => static fn () => new Both(),
    'only_a' => static fn () => new OnlyA(),
    'only_c' => static fn () => new OnlyC(),
    'parent' => static fn () => new ParentScope(),
    'child' => static fn () => new ChildScope(),
    'stringable' => static fn () => new StringValue(),
    'arrayable' => static fn () => new ArrayValue(),
    'iterable' => static fn () => new \ArrayIterator(['x' => 1]),
    'generator' => static fn () => (static function () { yield 'x' => 1; })(),
    'invalid_generator_key' => static fn () => (static function () { yield new \stdClass() => 1; })(),
    'throwing_generator' => static fn () => (static function () { yield 1; throw new \TypeError('application iterator error'); })(),
    'invokable' => static fn () => new Invokable(),
    'closure' => static fn () => static fn (): int => 1,
];

$scope = new ReflectionClass(ChildScope::class);
$result = [];
foreach ($types as $typeName => $reflected) {
    foreach ($values as $valueName => $make) {
        foreach ([
            'strict' => static fn ($value) => ReflectionType::match($reflected, $value, true, $scope),
            'loose' => static fn ($value) => ReflectionType::match($reflected, $value, false, $scope),
            'eligible' => static fn ($value) => ReflectionType::canCoerce($reflected, $value, $scope),
            'convert' => static fn ($value) => ReflectionType::coerce($reflected, $value, $scope),
        ] as $operation => $call) {
            $result[$typeName . '/' . $valueName . '/' . $operation] = observe(static fn () => $call($make()));
        }
    }
}

echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
