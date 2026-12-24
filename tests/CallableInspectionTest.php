<?php

declare(strict_types=1);

namespace Componenta\Reflection\Tests\CallableInspection;

use Componenta\Reflection\Reflection;
use Componenta\Reflection\ReflectionType;
use Error;
use InvalidArgumentException;
use LogicException;
use ReflectionMethod;
use ReflectionParameter;
use TypeError;

final class OriginalFactory
{
    public static function create(int &$value): string
    {
        return (string) $value;
    }

    public static function alternate(string $value): string
    {
        return $value;
    }
}

final class ReplacementFactory
{
    public static function create(string $value): string
    {
        return $value;
    }
}

interface StaticDispatch
{
    public static function __callStatic(string $name, array $arguments): mixed;
}

abstract class AbstractDispatch implements StaticDispatch
{
    public static function create(): object
    {
        return new \stdClass();
    }
}

final class ConcreteDispatch implements StaticDispatch
{
    public static int $calls = 0;

    public static function __callStatic(string $name, array $arguments): string
    {
        ++self::$calls;
        return $name;
    }
}

function callableType(): \ReflectionType
{
    return new ReflectionParameter(static fn (callable $value): mixed => $value, 0)->getType()
        ?? throw new LogicException('Expected a callable type.');
}

function inspectRoute(string $operation, \ReflectionType $type, array $route, ?string $scope = null): mixed
{
    return match ($operation) {
        'match' => ReflectionType::match($type, $route, strict: true, scope: $scope),
        'canCoerce' => ReflectionType::canCoerce($type, $route, $scope),
        'coerce' => ReflectionType::coerce($type, $route, $scope),
    };
}

dataset('callable type operations', ['match', 'canCoerce', 'coerce']);

test('reflects the owner and method selected before callable autoload', function (bool $mixedInput, string $change): void {
    $alias = __NAMESPACE__ . '\\DeferredFactory_' . bin2hex(random_bytes(5));
    $owner = $alias;
    $method = 'create';
    $route = [&$owner, &$method];
    $autoload = static function (string $class) use ($alias, $change, &$owner, &$method): void {
        if ($class !== $alias) {
            return;
        }
        class_alias(OriginalFactory::class, $alias, autoload: false);
        if ($change === 'owner') {
            $owner = ReplacementFactory::class;
        } else {
            $method = 'alternate';
        }
    };
    spl_autoload_register($autoload);

    try {
        $reflection = $mixedInput ? Reflection::reflect($route) : Reflection::callable($route);
        expect($route)->toBe($change === 'owner' ? [ReplacementFactory::class, 'create'] : [$alias, 'alternate'])
            ->and($reflection)->toBeInstanceOf(ReflectionMethod::class)
            ->and($reflection->getName())->toBe('create')
            ->and($reflection->getDeclaringClass()->getName())->toBe(OriginalFactory::class)
            ->and((string) $reflection->getParameters()[0]->getType())->toBe('int')
            ->and($reflection->getParameters()[0]->isPassedByReference())->toBeTrue()
            ->and(Reflection::callable([1 => 'create', 0 => $alias]))->toBe($reflection);
    } finally {
        spl_autoload_unregister($autoload);
    }
})->with(['reflect' => true, 'callable' => false])->with(['owner', 'method']);

test('uses the callable selected before autoload during type inspection and coercion', function (string $operation, bool $union, string $change, bool $resolveScope): void {
    $signature = $union
        ? static fn (int|callable $value): mixed => $value
        : static fn (callable $value): mixed => $value;
    $type = new ReflectionParameter($signature, 0)->getType()
        ?? throw new LogicException('Expected a callable type.');
    $alias = __NAMESPACE__ . '\\DeferredCallable_' . bin2hex(random_bytes(5));
    $owner = $alias;
    $method = 'create';
    $route = [1 => &$method, 0 => &$owner];
    $autoload = static function (string $class) use ($alias, $change, &$owner, &$method): void {
        if ($class !== $alias) {
            return;
        }
        class_alias(OriginalFactory::class, $alias, autoload: false);
        if ($change === 'owner') {
            $owner = \stdClass::class;
        } else {
            $method = 'missing';
        }
    };
    spl_autoload_register($autoload);

    try {
        $result = inspectRoute($operation, $type, $route, $resolveScope ? $alias : null);
        if ($operation === 'coerce') {
            expect($result)->toBe([1 => 'create', 0 => $alias])
                ->and(is_callable($result))->toBeTrue();
        } else {
            expect($result)->toBeTrue();
        }
        expect($route)->toBe($change === 'owner' ? [1 => 'create', 0 => \stdClass::class] : [1 => 'missing', 0 => $alias]);
    } finally {
        spl_autoload_unregister($autoload);
    }
})->with('callable type operations')
    ->with(['named' => false, 'union' => true])
    ->with(['owner', 'method'])
    ->with(['callable lookup' => false, 'scope lookup' => true]);

test('type readers cannot replace a referenced callable while resolving a union', function (string $operation): void {
    $method = 'create';
    $route = [OriginalFactory::class, &$method];
    $type = new class ($method) extends \ReflectionUnionType {
        public function __construct(private string &$method) {}

        public function getTypes(): array
        {
            $this->method = 'missing';
            return [callableType(), new ReflectionParameter(static fn (int $i) => $i, 0)->getType()];
        }
    };

    $result = inspectRoute($operation, $type, $route);

    expect($route[1])->toBe('missing')
        ->and($result)->toBe($operation === 'coerce' ? [OriginalFactory::class, 'create'] : true);
})->with('callable type operations');

test('preserves a matching array member without probing callability', function (): void {
    $class = __NAMESPACE__ . '\\DeferredArrayCallable';
    $method = 'create';
    $route = [$class, &$method];
    $type = new ReflectionParameter(static fn (array|callable $value): mixed => $value, 0)->getType()
        ?? throw new LogicException('Expected an array or callable type.');
    $autoload = static function (string $name) use ($class): void {
        if ($name === $class) {
            throw new LogicException('An array already matches the union.');
        }
    };
    spl_autoload_register($autoload);

    try {
        $result = ReflectionType::coerce($type, $route);
        $method = 'alternate';

        expect($result)->toBe([$class, 'alternate']);
    } finally {
        spl_autoload_unregister($autoload);
    }
});

test('checks an unresolved callable only once per union coercion', function (bool $coerce): void {
    $class = __NAMESPACE__ . '\\MissingCallableUnionMember';
    $route = [$class, 'create'];
    $type = new ReflectionParameter(static fn (int|callable $value): mixed => $value, 0)->getType()
        ?? throw new LogicException('Expected an integer or callable type.');
    $lookups = 0;
    $autoload = static function (string $name) use ($class, &$lookups): void {
        if ($name === $class) {
            ++$lookups;
        }
    };
    spl_autoload_register($autoload);

    try {
        if ($coerce) {
            expect(fn () => ReflectionType::coerce($type, $route))->toThrow(InvalidArgumentException::class);
        } else {
            expect(ReflectionType::canCoerce($type, $route))->toBeFalse();
        }
        expect($lookups)->toBe(1);
    } finally {
        spl_autoload_unregister($autoload);
    }
})->with(['canCoerce' => false, 'coerce' => true]);

test('retains native rejection of an invalid callable array', function (array $input): void {
    expect(fn () => Reflection::callable($input))->toThrow(TypeError::class)
        ->and(Reflection::reflect($input))->toBeNull();
})->with([
    'unresolved method' => [[OriginalFactory::class, 'missing']],
    'invalid length' => [[OriginalFactory::class, 'create', 1]],
]);

test('reports no reflector for abstract static dispatch', function (bool $array): void {
    $concrete = $array ? [AbstractDispatch::class, 'create'] : AbstractDispatch::class . '::create';
    $method = Reflection::reflect($concrete);
    expect($method)->toBeInstanceOf(ReflectionMethod::class)
        ->and($method->getDeclaringClass()->getName())->toBe(AbstractDispatch::class)
        ->and($method->getName())->toBe('create')
        ->and($method->isStatic())->toBeTrue()
        ->and((string) $method->getReturnType())->toBe('object');


    foreach ([StaticDispatch::class, AbstractDispatch::class] as $class) {
        $input = $array ? [$class, 'missing'] : $class . '::missing';
        expect(Reflection::reflect($input))->toBeNull();
    }
})->with(['array' => true, 'string' => false]);

test('treats an abstract static dispatch route as an invalid callable value', function (bool $array): void {
    $input = $array ? [StaticDispatch::class, 'missing'] : StaticDispatch::class . '::missing';
    $type = callableType();

    expect(ReflectionType::match($type, $input, strict: true))->toBeFalse()
        ->and(ReflectionType::canCoerce($type, $input))->toBeFalse()
        ->and(fn () => ReflectionType::coerce($type, $input))->toThrow(InvalidArgumentException::class);
})->with(['array' => true, 'string' => false]);

test('keeps a concrete magic route callable without a concrete reflector', function (): void {
    ConcreteDispatch::$calls = 0;
    $input = [ConcreteDispatch::class, 'missing'];
    $type = callableType();

    expect(ReflectionType::match($type, $input, strict: true))->toBeTrue()
        ->and(ReflectionType::canCoerce($type, $input))->toBeTrue()
        ->and(ReflectionType::coerce($type, $input))->toBe($input)
        ->and(Reflection::reflect($input))->toBeNull()
        ->and(ConcreteDispatch::$calls)->toBe(0);
});

test('preserves an application autoloader error with the same abstract method diagnostic', function (): void {
    $class = __NAMESPACE__ . '\\DeferredFactoryWithFailingLoader';
    $cause = new Error('Cannot call abstract method ' . StaticDispatch::class . '::missing()');
    $autoload = static function (string $name) use ($class, $cause): void {
        if ($name === $class) {
            throw $cause;
        }
    };
    spl_autoload_register($autoload);

    try {
        $input = [$class, 'missing'];
        $type = callableType();
        foreach ([
            static fn () => Reflection::reflect($input),
            static fn () => ReflectionType::match($type, $input, strict: true),
            static fn () => ReflectionType::canCoerce($type, $input),
            static fn () => ReflectionType::coerce($type, $input),
        ] as $probe) {
            try {
                $probe();
                throw new LogicException('Expected the autoloader error.');
            } catch (Error $error) {
                expect($error)->toBe($cause);
            }
        }
    } finally {
        spl_autoload_unregister($autoload);
    }
});
