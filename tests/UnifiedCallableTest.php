<?php

declare(strict_types=1);

namespace Componenta\Reflection\Tests\UnifiedCallable;

use Closure;
use Componenta\Reflection\CallableInspector;
use Componenta\Reflection\Reflection;
use Error;
use ReflectionFunction;
use ReflectionMethod;

final class Handler
{
    public static function run(int &$value): int { return ++$value; }
    private static function hidden(): void {}
    public function __invoke(string $value): string { return $value; }
    public static function __callStatic(string $name, array $arguments): string { return $name; }
}

interface AbstractDispatch
{
    public static function __callStatic(string $name, array $arguments): mixed;
}

test('inspects public routes without leaking library private scope', function (): void {
    expect(CallableInspector::tryInspect('strlen'))->toBe('strlen')
        ->and(CallableInspector::isCallable([CallableInspector::class, '__construct']))->toBeFalse()
        ->and(CallableInspector::isCallable([Reflection::class, 'classKey']))->toBeFalse()
        ->and(CallableInspector::tryCapture([CallableInspector::class, '__construct']))->toBeNull()
        ->and(CallableInspector::tryInspect([AbstractDispatch::class, 'missing']))->toBeNull()
        ->and(CallableInspector::tryCapture([AbstractDispatch::class, 'missing']))->toBeNull()
        ->and(CallableInspector::tryCapture(42))->toBeNull();
});

test('detaches referenced callable slots before autoload and preserves key order', function (bool $capture): void {
    $alias = __NAMESPACE__ . '\\Deferred_' . bin2hex(random_bytes(5));
    $method = 'run';
    $route = [1 => &$method, 0 => $alias];
    $loader = static function (string $class) use ($alias, &$method): void {
        if ($class === $alias) {
            class_alias(Handler::class, $alias);
            $method = 'missing';
        }
    };
    spl_autoload_register($loader);
    try {
        $result = $capture ? CallableInspector::tryCapture($route) : CallableInspector::tryInspect($route);
        if (!$capture) {
            expect($result)->toBe([1 => 'run', 0 => $alias]);
        }
        $value = 5;
        expect($result($value))->toBe(6)->and($value)->toBe(6)
            ->and($route[1])->toBe('missing');
    } finally {
        spl_autoload_unregister($loader);
    }
})->with([true, false]);

test('propagates application errors from native inspection and capture', function (bool $capture): void {
    $name = __NAMESPACE__ . '\\FailingLoader';
    $failure = new \TypeError('Failed to create closure from callable');
    $loader = static function (string $class) use ($name, $failure): void {
        if ($class === $name) {
            throw $failure;
        }
    };
    spl_autoload_register($loader);
    try {
        try {
            $capture ? CallableInspector::tryCapture([$name, 'run']) : CallableInspector::tryInspect([$name, 'run']);
            throw new \LogicException('Expected the original autoloader failure.');
        } catch (Error $error) {
            expect($error)->toBe($failure);
        }
    } finally {
        spl_autoload_unregister($loader);
    }
})->with([true, false]);

test('distinguishes callable routes from concrete signatures and supports owned reflectors', function (): void {
    $closure = static fn (string $value): string => $value;
    $magic = CallableInspector::tryCapture([Handler::class, 'missing']);
    expect($magic)->toBeInstanceOf(Closure::class)
        ->and(CallableInspector::isMagicClosure(new ReflectionFunction($magic)))->toBeTrue()
        ->and(Reflection::tryCallable($magic))->toBeNull()
        ->and(Reflection::tryCallable([Handler::class, 'missing'], cached: false))->toBeNull()
        ->and(Reflection::tryCallable('no_such_unified_function'))->toBeNull()
        ->and(CallableInspector::tryCapture($closure))->toBe($closure)
        ->and(CallableInspector::isClosureDeclaration(new ReflectionMethod($closure, '__invoke')))->toBeTrue();

    $owned = Reflection::tryCallable([Handler::class, 'run'], cached: false);
    expect($owned::class)->toBe(ReflectionMethod::class)
        ->and($owned)->not->toBe(Reflection::tryCallable([Handler::class, 'run'], cached: false))
        ->and($owned->getParameters()[0]->isPassedByReference())->toBeTrue()
        ->and(Reflection::tryCallable([$closure, '__invoke'], cached: false)::class)->toBe(ReflectionFunction::class)
        ->and(Reflection::tryCallable($closure))->toBe(Reflection::callable($closure));
});

test('captures a stable native pair without normalizing array order', function (): void {
    $method = 'run';
    $route = [1 => &$method, 0 => Handler::class];
    $copy = CallableInspector::snapshot($route);
    $method = 'missing';
    expect($copy)->toBe([1 => 'run', 0 => Handler::class]);
});

test('only defers native abstract dispatch errors and retains strict mode', function (): void {
    $route = [AbstractDispatch::class, 'missing'];
    expect(fn () => CallableInspector::tryInspect($route, deferAbstractDispatch: false))->toThrow(Error::class, 'Cannot call abstract method')
        ->and(fn () => CallableInspector::tryCapture($route, deferAbstractDispatch: false))->toThrow(Error::class, 'Cannot call abstract method');

    $name = __NAMESPACE__ . '\\AbstractErrorLoader';
    $failure = new Error('Cannot call abstract method ' . AbstractDispatch::class . '::missing()');
    $loader = static function (string $class) use ($name, $failure): void {
        if ($class === $name) {
            throw $failure;
        }
    };
    spl_autoload_register($loader);
    try {
        foreach (['tryInspect', 'tryCapture'] as $method) {
            try {
                CallableInspector::$method([$name, 'missing']);
                throw new \LogicException('Expected original application error.');
            } catch (Error $error) {
                expect($error)->toBe($failure);
            }
        }
    } finally {
        spl_autoload_unregister($loader);
    }
});
