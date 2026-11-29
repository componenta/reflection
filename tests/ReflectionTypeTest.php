<?php

declare(strict_types=1);

namespace Componenta\Reflection\Tests;

use Componenta\Arrayable\Arrayable;
use Componenta\Reflection\ReflectionType;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionType as NativeReflectionType;
use RuntimeException;
use Stringable;

function parameterType(callable $callable, string $parameter = 'value'): NativeReflectionType
{
    $reflection = new ReflectionFunction($callable);
    foreach ($reflection->getParameters() as $reflectionParameter) {
        if ($reflectionParameter->getName() === $parameter) {
            return $reflectionParameter->getType()
                ?? throw new InvalidArgumentException(sprintf('Parameter %s has no type.', $parameter));
        }
    }

    throw new InvalidArgumentException(sprintf('Parameter %s was not found.', $parameter));
}

test('matches named PHP types with strict and non-strict semantics', function (): void {
    $int = parameterType(static fn (int $value) => null);
    $float = parameterType(static fn (float $value) => null);
    $string = parameterType(static fn (string $value) => null);
    $nullableInt = parameterType(static fn (?int $value) => null);

    $stringable = new StringableValue('value');

    expect(ReflectionType::match($int, 42, strict: true))->toBeTrue()
        ->and(ReflectionType::match($int, '42'))->toBeTrue()
        ->and(ReflectionType::match($int, '42', strict: true))->toBeFalse()
        ->and(ReflectionType::match($float, 42))->toBeTrue()
        ->and(ReflectionType::match($float, 42, strict: true))->toBeFalse()
        ->and(ReflectionType::match($string, $stringable))->toBeTrue()
        ->and(ReflectionType::match($string, $stringable, strict: true))->toBeFalse()
        ->and(ReflectionType::match($nullableInt, null))->toBeTrue()
        ->and(ReflectionType::match($int, null))->toBeFalse();
});

test('matches builtin, literal and class types', function (): void {
    $mixed = parameterType(static fn (mixed $value) => null);
    $callable = parameterType(static fn (callable $value) => null);
    $iterable = parameterType(static fn (iterable $value) => null);
    $true = parameterType(static fn (true $value) => null);
    $false = parameterType(static fn (false $value) => null);
    $class = parameterType(static fn (\stdClass $value) => null);

    expect(ReflectionType::match($mixed, null, strict: true))->toBeTrue()
        ->and(ReflectionType::match($mixed, ['anything'], strict: true))->toBeTrue()
        ->and(ReflectionType::match($callable, static fn () => null, strict: true))->toBeTrue()
        ->and(ReflectionType::match($iterable, new \ArrayIterator([1]), strict: true))->toBeTrue()
        ->and(ReflectionType::match($true, true, strict: true))->toBeTrue()
        ->and(ReflectionType::match($true, false, strict: true))->toBeFalse()
        ->and(ReflectionType::match($false, false, strict: true))->toBeTrue()
        ->and(ReflectionType::match($class, new \stdClass(), strict: true))->toBeTrue()
        ->and(ReflectionType::match($class, new \ArrayObject(), strict: true))->toBeFalse();
});

test('matches unions and intersections', function (): void {
    $union = parameterType(static fn (int|string $value) => null);
    $intersection = parameterType(static fn (FirstType&SecondType $value) => null);

    expect(ReflectionType::match($union, 42, strict: true))->toBeTrue()
        ->and(ReflectionType::match($union, 'value', strict: true))->toBeTrue()
        ->and(ReflectionType::match($union, new \stdClass(), strict: true))->toBeFalse()
        ->and(ReflectionType::match($intersection, new BothTypes(), strict: true))->toBeTrue()
        ->and(ReflectionType::match($intersection, new FirstOnly(), strict: true))->toBeFalse();
});

test('a matching array or string union member avoids resolving a callable', function (bool $array): void {
    $target = $array
        ? static fn (callable|array $value): mixed => $value
        : static fn (callable|string $value): mixed => $value;
    $class = __NAMESPACE__ . '\\DeferredCallableUnionMember';
    $input = $array ? [$class, 'render'] : $class . '::render';
    $type = parameterType($target);
    $autoload = static function (string $name) use ($class): void {
        if ($name === $class) {
            throw new RuntimeException('This argument satisfies a union member without loading the callable.');
        }
    };
    spl_autoload_register($autoload);

    try {
        expect($target($input))->toBe($input)
            ->and(ReflectionType::match($type, $input, strict: true))->toBeTrue()
            ->and(ReflectionType::canCoerce($type, $input))->toBeTrue()
            ->and(ReflectionType::coerce($type, $input))->toBe($input);
    } finally {
        spl_autoload_unregister($autoload);
    }
})->with(['array' => true, 'string' => false]);

test('flattens and matches DNF types recursively', function (): void {
    $type = parameterType(static fn ((FirstType&SecondType)|ThirdType $value) => null);

    expect(ReflectionType::getTypeNames($type))
        ->toHaveCount(3)
        ->toContain(FirstType::class, SecondType::class, ThirdType::class)
        ->and(ReflectionType::contains($type, FirstType::class))->toBeTrue()
        ->and(ReflectionType::contains($type, SecondType::class))->toBeTrue()
        ->and(ReflectionType::contains($type, ThirdType::class))->toBeTrue()
        ->and(ReflectionType::match($type, new BothTypes(), strict: true))->toBeTrue()
        ->and(ReflectionType::match($type, new ThirdOnly(), strict: true))->toBeTrue()
        ->and(ReflectionType::match($type, new FirstOnly(), strict: true))->toBeFalse();
});

test('uses the native canonical type string including DNF parentheses', function (): void {
    $type = parameterType(static fn ((FirstType&SecondType)|ThirdType $value) => null);

    expect(ReflectionType::toString($type))->toBe((string) $type)
        ->and(ReflectionType::toString($type))->toContain('(')->toContain(')');
});

test('resolves self and parent against an explicit declaring scope', function (): void {
    $selfMethod = new ReflectionMethod(ChildScope::class, 'acceptSelf');
    $parentMethod = new ReflectionMethod(ChildScope::class, 'acceptParent');
    $selfType = $selfMethod->getParameters()[0]->getType();
    $parentType = $parentMethod->getParameters()[0]->getType();
    $scope = new ReflectionClass(ChildScope::class);

    expect($selfType)->not->toBeNull()
        ->and($parentType)->not->toBeNull()
        ->and(ReflectionType::match($selfType, new ChildScope(), strict: true, scope: $scope))->toBeTrue()
        ->and(ReflectionType::match($selfType, new BaseScope(), strict: true, scope: $scope))->toBeFalse()
        ->and(ReflectionType::match($parentType, new BaseScope(), strict: true, scope: $scope))->toBeTrue()
        ->and(ReflectionType::contains($selfType, ChildScope::class, $scope))->toBeTrue()
        ->and(ReflectionType::contains($parentType, BaseScope::class, $scope))->toBeTrue();
});

test('handles native self type resolution without explicit scope', function (): void {
    $type = (new ReflectionMethod(ChildScope::class, 'acceptSelf'))->getParameters()[0]->getType();

    expect($type)->not->toBeNull();

    if ((string) $type === 'self') {
        expect(static fn () => ReflectionType::match($type, new ChildScope()))
            ->toThrow(InvalidArgumentException::class, 'requires declaring class context');
        return;
    }

    expect(ReflectionType::match($type, new ChildScope(), strict: true))->toBeTrue();
});

test('coerces supported native PHP values and agrees with canCoerce', function (): void {
    $int = parameterType(static fn (int $value) => null);
    $float = parameterType(static fn (float $value) => null);
    $string = parameterType(static fn (string $value) => null);
    $bool = parameterType(static fn (bool $value) => null);
    $array = parameterType(static fn (array $value) => null);
    $object = parameterType(static fn (object $value) => null);

    $stringable = new StringableValue('text');
    $iterator = new \ArrayIterator([1, 2]);
    $arrayable = new ArrayableValue(['a' => 1]);

    expect(ReflectionType::canCoerce($int, '42'))->toBeTrue()
        ->and(ReflectionType::coerce($int, '42'))->toBe(42)
        ->and(ReflectionType::canCoerce($float, '3.5'))->toBeTrue()
        ->and(ReflectionType::coerce($float, '3.5'))->toBe(3.5)
        ->and(ReflectionType::canCoerce($string, $stringable))->toBeTrue()
        ->and(ReflectionType::coerce($string, $stringable))->toBe('text')
        ->and(ReflectionType::canCoerce($bool, 'yes'))->toBeTrue()
        ->and(ReflectionType::coerce($bool, 'yes'))->toBeTrue()
        ->and(ReflectionType::canCoerce($array, $iterator))->toBeTrue()
        ->and(ReflectionType::coerce($array, $iterator))->toBe([1, 2])
        ->and(ReflectionType::canCoerce($array, $arrayable))->toBeTrue()
        ->and(ReflectionType::coerce($array, $arrayable))->toBe(['a' => 1])
        ->and(ReflectionType::canCoerce($object, ['name' => 'value']))->toBeTrue()
        ->and(ReflectionType::coerce($object, ['name' => 'value']))->toBeInstanceOf(\stdClass::class);
});

test('canCoerce false means coerce rejects the same conversion', function (): void {
    $array = parameterType(static fn (array $value) => null);
    $string = parameterType(static fn (string $value) => null);
    $int = parameterType(static fn (int $value) => null);
    $class = parameterType(static fn (\stdClass $value) => null);

    expect(ReflectionType::canCoerce($array, 42))->toBeFalse()
        ->and(static fn () => ReflectionType::coerce($array, 42))->toThrow(InvalidArgumentException::class)
        ->and(ReflectionType::canCoerce($string, null))->toBeFalse()
        ->and(static fn () => ReflectionType::coerce($string, null))->toThrow(InvalidArgumentException::class)
        ->and(ReflectionType::canCoerce($int, 'not numeric'))->toBeFalse()
        ->and(static fn () => ReflectionType::coerce($int, 'not numeric'))->toThrow(InvalidArgumentException::class)
        ->and(ReflectionType::canCoerce($class, new \ArrayObject()))->toBeFalse()
        ->and(static fn () => ReflectionType::coerce($class, new \ArrayObject()))->toThrow(InvalidArgumentException::class);
});

test('nullable coercion preserves null', function (): void {
    $nullableInt = parameterType(static fn (?int $value) => null);

    expect(ReflectionType::canCoerce($nullableInt, null))->toBeTrue()
        ->and(ReflectionType::coerce($nullableInt, null))->toBeNull();
});

test('union coercion succeeds only when exactly one conversion target is possible', function (): void {
    $unique = parameterType(static fn (int|array $value) => null);
    $ambiguous = parameterType(static fn (int|float $value) => null);

    expect(ReflectionType::canCoerce($unique, '42'))->toBeTrue()
        ->and(ReflectionType::coerce($unique, '42'))->toBe(42)
        ->and(ReflectionType::canCoerce($ambiguous, '42'))->toBeFalse()
        ->and(static fn () => ReflectionType::coerce($ambiguous, '42'))
        ->toThrow(InvalidArgumentException::class, 'ambiguous coercion');
});

test('contains handles missing reflection types', function (): void {
    expect(ReflectionType::contains(null, 'int'))->toBeFalse()
        ->and(ReflectionType::match(null, new \stdClass()))->toBeTrue();
});

final class StringableValue implements Stringable
{
    public function __construct(private readonly string $value) {}

    public function __toString(): string
    {
        return $this->value;
    }
}

final class ArrayableValue implements Arrayable
{
    /** @param array<array-key, mixed> $value */
    public function __construct(private readonly array $value) {}

    public function toArray(): array
    {
        return $this->value;
    }
}

interface FirstType {}
interface SecondType {}
interface ThirdType {}

final class BothTypes implements FirstType, SecondType {}
final class FirstOnly implements FirstType {}
final class ThirdOnly implements ThirdType {}

class BaseScope {}

final class ChildScope extends BaseScope
{
    public function acceptSelf(self $value): void {}
    public function acceptParent(parent $value): void {}
}


test('native union coercion preserves exact members and checks all conversion candidates', function (): void {
    $unique = parameterType(static fn (int|array $value) => null);
    $ambiguous = parameterType(static fn (int|float $value) => null);
    $dnf = parameterType(static fn ((FirstType&SecondType)|ThirdType|null $value) => null);
    $both = new BothTypes();

    foreach ([42, ['value'], '42', false] as $value) {
        expect(ReflectionType::canCoerce($unique, $value))->toBeTrue();
    }
    expect(ReflectionType::coerce($unique, '42'))->toBe(42)
        ->and(ReflectionType::canCoerce($ambiguous, '42'))->toBeFalse()
        ->and(fn () => ReflectionType::coerce($ambiguous, '42'))->toThrow(InvalidArgumentException::class, 'ambiguous coercion')
        ->and(ReflectionType::canCoerce($dnf, $both))->toBeTrue()
        ->and(ReflectionType::coerce($dnf, $both))->toBe($both)
        ->and(ReflectionType::canCoerce($dnf, null))->toBeTrue()
        ->and(ReflectionType::coerce($dnf, null))->toBeNull()
        ->and(ReflectionType::canCoerce($dnf, new FirstOnly()))->toBeFalse();
});

test('derived union readers keep their observable read sequence during coercion eligibility checks', function (): void {
    $int = parameterType(static fn (int $value) => null);
    $float = parameterType(static fn (float $value) => null);
    $array = parameterType(static fn (array $value) => null);
    $type = new class ($int, $float, $array) extends \ReflectionUnionType {
        public int $reads = 0;

        public function __construct(
            private readonly NativeReflectionType $int,
            private readonly NativeReflectionType $float,
            private readonly NativeReflectionType $array,
        ) {}

        public function getTypes(): array
        {
            return ++$this->reads === 1 ? [$this->int, $this->float] : [$this->int, $this->array];
        }
    };

    expect(ReflectionType::canCoerce($type, '42'))->toBeTrue()
        ->and($type->reads)->toBe(2);
});


test('composite type operations do not retain values, types or caller scopes', function (): void {
    \Componenta\Reflection\Reflection::clearReflectors();
    $type = parameterType(static fn ((FirstType&SecondType)|ThirdType|null $value) => null);
    $weakType = \WeakReference::create($type);
    $both = new BothTypes();
    $weakValue = \WeakReference::create($both);

    expect(ReflectionType::match($type, $both, strict: true))->toBeTrue()
        ->and(ReflectionType::match($type, new FirstOnly(), strict: true))->toBeFalse()
        ->and(ReflectionType::coerce($type, $both))->toBe($both)
        ->and(ReflectionType::contains($type, ThirdType::class))->toBeTrue();
    unset($both);
    expect($weakValue->get())->toBeNull();

    \Componenta\Reflection\Reflection::clearReflectors();
    expect(ReflectionType::canCoerce($type, null))->toBeTrue()
        ->and(ReflectionType::match($type, new ThirdOnly(), strict: true))->toBeTrue();

    unset($type);
    gc_collect_cycles();
    expect($weakType->get())->toBeNull();
});

test('native composite checks never memoize callable availability or conversion results', function (): void {
    $type = parameterType(static fn (callable|int $value) => null);
    $alias = __NAMESPACE__ . '\\LateTypeCallable_' . bin2hex(random_bytes(4));
    $pair = [$alias, 'run'];
    expect(ReflectionType::match($type, $pair, strict: true))->toBeFalse()
        ->and(ReflectionType::canCoerce($type, $pair))->toBeFalse();

    $target = new class {
        public static function run(): string { return 'ok'; }
    };
    class_alias($target::class, $alias);

    expect(ReflectionType::match($type, $pair, strict: true))->toBeTrue()
        ->and(ReflectionType::canCoerce($type, $pair))->toBeTrue()
        ->and(ReflectionType::coerce($type, $pair))->toBe($pair);
});


test('native direct scalar and array coercion preserves nullable errors and conversion semantics', function (): void {
    $float = parameterType(static fn (?float $value) => null);
    $string = parameterType(static fn (?string $value) => null);
    $array = parameterType(static fn (?array $value) => null);
    foreach ([$float, $string, $array] as $type) {
        expect(ReflectionType::coerce($type, null))->toBeNull()
            ->and(fn () => ReflectionType::coerce($type, new \stdClass()))
            ->toThrow(InvalidArgumentException::class, 'Value of type stdClass cannot be coerced to ' . $type . '.');
    }
    expect(ReflectionType::coerce($float, '1.25'))->toBe(1.25)
        ->and(ReflectionType::coerce($float, false))->toBe(0.0)
        ->and(ReflectionType::coerce($string, new StringableValue('once')))->toBe('once')
        ->and(ReflectionType::coerce($array, new \ArrayIterator(['x' => 1])))->toBe(['x' => 1]);
});

test('local integer union candidate does not skip ambiguity or lose exact decimal semantics', function (): void {
    $unique = parameterType(static fn (int|array $value) => null);
    $ambiguous = parameterType(static fn (int|float $value) => null);
    $withNull = parameterType(static fn (int|array|null $value) => null);

    foreach (['0', '-0.1', '1.234e2', (string) PHP_INT_MAX . '.0', (string) PHP_INT_MIN . '.0', true, false] as $value) {
        $int = parameterType(static fn (int $value) => null);
        expect(ReflectionType::coerce($unique, $value))->toBe(ReflectionType::coerce($int, $value));
    }
    expect(fn () => ReflectionType::coerce($ambiguous, '1.234e2'))
        ->toThrow(InvalidArgumentException::class, 'ambiguous coercion')
        ->and(fn () => ReflectionType::coerce($unique, PHP_INT_MAX . '.1'))
        ->toThrow(InvalidArgumentException::class)
        ->and(ReflectionType::coerce($withNull, null))->toBeNull()
        ->and(ReflectionType::coerce($unique, ['value']))->toBe(['value']);
});

test('mixed coercion accepts all values without conversion or loss of identity', function (): void {
    $type = parameterType(static fn (mixed $value) => null);
    $resource = fopen('php://memory', 'r');
    if ($resource === false) {
        throw new \LogicException('Cannot open the resource fixture.');
    }
    try {
        foreach ([null, 0, 1.25, false, '', ['value' => 7], new \stdClass(), $resource, static fn () => 1] as $value) {
            expect(ReflectionType::match($type, $value, strict: true))->toBeTrue()
                ->and(ReflectionType::canCoerce($type, $value))->toBeTrue()
                ->and(ReflectionType::coerce($type, $value))->toBe($value);
        }
    } finally {
        fclose($resource);
    }
});

test('float coercion distinguishes numeric and nonnumeric values', function (mixed $value, ?float $expected): void {
    $type = parameterType(static fn (float $value) => null);
    if ($expected === null) {
        expect(ReflectionType::canCoerce($type, $value))->toBeFalse()
            ->and(fn () => ReflectionType::coerce($type, $value))->toThrow(InvalidArgumentException::class);
        return;
    }

    expect(ReflectionType::canCoerce($type, $value))->toBeTrue()
        ->and(ReflectionType::coerce($type, $value))->toBe($expected);
})->with([
    'integer' => [42, 42.0],
    'float' => [1.25, 1.25],
    'true' => [true, 1.0],
    'false' => [false, 0.0],
    'scientific string' => ['1.25e2', 125.0],
    'nonnumeric string' => ['not numeric', null],
    'empty string' => ['', null],
    'array' => [[1], null],
    'object' => [new \stdClass(), null],
    'null' => [null, null],
]);

test('string eligibility rejects plain objects and never evaluates a stringable object until conversion', function (): void {
    $type = parameterType(static fn (string $value) => null);
    $value = new class implements Stringable {
        public int $calls = 0;
        public function __toString(): string
        {
            ++$this->calls;
            return 'converted';
        }
    };

    expect(ReflectionType::canCoerce($type, new \stdClass()))->toBeFalse()
        ->and(fn () => ReflectionType::coerce($type, new \stdClass()))->toThrow(InvalidArgumentException::class)
        ->and(ReflectionType::canCoerce($type, $value))->toBeTrue()
        ->and($value->calls)->toBe(0)
        ->and(ReflectionType::coerce($type, $value))->toBe('converted')
        ->and($value->calls)->toBe(1);
});

test('intersection coercion requires every member and preserves a matching object', function (): void {
    $type = parameterType(static fn (FirstType&SecondType $value) => null);
    $both = new BothTypes();
    $only = new FirstOnly();

    expect(ReflectionType::canCoerce($type, $both))->toBeTrue()
        ->and(ReflectionType::coerce($type, $both))->toBe($both)
        ->and(ReflectionType::canCoerce($type, $only))->toBeFalse()
        ->and(fn () => ReflectionType::coerce($type, $only))->toThrow(InvalidArgumentException::class);
});

test('named class coercion preserves identity and rejects nonobjects', function (): void {
    $type = parameterType(static fn (\stdClass $value) => null);
    $value = new \stdClass();

    expect(ReflectionType::canCoerce($type, $value))->toBeTrue()
        ->and(ReflectionType::coerce($type, $value))->toBe($value)
        ->and(ReflectionType::canCoerce($type, []))->toBeFalse()
        ->and(fn () => ReflectionType::coerce($type, []))->toThrow(InvalidArgumentException::class);
});

test('void and never return types do not accept or coerce values', function (): void {
    $void = new ReflectionFunction(static function (): void {})->getReturnType();
    $never = new ReflectionFunction(static function (): never { throw new \LogicException('not invoked'); })->getReturnType();

    foreach ([$void, $never] as $type) {
        foreach ([null, false, 1, new \stdClass()] as $value) {
            expect(ReflectionType::match($type, $value, strict: true))->toBeFalse()
                ->and(ReflectionType::canCoerce($type, $value))->toBeFalse()
                ->and(fn () => ReflectionType::coerce($type, $value))->toThrow(InvalidArgumentException::class);
        }
    }
});

test('union coercion continues after a noncoercible candidate and rejects multiple possible conversions', function (): void {
    $type = parameterType(static fn (int|float|array $value) => null);

    expect(ReflectionType::canCoerce($type, '1e30'))->toBeTrue()
        ->and(ReflectionType::coerce($type, '1e30'))->toBe(1.0e30)
        ->and(ReflectionType::canCoerce($type, 'not numeric'))->toBeFalse()
        ->and(fn () => ReflectionType::coerce($type, 'not numeric'))->toThrow(InvalidArgumentException::class)
        ->and(ReflectionType::canCoerce($type, '42'))->toBeFalse()
        ->and(fn () => ReflectionType::coerce($type, '42'))->toThrow(InvalidArgumentException::class, 'ambiguous coercion');
});

test('a union without callable does not accept an otherwise valid callable', function (): void {
    $union = parameterType(static fn (int|array $value) => null);
    $closure = static fn (): int => 42;

    expect(ReflectionType::match($union, $closure, strict: true))->toBeFalse()
        ->and(ReflectionType::match($union, 'strlen', strict: true))->toBeFalse()
        ->and(ReflectionType::canCoerce($union, $closure))->toBeFalse()
        ->and(fn () => ReflectionType::coerce($union, $closure))->toThrow(InvalidArgumentException::class);
});

test('loose string matching accepts stringable objects but rejects plain objects', function (): void {
    $type = parameterType(static fn (string $value) => null);
    expect(ReflectionType::match($type, new StringableValue('text')))->toBeTrue()
        ->and(ReflectionType::match($type, new \stdClass()))->toBeFalse()
        ->and(ReflectionType::match($type, []))->toBeFalse()
        ->and(ReflectionType::match($type, 42))->toBeFalse();
});

test('union eligibility skips an incompatible class and finds a later valid conversion', function (): void {
    $type = parameterType(static fn (\stdClass|int $value) => null);
    expect(ReflectionType::canCoerce($type, '42'))->toBeTrue()
        ->and(ReflectionType::coerce($type, '42'))->toBe(42);
});

