<?php

declare(strict_types=1);

namespace Componenta\Reflection\Tests;

use Attribute;
use Componenta\Reflection\Reflection;
use LogicException;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionObject;
use RuntimeException;
use WeakReference;

beforeEach(function (): void {
    CountingAttribute::$constructed = 0;
    TestAttribute::$constructed = 0;
});

test('reads and filters metadata through the public API', function (): void {
    $reflector = new ReflectionClass(AnnotatedClass::class);

    $all = Reflection::getMetadata($reflector);
    $filtered = Reflection::getMetadata($reflector, TestAttribute::class);

    expect($all)
        ->toHaveCount(2)
        ->and($all[0])->toBeInstanceOf(TestAttribute::class)
        ->and($all[1])->toBeInstanceOf(AnotherAttribute::class)
        ->and($filtered)->toHaveCount(1)
        ->and($filtered[0]->value)->toBe('class-level');
});

test('returns null when metadata is absent', function (): void {
    $reflector = new ReflectionClass(PlainClass::class);

    expect(Reflection::getMetadata($reflector, TestAttribute::class))->toBeNull()
        ->and(Reflection::getFirstMetadata($reflector, TestAttribute::class))->toBeNull()
        ->and(Reflection::hasMetadata($reflector, TestAttribute::class))->toBeFalse();
});

test('hasMetadata does not instantiate attributes', function (): void {
    $reflector = new ReflectionClass(CountingAnnotatedClass::class);

    expect(Reflection::hasMetadata($reflector, CountingAttribute::class))->toBeTrue()
        ->and(CountingAttribute::$constructed)->toBe(0);

    expect(Reflection::getFirstMetadata($reflector, CountingAttribute::class))
        ->toBeInstanceOf(CountingAttribute::class)
        ->and(CountingAttribute::$constructed)->toBe(1);
});

test('metadata calls return fresh attribute instances', function (): void {
    $reflector = new ReflectionClass(AnnotatedClass::class);

    $first = Reflection::getFirstMetadata($reflector, TestAttribute::class);
    $first->value = 'mutated';
    $second = Reflection::getFirstMetadata($reflector, TestAttribute::class);

    expect($second)
        ->not->toBe($first)
        ->and($second->value)->toBe('class-level');
});

test('supports ReflectionClassConstant metadata directly', function (): void {
    $constant = (new ReflectionClass(AnnotatedClass::class))->getReflectionConstant('STATUS');

    expect($constant)->not->toBeFalse();

    $metadata = Reflection::getMetadata($constant, TestAttribute::class);

    expect($metadata)
        ->toHaveCount(1)
        ->and($metadata[0]->value)->toBe('constant-level');
});

test('reflect chooses the appropriate native reflector', function (): void {
    $closure = static fn (): string => 'ok';
    $object = new PlainClass();

    expect(Reflection::reflect($closure))->toBeInstanceOf(ReflectionFunction::class)
        ->and(Reflection::reflect($object))->toBeInstanceOf(ReflectionObject::class)
        ->and(Reflection::reflect(PlainClass::class))->toBeInstanceOf(ReflectionClass::class)
        ->and(Reflection::reflect(123))->toBeNull();
});

test('caches class function method closure and object reflectors independently', function (): void {
    $closure = static function (): void {};
    $object = new AnnotatedClass();

    $class = Reflection::class(AnnotatedClass::class);
    $function = Reflection::callable(__NAMESPACE__ . '\\sharedFunction');
    $method = Reflection::callable([AnnotatedClass::class, 'staticMethod']);
    $closureReflection = Reflection::callable($closure);
    $objectReflection = Reflection::object($object);

    expect($class)->toBeInstanceOf(ReflectionClass::class)
        ->and($class)->toBe(Reflection::class(AnnotatedClass::class))
        ->and($function)->toBeInstanceOf(ReflectionFunction::class)
        ->and($function)->toBe(Reflection::callable(__NAMESPACE__ . '\\sharedFunction'))
        ->and($method)->toBeInstanceOf(ReflectionMethod::class)
        ->and($method)->toBe(Reflection::callable([AnnotatedClass::class, 'staticMethod']))
        ->and($closureReflection)->toBeInstanceOf(ReflectionFunction::class)
        ->and($closureReflection)->toBe(Reflection::callable($closure))
        ->and($objectReflection)->toBeInstanceOf(ReflectionObject::class)
        ->and($objectReflection)->toBe(Reflection::object($object));
});

test('shared reflector handles keep the originally selected declaration', function (): void {
    $class = Reflection::class(AnnotatedClass::class);
    $method = Reflection::callable([AnnotatedClass::class, 'staticMethod']);
    $name = __NAMESPACE__ . '\\sharedFunction';
    $function = Reflection::callable($name);
    $object = new AnnotatedClass();
    $objectReflection = Reflection::object($object);
    $closure = static fn (): string => 'original';
    $closureReflection = Reflection::callable($closure);
    if ($class === null || !$method instanceof ReflectionMethod || !$function instanceof ReflectionFunction || !$closureReflection instanceof ReflectionFunction) {
        throw new LogicException('Expected native reflector types for the original subjects.');
    }

    expect(fn () => $class->__construct(PlainClass::class))->toThrow(LogicException::class)
        ->and(fn () => $method->__construct(AnnotatedClass::class, 'annotatedMethod'))->toThrow(LogicException::class)
        ->and(fn () => $function->__construct('strlen'))->toThrow(LogicException::class)
        ->and(fn () => $objectReflection->__construct(new PlainClass()))->toThrow(LogicException::class)
        ->and(fn () => $closureReflection->__construct(static fn (): string => 'other'))->toThrow(LogicException::class);

    expect(Reflection::class(AnnotatedClass::class))->toBe($class)
        ->and($class->getName())->toBe(AnnotatedClass::class)
        ->and($method->getName())->toBe('staticMethod')
        ->and($function->getName())->toBe($name)
        ->and($objectReflection->getName())->toBe(AnnotatedClass::class)
        ->and($closureReflection->invoke())->toBe('original');
});

test('metadata follows the current declaration of a caller owned reflector', function (): void {
    $reflection = new ReflectionClass(AnnotatedClass::class);
    expect(Reflection::getFirstMetadata($reflection, TestAttribute::class))->toBeInstanceOf(TestAttribute::class);

    $reflection->__construct(PlainClass::class);

    expect(Reflection::getMetadata($reflection, TestAttribute::class))->toBeNull()
        ->and(Reflection::hasMetadata($reflection, TestAttribute::class))->toBeFalse();
});

test('closure callable and object reflection cannot poison each other', function (): void {
    $closure = static function (): void {};

    $objectReflection = Reflection::object($closure);
    $callableReflection = Reflection::callable($closure);

    expect($objectReflection)->toBeInstanceOf(ReflectionObject::class)
        ->and($callableReflection)->toBeInstanceOf(ReflectionFunction::class)
        ->and(Reflection::object($closure))->toBe($objectReflection)
        ->and(Reflection::callable($closure))->toBe($callableReflection);
});

test('a class and function with the same FQN use separate caches', function (): void {
    $classReflection = Reflection::class(SharedSymbol::class);
    $functionReflection = Reflection::callable(__NAMESPACE__ . '\\SharedSymbol');

    expect($classReflection)->toBeInstanceOf(ReflectionClass::class)
        ->and($functionReflection)->toBeInstanceOf(ReflectionFunction::class)
        ->and($classReflection->getName())->toBe(SharedSymbol::class)
        ->and($functionReflection->getName())->toBe(__NAMESPACE__ . '\\SharedSymbol')
        ->and(Reflection::class(SharedSymbol::class))->toBe($classReflection)
        ->and(Reflection::callable(__NAMESPACE__ . '\\SharedSymbol'))->toBe($functionReflection);
});

test('invokable callable reflection does not collide with class reflection', function (): void {
    $invokable = new InvokableClass();

    $method = Reflection::callable($invokable);
    $class = Reflection::class(InvokableClass::class);

    expect($method)->toBeInstanceOf(ReflectionMethod::class)
        ->and($method->getName())->toBe('__invoke')
        ->and($method->getDeclaringClass()->getName())->toBe(InvokableClass::class)
        ->and($class)->toBeInstanceOf(ReflectionClass::class)
        ->and($class->getName())->toBe(InvokableClass::class)
        ->and(Reflection::callable($invokable))->toBe($method)
        ->and(Reflection::class(InvokableClass::class))->toBe($class);
});

test('object and closure caches do not keep user objects alive', function (): void {
    $gcEnabled = gc_enabled();
    gc_disable();
    try {
        $object = new PlainClass();
        $capture = new PlainClass();
        $closure = static fn (): PlainClass => $capture;
        $objectReference = WeakReference::create($object);
        $closureReference = WeakReference::create($closure);
        $captureReference = WeakReference::create($capture);

        Reflection::object($object);
        Reflection::callable($closure);

        unset($object, $closure, $capture);

        expect($objectReference->get())->toBeNull()
            ->and($closureReference->get())->toBeNull()
            ->and($captureReference->get())->toBeNull();
    } finally {
        if ($gcEnabled) {
            gc_enable();
        }
    }
});

test('missing classes return null but autoloader failures propagate', function (): void {
    expect(Reflection::class(__NAMESPACE__ . '\\DefinitelyMissingClass'))->toBeNull();

    $class = __NAMESPACE__ . '\\BrokenAutoloadClass';
    $loader = static function (string $candidate) use ($class): void {
        if ($candidate === $class) {
            throw new RuntimeException('autoload exploded');
        }
    };

    spl_autoload_register($loader);
    try {
        expect(static fn () => Reflection::class($class))
            ->toThrow(RuntimeException::class, 'autoload exploded');
    } finally {
        spl_autoload_unregister($loader);
    }
});

test('clearReflectors drops strong caches', function (): void {
    $read = static function (): array {
        $class = Reflection::class(PlainClass::class);
        $function = Reflection::callable(__NAMESPACE__ . '\\sharedFunction');
        $method = Reflection::callable([AnnotatedClass::class, 'staticMethod']);

        expect($class)->toBeInstanceOf(ReflectionClass::class)
            ->and($class->getName())->toBe(PlainClass::class)
            ->and($function)->toBeInstanceOf(ReflectionFunction::class)
            ->and($function->getName())->toBe(__NAMESPACE__ . '\\sharedFunction')
            ->and($method)->toBeInstanceOf(ReflectionMethod::class)
            ->and($method->getDeclaringClass()->getName())->toBe(AnnotatedClass::class)
            ->and($method->getName())->toBe('staticMethod');

        return [$class, $function, $method];
    };

    $references = array_map(WeakReference::create(...), $read());
    $before = $read();
    foreach ($references as $index => $reference) {
        expect($reference->get())->toBe($before[$index]);
    }

    Reflection::clearReflectors();

    foreach ($read() as $index => $reflector) {
        expect($reflector)->not->toBe($before[$index]);
    }
});

test('deep metadata uses unambiguous paths and includes property hooks', function (): void {
    $metadata = Reflection::getDeepMetadata(
        new ReflectionClass(AnnotatedClass::class),
        TestAttribute::class,
    );

    expect($metadata)
        ->toHaveKey(AnnotatedClass::class)
        ->toHaveKey(AnnotatedClass::class . '::annotatedMethod()')
        ->toHaveKey(AnnotatedClass::class . '::$name')
        ->toHaveKey(AnnotatedClass::class . '::$hooked::get()')
        ->toHaveKey(AnnotatedClass::class . '::$hooked::set()')
        ->toHaveKey(AnnotatedClass::class . '::STATUS')
        ->and($metadata[AnnotatedClass::class . '::$hooked::get()'][0]->value)->toBe('hook-get')
        ->and($metadata[AnnotatedClass::class . '::$hooked::set()'][0]->value)->toBe('hook-set');
});

test('method and constant metadata with the same name do not overwrite each other', function (): void {
    $metadata = Reflection::getDeepMetadata(
        new ReflectionClass(CollisionAnnotatedClass::class),
        TestAttribute::class,
    );

    expect($metadata[CollisionAnnotatedClass::class . '::STATUS()'][0]->value)->toBe('method')
        ->and($metadata[CollisionAnnotatedClass::class . '::STATUS'][0]->value)->toBe('constant');
});

test('deep existence checks do not instantiate attributes', function (): void {
    $reflector = new ReflectionClass(DeepCountingAnnotatedClass::class);

    expect(Reflection::hasDeepMetadata($reflector, CountingAttribute::class))->toBeTrue()
        ->and(CountingAttribute::$constructed)->toBe(0);
});

test('first deep metadata stops after the first matching attribute', function (): void {
    $attribute = Reflection::getFirstDeepMetadata(
        new ReflectionClass(AnnotatedClass::class),
        TestAttribute::class,
    );

    expect($attribute)
        ->toBeInstanceOf(TestAttribute::class)
        ->and($attribute->value)->toBe('class-level')
        ->and(TestAttribute::$constructed)->toBe(1);
});

function sharedFunction(): void {}
function SharedSymbol(): void {}

#[Attribute(Attribute::TARGET_ALL | Attribute::IS_REPEATABLE)]
final class TestAttribute
{
    public static int $constructed = 0;

    public function __construct(public string $value = 'default')
    {
        ++self::$constructed;
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
final class AnotherAttribute
{
    public function __construct(public readonly int $priority = 0) {}
}

#[Attribute(Attribute::TARGET_ALL)]
final class CountingAttribute
{
    public static int $constructed = 0;

    public function __construct()
    {
        ++self::$constructed;
    }
}

#[TestAttribute('class-level')]
#[AnotherAttribute(priority: 10)]
final class AnnotatedClass
{
    #[TestAttribute('constant-level')]
    public const STATUS = 'active';

    #[TestAttribute('property-level')]
    public string $name = '';

    public string $hooked = '' {
        #[TestAttribute('hook-get')]
        get => $this->hooked;

        #[TestAttribute('hook-set')]
        set => $value;
    }

    #[TestAttribute('method-level')]
    public function annotatedMethod(): void {}

    public static function staticMethod(): void {}
}

final class PlainClass {}

final class InvokableClass
{
    public function __invoke(): string
    {
        return 'invoked';
    }
}

final class SharedSymbol {}

#[CountingAttribute]
final class CountingAnnotatedClass {}

final class DeepCountingAnnotatedClass
{
    #[CountingAttribute]
    public function annotated(): void {}
}

final class CollisionAnnotatedClass
{
    #[TestAttribute('constant')]
    public const STATUS = 'active';

    #[TestAttribute('method')]
    public function STATUS(): void {}
}
