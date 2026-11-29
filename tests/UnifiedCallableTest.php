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

class QualifiedParent
{
    public static function target(): string { return 'parent'; }
}

final class QualifiedChild extends QualifiedParent
{
    public static function target(): string { return 'child'; }
}

test('supports explicit rejection of deprecated callable forms before native diagnostics', function (): void {
    $route = [QualifiedChild::class, QualifiedParent::class . '::target'];
    $ordinary = [QualifiedChild::class, 'target'];
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        if ($level === E_DEPRECATED && str_starts_with($message, 'Callables of the form ')) {
            $warnings[] = $message;
            return true;
        }
        return false;
    });
    try {
        expect(CallableInspector::tryInspect($route, allowDeprecatedForms: false))->toBeNull()
            ->and(CallableInspector::tryCapture($route, allowDeprecatedForms: false))->toBeNull()
            ->and(CallableInspector::isCallable($route, allowDeprecatedForms: false))->toBeFalse()
            ->and(CallableInspector::tryInspect('self::target', allowDeprecatedForms: false))->toBeNull()
            ->and(CallableInspector::tryCapture(['parent', 'target'], allowDeprecatedForms: false))->toBeNull()
            ->and(CallableInspector::tryInspect($ordinary, allowDeprecatedForms: false))->toBe($ordinary)
            ->and(CallableInspector::tryCapture($ordinary, allowDeprecatedForms: false)())->toBe('child')
            ->and($warnings)->toBe([]);

        expect(CallableInspector::tryInspect($route))->toBe($route)
            ->and(CallableInspector::tryCapture($route)())->toBe('parent')
            ->and($warnings)->not->toBeEmpty();
    } finally {
        restore_error_handler();
    }
});

test('strict native mode keeps class aliases containing separators', function (): void {
    $alias = QualifiedChild::class . '::Alias';
    class_alias(QualifiedChild::class, $alias);
    $route = $alias . '::target';

    expect(CallableInspector::tryInspect($route, allowDeprecatedForms: false))->toBe($route)
        ->and(CallableInspector::tryCapture($route, allowDeprecatedForms: false)())->toBe('child')
        ->and(CallableInspector::tryCapture([$alias, 'target'], allowDeprecatedForms: false)())->toBe('child');
});

test('rejects non-callable native shapes without autoloading arbitrary owners', function (): void {
    $missing = __NAMESPACE__ . '\\InvalidShape';
    $loader = static function (string $class) use ($missing): void {
        if ($class === $missing) {
            throw new \LogicException('Malformed native callable triggered autoload.');
        }
    };
    spl_autoload_register($loader);
    try {
        foreach ([null, false, 1, [], [$missing, 42], [0 => $missing, 2 => 'run'], [$missing, 'run', 3]] as $candidate) {
            expect(CallableInspector::tryInspect($candidate))->toBeNull()
                ->and(CallableInspector::tryCapture($candidate))->toBeNull();
        }
    } finally {
        spl_autoload_unregister($loader);
    }
});


final class SpoofedFunctionReflection extends ReflectionFunction
{
    public function isInternal(): bool { return false; }
    public function isClosure(): bool { return false; }
    public function getName(): string { return 'run'; }
    public function getClosureScopeClass(): ?\ReflectionClass { return null; }
}

final class SpoofedMethodReflection extends ReflectionMethod
{
    public function isClosure(): bool { return false; }
    public function getName(): string { return 'run'; }
    public function getDeclaringClass(): \ReflectionClass { return new \ReflectionClass(Handler::class); }
}

test('classifies native callable declarations instead of subclass metadata overrides', function (): void {
    $magic = CallableInspector::tryCapture([Handler::class, 'missing']);
    $ordinary = Handler::run(...);
    $closure = static fn (int $n): int => $n;
    $magicReflector = new SpoofedFunctionReflection($magic);
    $ordinaryReflector = new SpoofedFunctionReflection($ordinary);
    $closureReflector = new SpoofedMethodReflection($closure, '__invoke');
    $ordinaryMethod = new SpoofedMethodReflection(Handler::class, 'run');

    expect($magicReflector->isInternal())->toBeFalse()
        ->and(CallableInspector::isMagicClosure($magicReflector))->toBeTrue()
        ->and(CallableInspector::isMagicClosure($ordinaryReflector))->toBeFalse()
        ->and(CallableInspector::isClosureDeclaration($magicReflector))->toBeTrue()
        ->and(CallableInspector::isClosureDeclaration($closureReflector))->toBeTrue()
        ->and(CallableInspector::isClosureDeclaration($ordinaryMethod))->toBeFalse();
});

test('uncached callable reflectors and snapshots release captured objects after their last owner disappears', function (): void {
    $subject = new Handler();
    $closure = $subject(...);
    $weakSubject = \WeakReference::create($subject);
    $weakClosure = \WeakReference::create($closure);
    $reflector = Reflection::tryCallable($closure, cached: false);
    $parameter = $reflector->getParameters()[0];
    $snapshot = \Componenta\Reflection\ReflectorSnapshot::parameterDeclaration($parameter);
    expect($snapshot->getName())->toBe('value');

    unset($snapshot, $parameter, $reflector, $closure, $subject);
    gc_collect_cycles();

    expect($weakSubject->get())->toBeNull()
        ->and($weakClosure->get())->toBeNull();
});


test('rejects relative string routes admitted by the native parameter scope without autoload', function (): void {
    $loads = [];
    $loader = static function (string $class) use (&$loads): void {
        if (in_array(strtolower(ltrim($class, '\\')), ['self', 'parent', 'static'], true)) {
            $loads[] = $class;
            throw new \LogicException('Relative callable owner must never reach autoload.');
        }
    };
    spl_autoload_register($loader);
    // Some native callable forms produce deprecation diagnostics during type
    // validation, before the library can inspect the supplied value.
    set_error_handler(static function (int $level, string $message): bool {
        return $level === E_DEPRECATED && str_starts_with($message, 'Callables of the form ');
    });
    try {
        foreach (['self::clearReflectors', 'static::clearReflectors', 'SELF::clearReflectors'] as $route) {
            expect(fn () => Reflection::callable($route))->toThrow(\TypeError::class)
                ->and(CallableInspector::tryInspect($route, allowDeprecatedForms: false))->toBeNull()
                ->and(Reflection::tryCallable($route))->toBeNull();
        }
        expect($loads)->toBe([]);
    } finally {
        restore_error_handler();
        spl_autoload_unregister($loader);
    }
});

#[\Attribute(\Attribute::TARGET_FUNCTION)]
final class FreshMetadata
{
    public function __construct(public \stdClass $value = new \stdClass()) {}
}

test('attribute definitions do not keep cached closures alive or reuse attribute instances', function (): void {
    $subject = new Handler();
    $closure = #[FreshMetadata] static fn () => $subject;
    $weakClosure = \WeakReference::create($closure);
    $weakSubject = \WeakReference::create($subject);
    $reflector = Reflection::callable($closure);
    $weakReflector = \WeakReference::create($reflector);

    $first = Reflection::getFirstMetadata($reflector, FreshMetadata::class);
    $second = Reflection::getFirstMetadata($reflector, FreshMetadata::class);
    expect($first)->not->toBe($second)
        ->and($first->value)->not->toBe($second->value)
        ->and(Reflection::hasMetadata($reflector, FreshMetadata::class))->toBeTrue();

    $first->value->changed = true;
    expect(isset($second->value->changed))->toBeFalse();
    unset($first, $second, $reflector, $closure, $subject);
    gc_collect_cycles();

    expect($weakReflector->get())->toBeNull()
        ->and($weakClosure->get())->toBeNull()
        ->and($weakSubject->get())->toBeNull();
});

test('uncached callable reflection cannot mutate the cached native declaration', function (): void {
    Reflection::clearReflectors();
    $route = [Handler::class, 'run'];
    $cached = Reflection::callable($route);
    $fresh = Reflection::tryCallable($route, cached: false);
    expect($fresh::class)->toBe(ReflectionMethod::class)
        ->and($fresh)->not->toBe($cached);

    $fresh->__construct(Handler::class, '__invoke');
    expect($fresh->getName())->toBe('__invoke')
        ->and($cached->getName())->toBe('run')
        ->and(Reflection::callable($route))->toBe($cached)
        ->and(Reflection::tryCallable($route, cached: false)->getName())->toBe('run');
});


test('qualified method reflection does not repeat native callable diagnostics unnecessarily', function (): void {
    $route = [QualifiedChild::class, QualifiedParent::class . '::target'];
    $diagnostics = [];
    set_error_handler(static function (int $level, string $message) use (&$diagnostics): bool {
        if ($level === E_DEPRECATED && str_starts_with($message, 'Callables of the form ')) {
            $diagnostics[] = $message;
            return true;
        }
        return false;
    });
    try {
        // Compute the native baseline instead of hard-coding a count tied to
        // a particular PHP version: one validation and one capture.
        expect(is_callable($route))->toBeTrue();
        $native = Closure::fromCallable($route);
        expect($native())->toBe('parent');
        $expected = $diagnostics;
        $calledClass = (new ReflectionFunction($native))->getClosureCalledClass()?->getName();

        foreach ([
            static fn () => Reflection::callable($route),
            static fn () => Reflection::reflect($route),
            static fn () => Reflection::tryCallable($route),
            static fn () => Reflection::tryCallable($route, cached: false),
        ] as $reflect) {
            $diagnostics = [];
            $result = $reflect();
            expect($result)->toBeInstanceOf(ReflectionFunction::class)
                ->and($result->invoke())->toBe('parent')
                ->and($result->getClosureCalledClass()?->getName())->toBe($calledClass)
                ->and($diagnostics)->toBe($expected);
        }
    } finally {
        restore_error_handler();
    }
});

test('string reflection preserves native validation and cache ownership', function (): void {
    Reflection::clearReflectors();
    $function = Reflection::callable('strlen');
    expect(Reflection::reflect('\\strlen'))->toBe($function)
        ->and(Reflection::tryCallable('STRLEN'))->toBe($function)
        ->and(Reflection::reflect('\\\\strlen'))->toBeNull()
        ->and(Reflection::tryCallable('\\\\strlen'))->toBeNull()
        ->and(Reflection::tryCallable('strlen', cached: false)::class)->toBe(ReflectionFunction::class)
        ->and(Reflection::tryCallable('strlen', cached: false))->not->toBe($function);

    $route = QualifiedChild::class . '::target';
    $method = Reflection::callable($route);
    expect(Reflection::reflect($route))->toBe($method)
        ->and(Reflection::tryCallable($route))->toBe($method)
        ->and(Reflection::tryCallable($route, cached: false)::class)->toBe(ReflectionMethod::class)
        ->and(Reflection::tryCallable($route, cached: false))->not->toBe($method);
});


test('long-running reflection metadata caches release short-lived closures and invokable objects', function (): void {
    Reflection::clearReflectors();
    $previousGc = gc_enabled();
    gc_disable();

    try {
        for ($iteration = 0; $iteration < 256; ++$iteration) {
            $subject = new Handler();
            $closure = #[FreshMetadata] static fn () => $subject;
            $closureRef = \WeakReference::create($closure);
            $subjectRef = \WeakReference::create($subject);
            $cached = Reflection::callable($closure);
            $object = Reflection::object($subject);
            $invokable = Reflection::callable($subject);
            $fresh = Reflection::tryCallable($closure, cached: false);
            $cachedRef = \WeakReference::create($cached);
            $objectRef = \WeakReference::create($object);
            $metadata = Reflection::getFirstMetadata($cached, FreshMetadata::class);

            expect($metadata)->toBeInstanceOf(FreshMetadata::class)
                ->and(Reflection::callable($closure))->toBe($cached)
                ->and(Reflection::callable([$subject, '__invoke']))->toBe($invokable)
                ->and(Reflection::object($subject))->toBe($object);

            if ($iteration % 16 === 0) {
                Reflection::clearReflectors();
                expect(Reflection::hasMetadata($cached, FreshMetadata::class))->toBeTrue()
                    ->and($fresh->getName())->toBe($cached->getName());
            }

            unset($metadata, $cached, $object, $fresh, $invokable, $closure, $subject);

            // No cycle collector assistance: weak cache ownership itself must
            // release the native reflector, its subject and its captured value.
            expect($closureRef->get())->toBeNull()
                ->and($subjectRef->get())->toBeNull()
                ->and($cachedRef->get())->toBeNull()
                ->and($objectRef->get())->toBeNull();
        }
    } finally {
        if ($previousGc) {
            gc_enable();
        }
        Reflection::clearReflectors();
    }
});


test('nullable callable lookup keeps native misses distinct from application exceptions', function (): void {
    $subject = new class {
        public function __call(string $name, array $args): string { return $name; }
    };
    $route = [$subject, 'missing'];
    $closure = \Componenta\Reflection\CallableInspector::tryCapture($route);
    foreach ([$route, $closure] as $candidate) {
        expect(Reflection::reflect($candidate))->toBeNull()
            ->and(Reflection::tryCallable($candidate))->toBeNull()
            ->and(Reflection::tryCallable($candidate, cached: false))->toBeNull()
            ->and(fn () => Reflection::callable($candidate))->toThrow(\InvalidArgumentException::class, 'magic dispatch');
    }

    $name = __NAMESPACE__ . '\\NativeMissExceptionLoader';
    $failure = new \Componenta\Reflection\Internal\UnreflectableCallable('Application failure, not a native miss.');
    $loader = static function (string $class) use ($name, $failure): void {
        if ($class === $name) {
            throw $failure;
        }
    };
    spl_autoload_register($loader);
    try {
        foreach ([
            static fn () => Reflection::reflect([$name, 'method']),
            static fn () => Reflection::tryCallable([$name, 'method']),
        ] as $operation) {
            try {
                $operation();
                throw new \LogicException('Expected application exception.');
            } catch (\Componenta\Reflection\Internal\UnreflectableCallable $error) {
                expect($error)->toBe($failure);
            }
        }
    } finally {
        spl_autoload_unregister($loader);
    }
});


test('closure classification tolerates unset native method metadata including cached reflectors', function (): void {
    $closure = static fn () => 42;
    $method = new ReflectionMethod($closure, '__invoke');
    unset($method->name, $method->class);
    expect(CallableInspector::isClosureDeclaration($method))->toBeTrue();

    $ordinary = Reflection::callable([Handler::class, 'run']);
    unset($ordinary->name, $ordinary->class);
    expect(CallableInspector::isClosureDeclaration($ordinary))->toBeFalse()
        ->and(Reflection::callable([Handler::class, 'run']))->toBe($ordinary)
        ->and($ordinary->getName())->toBe('run');
});


test('ordered and reversed pair selection preserves reference detachment in both inspection modes', function (): void {
    foreach ([true, false] as $allowDeprecated) {
        foreach ([true, false] as $ordered) {
            foreach (['inspect', 'capture'] as $operation) {
                $alias = __NAMESPACE__ . '\\FastPair_' . bin2hex(random_bytes(6));
                $owner = $alias;
                $method = 'run';
                $pair = $ordered ? [&$owner, &$method] : [1 => &$method, 0 => &$owner];
                $loader = static function (string $class) use ($alias, &$owner, &$method): void {
                    if ($class === $alias) {
                        class_alias(Handler::class, $alias);
                        $owner = \stdClass::class;
                        $method = 'missing';
                    }
                };
                spl_autoload_register($loader);
                try {
                    $selected = $operation === 'inspect'
                        ? CallableInspector::tryInspect($pair, allowDeprecatedForms: $allowDeprecated)
                        : CallableInspector::tryCapture($pair, allowDeprecatedForms: $allowDeprecated);
                    if ($operation === 'inspect') {
                        expect($selected)->toBe($ordered ? [$alias, 'run'] : [1 => 'run', 0 => $alias]);
                    }
                    $value = 1;
                    expect($selected($value))->toBe(2)
                        ->and($value)->toBe(2)
                        ->and($pair[0])->toBe(\stdClass::class)
                        ->and($pair[1])->toBe('missing');
                } finally {
                    spl_autoload_unregister($loader);
                }
            }
        }
    }
});

test('malformed callable pairs do not trigger autoload, diagnostics or become callable', function (): void {
    $missing = __NAMESPACE__ . '\\MalformedFastPair';
    $loader = static function (string $class) use ($missing): void {
        if ($class === $missing) {
            throw new \LogicException('Malformed ordered pair attempted to autoload.');
        }
    };
    $diagnostics = [];
    set_error_handler(static function (int $level, string $message) use (&$diagnostics): bool {
        $diagnostics[] = [$level, $message];
        return true;
    });
    spl_autoload_register($loader);
    try {
        foreach ([[$missing, null], [null, 'run'], [$missing, false], [$missing, new \stdClass()], [$missing, 'run', 1], [1 => 'run', 2 => $missing], [1 => null, 0 => $missing], [0 => $missing, 2 => 'run']] as $pair) {
            foreach ([true, false] as $allowDeprecated) {
                expect(CallableInspector::tryInspect($pair, allowDeprecatedForms: $allowDeprecated))->toBeNull()
                    ->and(CallableInspector::tryCapture($pair, allowDeprecatedForms: $allowDeprecated))->toBeNull()
                    ->and(CallableInspector::isCallable($pair, allowDeprecatedForms: $allowDeprecated))->toBeFalse();
            }
        }
        expect($diagnostics)->toBe([]);
    } finally {
        spl_autoload_unregister($loader);
        restore_error_handler();
    }
});


test('strict owner selection accepts concrete aliases and rejects relative owners without normalizing ordinary names', function (): void {
    $short = 'Rf' . bin2hex(random_bytes(2));
    $long = __NAMESPACE__ . '\\selfParentStatic_' . bin2hex(random_bytes(5));
    foreach ([$short, $long] as $alias) {
        class_alias(Handler::class, $alias);
        foreach ([$alias, '\\' . $alias, strtoupper($alias)] as $owner) {
            $pair = [$owner, 'run'];
            $string = $owner . '::run';
            expect(CallableInspector::tryInspect($pair, allowDeprecatedForms: false))->toBe($pair)
                ->and(CallableInspector::tryInspect($string, allowDeprecatedForms: false))->toBe($string)
                ->and(CallableInspector::tryCapture($pair, allowDeprecatedForms: false))->toBeInstanceOf(Closure::class)
                ->and(CallableInspector::tryCapture($string, allowDeprecatedForms: false))->toBeInstanceOf(Closure::class);
        }
    }

    foreach (['SELF', 'parent', 'Static', '\\self', '\\\\parent', '\\\\static'] as $owner) {
        expect(CallableInspector::tryInspect([$owner, 'run'], allowDeprecatedForms: false))->toBeNull()
            ->and(CallableInspector::tryInspect($owner . '::run', allowDeprecatedForms: false))->toBeNull()
            ->and(CallableInspector::tryCapture([$owner, 'run'], allowDeprecatedForms: false))->toBeNull()
            ->and(CallableInspector::tryCapture($owner . '::run', allowDeprecatedForms: false))->toBeNull();
    }
});


test('existing closures retain identity in every inspection and capture mode', function (): void {
    $number = 0;
    $closure = static function () use (&$number): int { return ++$number; };
    foreach ([true, false] as $strictAbstract) {
        foreach ([true, false] as $allowDeprecated) {
            expect(CallableInspector::tryInspect($closure, $strictAbstract, $allowDeprecated))->toBe($closure)
                ->and(CallableInspector::tryCapture($closure, $strictAbstract, $allowDeprecated))->toBe($closure)
                ->and(CallableInspector::isCallable($closure, $allowDeprecated))->toBeTrue()
                ->and($number)->toBe(0);
        }
    }
    expect($closure())->toBe(1);
});

test('boolean inspection detaches ordered and reversed reference slots before autoload', function (): void {
    foreach ([true, false] as $allowDeprecated) {
        foreach ([true, false] as $ordered) {
            $alias = __NAMESPACE__ . '\\PredicatePair_' . bin2hex(random_bytes(6));
            $owner = $alias;
            $method = 'run';
            $pair = $ordered ? [&$owner, &$method] : [1 => &$method, 0 => &$owner];
            $loader = static function (string $class) use ($alias, &$owner, &$method): void {
                if ($class === $alias) {
                    class_alias(Handler::class, $alias);
                    $owner = \stdClass::class;
                    $method = 'missing';
                }
            };
            spl_autoload_register($loader);
            try {
                expect(CallableInspector::isCallable($pair, $allowDeprecated))->toBeTrue()
                    ->and($pair[0])->toBe(\stdClass::class)
                    ->and($pair[1])->toBe('missing');
            } finally {
                spl_autoload_unregister($loader);
            }
        }
    }
});

test('native inspection and capture preserve application exceptions raised by diagnostic handlers', function (): void {
    $route = [QualifiedChild::class, QualifiedParent::class . '::target'];
    $failure = new \ErrorException('Application diagnostic failure.');
    set_error_handler(static function (int $level, string $message) use ($failure): bool {
        if ($level === E_DEPRECATED && str_starts_with($message, 'Callables of the form ')) {
            throw $failure;
        }
        return false;
    });
    try {
        foreach ([static fn () => CallableInspector::tryInspect($route),
            static fn () => CallableInspector::tryCapture($route),
            static fn () => CallableInspector::isCallable($route)] as $operation) {
            try {
                $operation();
                throw new \LogicException('Expected application diagnostic failure.');
            } catch (\ErrorException $error) {
                expect($error)->toBe($failure);
            }
        }
        expect(CallableInspector::tryInspect($route, allowDeprecatedForms: false))->toBeNull()
            ->and(CallableInspector::tryCapture($route, allowDeprecatedForms: false))->toBeNull()
            ->and(CallableInspector::isCallable($route, allowDeprecatedForms: false))->toBeFalse();
    } finally {
        restore_error_handler();
    }
});

final class InternalMethodChild extends \ArrayObject {}

test('closure and magic classification distinguish callable declarations from captured invocation routes', function (): void {
    $closure = static fn (int $value): int => $value;
    $builtinClosure = strlen(...);
    $internal = new InternalMethodChild();
    $internalMethod = $internal->count(...);
    $magic = Closure::fromCallable([Handler::class, 'hidden']);

    // The hidden method is a real userland declaration, but PHP selects the
    // magic trampoline because the method is inaccessible to the caller.
    $cases = [
        'builtin function' => [new ReflectionFunction('strlen'), false, false],
        'cached builtin function' => [Reflection::callable('strlen'), false, false],
        'derived builtin function' => [new SpoofedFunctionReflection('strlen'), false, false],
        'builtin closure' => [new ReflectionFunction($builtinClosure), false, true],
        'derived builtin closure' => [new SpoofedFunctionReflection($builtinClosure), false, true],
        'user closure' => [new ReflectionFunction($closure), false, true],
        'cached user closure' => [Reflection::callable($closure), false, true],
        'internal method closure' => [new ReflectionFunction($internalMethod), false, true],
        'derived internal method closure' => [new SpoofedFunctionReflection($internalMethod), false, true],
        'inaccessible method magic closure' => [new ReflectionFunction($magic), true, true],
        'derived inaccessible method magic closure' => [new SpoofedFunctionReflection($magic), true, true],
        'native declared method' => [new ReflectionMethod(Handler::class, 'run'), false, false],
        'cached declared method' => [Reflection::callable([Handler::class, 'run']), false, false],
        'invokable object declaration' => [new ReflectionMethod(Handler::class, '__invoke'), false, false],
        'derived invokable object declaration' => [new SpoofedMethodReflection(Handler::class, '__invoke'), false, false],
        'closure invocation method' => [new ReflectionMethod($closure, '__invoke'), false, true],
        'derived closure invocation method' => [new SpoofedMethodReflection($closure, '__invoke'), false, true],
    ];

    foreach ($cases as $label => [$reflector, $magicExpected, $closureExpected]) {
        expect(CallableInspector::isMagicClosure($reflector))->toBe($magicExpected, $label)
            ->and(CallableInspector::isClosureDeclaration($reflector))->toBe($closureExpected, $label);
    }
    expect($magic())->toBe('hidden');
});

