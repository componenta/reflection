<?php

declare(strict_types=1);

namespace Componenta\Reflection\Tests\UnifiedCallable;

use Closure;
use Componenta\Reflection\CallableInspector;
use Componenta\Reflection\Reflection;
use Error;
use ReflectionFunction;
use ReflectionMethod;
use Symfony\Component\Process\Process;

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

function inFreshProcess(string $script, string $operation = ''): mixed
{
    $process = new Process([PHP_BINARY, '-n', '-r', $script, dirname(__DIR__) . '/vendor/autoload.php', $operation]);
    $process->mustRun();
    expect($process->getErrorOutput())->toBe('');
    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

test('the first inspection preserves the method even if every autoload changes the caller reference', function (string $operation): void {
    $script = <<<'PHP'
    use Componenta\Reflection\CallableInspector;
    use Componenta\Reflection\Reflection;
    use Componenta\Reflection\ReflectionType;

    require $argv[1];
    final class Target {
        public static function original(): string { return 'original'; }
        public static function replacement(): string { return 'replacement'; }
    }

    $method = 'original';
    $route = [1 => &$method, 0 => 'DeferredTarget'];
    spl_autoload_register(static function (string $class) use (&$method): void {
        $method = 'replacement';
        if ($class === 'DeferredTarget') {
            class_alias(Target::class, $class);
        }
    }, prepend: true);
    $result = match ($argv[2]) {
        'tryInspect' => CallableInspector::tryInspect($route)(),
        'reflect' => Reflection::reflect($route)->getName(),
        'callable' => Reflection::callable($route)->getName(),
        'tryCallable' => Reflection::tryCallable($route)->getName(),
        'coerce' => ReflectionType::coerce((new ReflectionParameter(fn (callable $f) => $f, 0))->getType(), $route)(),
    };
    echo json_encode([$result, $route[1]], JSON_THROW_ON_ERROR);
    PHP;
    expect(inFreshProcess($script, $operation))->toBe(['original', 'replacement']);
})->with(['tryInspect', 'reflect', 'callable', 'tryCallable', 'coerce']);

test('the first type check accepts a loaded callable without running application autoloaders', function (string $operation): void {
    $script = <<<'PHP'
    use Componenta\Reflection\ReflectionType;

    require $argv[1];
    final class Target {
        public static function run(): int { return 42; }
    }

    $type = new ReflectionParameter(static fn (int|callable $value) => $value, 0)->getType();
    $method = 'run';
    $route = [Target::class, &$method];
    spl_autoload_register(static function (string $class) use (&$method): void {
        $method = 'missing';
        throw new LogicException("Unexpected autoload for $class");
    }, prepend: true);
    $result = ReflectionType::{$argv[2]}($type, $route);
    echo json_encode([$result, $method], JSON_THROW_ON_ERROR);
    PHP;
    expect(inFreshProcess($script, $operation))->toBe([true, 'run']);
})->with(['match', 'canCoerce']);

function withoutApplicationAutoload(string $script, string $operation = ''): mixed
{
    $bootstrap = <<<'PHP'
    use Componenta\Reflection\Reflection;

    require $argv[1];
    spl_autoload_register(static function (string $name): never {
        throw new LogicException("Unexpected autoload for $name");
    }, prepend: true);
    PHP;
    return inFreshProcess($bootstrap . "\n" . $script, $operation);
}

test('the first name query resolves a loaded parent without application autoload', function (string $operation): void {
    $script = <<<'PHP'
    use Componenta\Reflection\ReflectionType;

    class Base {}
    final class Target extends Base {
        public function receive(parent $item): void {}
    }
    $type = (new ReflectionParameter([Target::class, 'receive'], 0))->getType();
    $result = match ($argv[2]) {
        'names' => ReflectionType::getTypeNames($type, Target::class),
        'contains' => ReflectionType::contains($type, Base::class, Target::class),
    };
    echo json_encode($result, JSON_THROW_ON_ERROR);
    PHP;
    expect(withoutApplicationAutoload($script, $operation))->toBe($operation === 'names' ? ['Base'] : true);
})->with(['names', 'contains']);

test('reflect shares callable handles until a clear and keeps fresh lookups independent', function (bool $closure): void {
    $route = $closure ? static fn (): int => 42 : new Handler();
    Reflection::clearReflectors();
    try {
        $first = Reflection::reflect($route);
        expect($first)->toBeInstanceOf($closure ? ReflectionFunction::class : ReflectionMethod::class)
            ->and(Reflection::reflect($route))->toBe($first)
            ->and(Reflection::callable($route))->toBe($first)
            ->and(Reflection::tryCallable($route, cached: false))->not->toBe($first)
            ->and(Reflection::tryCallable($route))->toBe($first);

        Reflection::clearReflectors();
        $second = Reflection::callable($route);
        expect($second)->not->toBe($first)
            ->and(Reflection::reflect($route))->toBe($second)
            ->and(Reflection::tryCallable($route))->toBe($second);
    } finally {
        Reflection::clearReflectors();
    }
})->with(['closure' => true, 'invokable object' => false]);

test('the first lookup of a loaded function needs no application autoloader', function (): void {
    $script = <<<'PHP'
    $function = Reflection::callable('strlen');
    echo json_encode([$function->getName(), $function === Reflection::callable('STRLEN')], JSON_THROW_ON_ERROR);
    PHP;
    expect(withoutApplicationAutoload($script))->toBe(['strlen', true]);
});

test('the first reflection of an existing object leaves application autoloaders idle', function (): void {
    $script = <<<'PHP'
    $object = new stdClass();
    $first = Reflection::object($object);
    Reflection::clearReflectors();
    $second = Reflection::object($object);
    echo json_encode([$first->getName(), $first !== $second, $second === Reflection::object($object)], JSON_THROW_ON_ERROR);
    PHP;
    expect(withoutApplicationAutoload($script))->toBe(['stdClass', true, true]);
});

test('the first reflection of a loaded callable leaves application autoloaders idle', function (string $kind): void {
    $script = <<<'PHP'
    final class Target {
        public static function run(): void {}
        public function __invoke(): void {}
    }
    $route = match ($argv[2]) {
        'closure' => static fn () => 1,
        'method' => [Target::class, 'run'],
        'invokable' => new Target(),
    };
    $first = Reflection::callable($route);
    $name = $first->isClosure() ? 'closure' : $first->getName();
    echo json_encode([$name, $first === Reflection::tryCallable($route)], JSON_THROW_ON_ERROR);
    PHP;
    expect(withoutApplicationAutoload($script, $kind))->toBe([match ($kind) {
        'closure' => 'closure',
        'method' => 'run',
        'invokable' => '__invoke',
    }, true]);
})->with(['closure', 'method', 'invokable']);

test('clearing and looking up an already loaded class leaves application autoloaders idle', function (): void {
    $script = <<<'PHP'
    final class Target {}
    Reflection::clearReflectors();
    $first = Reflection::class(Target::class);
    Reflection::clearReflectors();
    $second = Reflection::class(Target::class);
    echo json_encode([$first->getName(), $second->getName(), $first !== $second], JSON_THROW_ON_ERROR);
    PHP;
    expect(withoutApplicationAutoload($script))->toBe(['Target', 'Target', true]);
});

test('the first magic closure reports a missing signature without application autoload', function (): void {
    $script = <<<'PHP'
    final class Target {
        public function __call(string $name, array $arguments): void {}
    }
    $route = Closure::fromCallable([new Target(), 'missing']);
    try {
        Reflection::callable($route);
        echo 'false';
    } catch (InvalidArgumentException $exception) {
        echo json_encode(str_contains($exception->getMessage(), 'magic dispatch'), JSON_THROW_ON_ERROR);
    }
    PHP;
    expect(withoutApplicationAutoload($script))->toBeTrue();
});

test('the first deep lookup of loaded declarations leaves application autoloaders idle', function (string $operation): void {
    $script = <<<'PHP'
    #[Attribute]
    final class Tag {}
    final class Target {
        #[Tag]
        public function run(): void {}
    }
    $target = Reflection::class(Target::class);
    Reflection::clearReflectors();
    $found = match ($argv[2]) {
        'has' => Reflection::hasDeepMetadata($target, Tag::class),
        'first' => Reflection::getFirstDeepMetadata($target, Tag::class) instanceof Tag,
        'all' => Reflection::getDeepMetadata($target, Tag::class)['Target::run()'][0] instanceof Tag,
    };
    echo json_encode($found, JSON_THROW_ON_ERROR);
    PHP;
    expect(withoutApplicationAutoload($script, $operation))->toBeTrue();
})->with(['has', 'first', 'all']);

test('the first metadata read preserves the supplied declaration', function (string $operation): void {
    $script = <<<'PHP'
    use Componenta\Reflection\Reflection;

    require $argv[1];
    #[Attribute] final class Tag {
        public function __construct(public string $value) {}
    }
    #[Tag('original')] final class Original {}
    #[Tag('other')] final class Other {}

    if ($argv[2] === 'subclass') {
        Reflection::clearReflectors();
        $source = new class(Original::class) extends ReflectionClass {};
        $operation = 'getFirstDeepMetadata';
    } else {
        $source = new ReflectionClass(Original::class);
        $operation = $argv[2];
    }
    spl_autoload_register(static function () use ($source): void {
        $source->__construct(Other::class);
    }, prepend: true);
    echo json_encode(Reflection::$operation($source, Tag::class)->value, JSON_THROW_ON_ERROR);
    PHP;
    expect(inFreshProcess($script, $operation))->toBe('original');
})->with(['getFirstMetadata', 'getFirstDeepMetadata', 'subclass']);

test('a snapshot keeps the supplied subclass declaration after clearing reflectors', function (): void {
    $script = <<<'PHP'
    use Componenta\Reflection\Reflection;
    use Componenta\Reflection\ReflectorSnapshot;

    require $argv[1];
    final class Original {}
    final class Other {}

    ReflectorSnapshot::classDeclaration(new ReflectionClass(Original::class));
    Reflection::clearReflectors();
    $source = new class(Original::class) extends ReflectionClass {};
    spl_autoload_register(static function () use ($source): void {
        $source->__construct(Other::class);
    }, prepend: true);
    echo json_encode(ReflectorSnapshot::classDeclaration($source)->getName(), JSON_THROW_ON_ERROR);
    PHP;
    expect(inFreshProcess($script))->toBe('Original');
});

test('the first closure classification preserves the supplied function', function (string $operation): void {
    $script = <<<'PHP'
    use Componenta\Reflection\CallableInspector;

    require $argv[1];
    final class Target {
        public function __call(string $method, array $args): void {}
    }

    $closure = $argv[2] === 'isMagicClosure'
        ? Closure::fromCallable([new Target(), 'missing'])
        : static fn () => 42;
    $source = new ReflectionFunction($closure);
    spl_autoload_register(static function () use ($source): void {
        $source->__construct('strlen');
    }, prepend: true);
    echo json_encode(CallableInspector::{$argv[2]}($source), JSON_THROW_ON_ERROR);
    PHP;
    expect(inFreshProcess($script, $operation))->toBeTrue();
})->with(['isClosureDeclaration', 'isMagicClosure']);

test('a method published during autoload after a cache clear stays shared', function (string $operation): void {
    $alias = __NAMESPACE__ . '\\LateHandler_' . bin2hex(random_bytes(5));
    $route = [$alias, 'run'];
    $inside = null;
    $loader = static function (string $name) use ($alias, $route, &$inside): void {
        if ($name === $alias) {
            class_alias(Handler::class, $alias);
            Reflection::clearReflectors();
            $inside = Reflection::callable($route);
        }
    };
    spl_autoload_register($loader);
    try {
        $outer = Reflection::$operation($route);
    } finally {
        spl_autoload_unregister($loader);
    }

    expect($inside)->toBeInstanceOf(ReflectionMethod::class)
        ->and($outer)->toBe($inside)
        ->and(Reflection::callable($route))->toBe($inside);
})->with(['reflect', 'callable', 'tryCallable']);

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

