<?php

declare(strict_types=1);

namespace Componenta\Reflection\Tests\Snapshot;

use Closure;
use Componenta\Reflection\ReflectorSnapshot;
use PropertyHookType;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionObject;
use ReflectionParameter;
use ReflectionProperty;

class Subject
{
    public string $value = 'original';
    public string $hook { get => 'hooked'; }

    public function instance(int $number): int { return $number; }

    public function scopedClosure(): Closure
    {
        return fn (int $number): int => $number;
    }

    public static function run(int &$number, string $label = 'label'): string
    {
        return $label;
    }
}

final class Child extends Subject {}

final class DerivedMethod extends ReflectionMethod
{
    public string $name {
        get => throw new \LogicException('A native snapshot must not read subclass property hooks.');
    }

    public function getName(): string { return 'unrelated'; }
}

final class DerivedParameter extends ReflectionParameter
{
    public function getPosition(): int { return 1; }
}

final class DerivedClass extends ReflectionClass
{
    public function getName(): string { return \stdClass::class; }
}

test('reconstructs independent native class, method, property and parameter declarations', function (): void {
    $class = new ReflectionClass(Subject::class);
    $method = new ReflectionMethod(Child::class, 'run');
    $property = new ReflectionProperty(Subject::class, 'value');
    $parameter = $method->getParameters()[0];

    $copies = [
        [$class, ReflectorSnapshot::classDeclaration($class)],
        [$method, ReflectorSnapshot::methodDeclaration($method, new ReflectionClass(Child::class))],
        [$property, ReflectorSnapshot::propertyDeclaration($property)],
        [$parameter, ReflectorSnapshot::parameterDeclaration($parameter)],
    ];
    foreach ($copies as [$source, $copy]) {
        expect($copy)->not->toBe($source)
            ->and(ReflectorSnapshot::sameDeclaration($source, $copy))->toBeTrue();
    }
    expect($copies[3][1]->isPassedByReference())->toBeTrue();
    $class->__construct(Child::class);
    expect($copies[0][1]->getName())->toBe(Subject::class)
        ->and(ReflectorSnapshot::sameDeclaration($class, $copies[0][1]))->toBeFalse();
});

test('uses native declaration identity rather than overridden reflector methods', function (): void {
    $method = new DerivedMethod(Subject::class, 'run');
    $parameter = new DerivedParameter([Subject::class, 'run'], 0);
    $class = new DerivedClass(Subject::class);

    expect(ReflectorSnapshot::methodDeclaration($method)->getName())->toBe('run')
        ->and(ReflectorSnapshot::parameterDeclaration($parameter)->getPosition())->toBe(0)
        ->and(ReflectorSnapshot::classDeclaration($class)->getName())->toBe(Subject::class)
        ->and(ReflectorSnapshot::sameDeclaration($method, new ReflectionMethod(Subject::class, 'run')))->toBeTrue();
});

test('copies hook declarations but does not invent dynamic property declarations', function (): void {
    $hook = new ReflectionProperty(Subject::class, 'hook')->getHook(PropertyHookType::Get);
    $copy = ReflectorSnapshot::methodDeclaration($hook);
    $object = new \stdClass();
    $object->dynamic = 1;
    $dynamic = new ReflectionProperty($object, 'dynamic');

    expect($copy)->not->toBe($hook)
        ->and($copy->getName())->toBe($hook->getName())
        ->and(ReflectorSnapshot::sameDeclaration($hook, $copy))->toBeTrue()
        ->and(ReflectorSnapshot::propertyDeclaration($dynamic))->toBeNull()
        ->and(ReflectorSnapshot::sameDeclaration($dynamic, $dynamic))->toBeFalse()
        ->and(ReflectorSnapshot::classDeclaration(new ReflectionObject($object))::class)->toBe(ReflectionClass::class);
});

test('preserves closure parameter declarations and does not claim identity for closure invocation methods', function (): void {
    // Pest binds test closures to a class. Use explicitly unscoped closures
    // here: PHP can expose scoped closure parameters through ReflectionMethod.
    $first = Closure::bind(static fn (int $number): int => $number, null, null);
    $second = Closure::bind(static fn (int $number): int => $number, null, null);
    $parameter = new ReflectionFunction($first)->getParameters()[0];
    $other = new ReflectionFunction($second)->getParameters()[0];
    $method = new ReflectionMethod($first, '__invoke');
    $invocationParameter = $method->getParameters()[0];
    $copy = ReflectorSnapshot::parameterDeclaration($invocationParameter);

    expect(ReflectorSnapshot::sameDeclaration($parameter, ReflectorSnapshot::parameterDeclaration($parameter)))->toBeTrue()
        ->and(ReflectorSnapshot::sameDeclaration($parameter, $other))->toBeFalse()
        ->and(ReflectorSnapshot::methodDeclaration($method))->toBeNull()
        ->and(ReflectorSnapshot::sameDeclaration($method, new ReflectionMethod($second, '__invoke')))->toBeFalse()
        ->and($copy->getName())->toBe('number')
        ->and((string) $copy->getType())->toBe('int');
});


test('does not conflate captured method parameter declarations from distinct receivers or called scopes', function (): void {
    $first = new Subject();
    $second = new Child();

    $left = new ReflectionFunction($first->instance(...))->getParameters()[0];
    $right = new ReflectionFunction($second->instance(...))->getParameters()[0];
    $copy = ReflectorSnapshot::parameterDeclaration($left);

    $leftMethod = $left->getDeclaringFunction();
    $rightMethod = $right->getDeclaringFunction();
    expect($leftMethod)->toBeInstanceOf(ReflectionMethod::class)
        ->and($leftMethod->isClosure())->toBeTrue()
        ->and($copy->getDeclaringFunction()->getClosureThis())->toBe($first)
        ->and(ReflectorSnapshot::methodDeclaration($leftMethod))->toBeNull()
        ->and(ReflectorSnapshot::sameDeclaration($leftMethod, $rightMethod))->toBeFalse()
        ->and(ReflectorSnapshot::sameDeclaration($left, $right))->toBeFalse()
        ->and(ReflectorSnapshot::sameDeclaration(new ReflectionMethod(Subject::class, 'instance'), $leftMethod))->toBeFalse();

    $base = new ReflectionFunction(Subject::run(...))->getParameters()[0];
    $child = new ReflectionFunction(Child::run(...))->getParameters()[0];
    $childCopy = ReflectorSnapshot::parameterDeclaration($child);

    expect($childCopy->getDeclaringFunction()->getClosureCalledClass()?->getName())->toBe(Child::class)
        ->and(ReflectorSnapshot::sameDeclaration($base, $child))->toBeFalse()
        ->and(ReflectorSnapshot::methodDeclaration($child->getDeclaringFunction()))->toBeNull();
});


test('preserves scoped anonymous closure metadata without claiming recoverable closure identity', function (): void {
    $subject = new Subject();
    $closure = $subject->scopedClosure();
    $parameter = new ReflectionFunction($closure)->getParameters()[0];
    $declaration = $parameter->getDeclaringFunction();
    $copy = ReflectorSnapshot::parameterDeclaration($parameter);

    expect($declaration)->toBeInstanceOf(ReflectionMethod::class)
        ->and($declaration->isClosure())->toBeTrue()
        ->and($copy->getName())->toBe('number')
        ->and((string) $copy->getType())->toBe('int')
        ->and($copy->getDeclaringFunction()->getClosureThis())->toBe($subject)
        ->and(ReflectorSnapshot::methodDeclaration($declaration))->toBeNull()
        ->and(ReflectorSnapshot::sameDeclaration($parameter, $copy))->toBeFalse();
});


class StaticLookupBase
{
    public static function called(): string { return static::class; }
}

final class StaticLookupChild extends StaticLookupBase {}
final class StaticLookupUnrelated
{
    public static function called(): string { return static::class; }
}

test('explicit lookup class retains late static binding without changing declaration identity', function (): void {
    $source = new ReflectionMethod(StaticLookupChild::class, 'called');
    $declaration = ReflectorSnapshot::methodDeclaration($source);
    $withLookup = ReflectorSnapshot::methodDeclaration($source, new ReflectionClass(StaticLookupChild::class));
    $unrelated = ReflectorSnapshot::methodDeclaration($source, new ReflectionClass(StaticLookupUnrelated::class));

    expect($source->invoke(null))->toBe(StaticLookupChild::class)
        ->and($declaration->invoke(null))->toBe(StaticLookupBase::class)
        ->and($withLookup->invoke(null))->toBe(StaticLookupChild::class)
        ->and($unrelated->invoke(null))->toBe(StaticLookupBase::class)
        ->and(ReflectorSnapshot::sameDeclaration($source, $withLookup))->toBeTrue()
        ->and(ReflectorSnapshot::sameDeclaration($source, $declaration))->toBeTrue();
});


test('unset native reflector properties do not change declaration identity or reconstruction', function (): void {
    $class = new ReflectionClass(Subject::class);
    $method = new ReflectionMethod(Subject::class, 'run');
    $property = new ReflectionProperty(Subject::class, 'value');
    $classCopy = ReflectorSnapshot::classDeclaration($class);
    $methodCopy = ReflectorSnapshot::methodDeclaration($method);
    $propertyCopy = ReflectorSnapshot::propertyDeclaration($property);

    unset($method->name, $property->class);
    expect(ReflectorSnapshot::methodDeclaration($method)?->getName())->toBe('run')
        ->and(ReflectorSnapshot::propertyDeclaration($property)?->getDeclaringClass()->getName())->toBe(Subject::class);

    unset($class->name, $method->class, $property->name);
    expect(ReflectorSnapshot::sameDeclaration($class, $classCopy))->toBeTrue()
        ->and(ReflectorSnapshot::sameDeclaration($classCopy, $class))->toBeTrue()
        ->and(ReflectorSnapshot::classDeclaration($class)->getName())->toBe(Subject::class)
        ->and(ReflectorSnapshot::sameDeclaration($method, $methodCopy))->toBeTrue()
        ->and(ReflectorSnapshot::sameDeclaration($methodCopy, $method))->toBeTrue()
        ->and(ReflectorSnapshot::methodDeclaration($method)->getName())->toBe('run')
        ->and(ReflectorSnapshot::sameDeclaration($property, $propertyCopy))->toBeTrue()
        ->and(ReflectorSnapshot::sameDeclaration($propertyCopy, $property))->toBeTrue()
        ->and(ReflectorSnapshot::propertyDeclaration($property)->getName())->toBe('value');
});

test('unset closure invocation metadata does not manufacture a reconstructable declaration', function (): void {
    $closure = static fn (int $value): int => $value;
    $source = new ReflectionMethod($closure, '__invoke');
    unset($source->class, $source->name);

    expect(ReflectorSnapshot::methodDeclaration($source))->toBeNull()
        ->and(ReflectorSnapshot::sameDeclaration($source, new ReflectionMethod($closure, '__invoke')))->toBeFalse();
});


trait SnapshotHookTrait
{
    public string $traitProperty = 'trait';
    public string $virtual { get => $this->traitProperty; }
    private function privateMethod(): string { return 'private'; }
}

class SnapshotHookParent
{
    use SnapshotHookTrait;
}

final class SnapshotHookChild extends SnapshotHookParent
{
    public string $virtual { get => 'child'; }
}

test('native snapshot constructors preserve anonymous class, trait and inherited declarations', function (): void {
    $anonymous = new class extends SnapshotHookParent {
        public function own(): string { return 'anonymous'; }
    };
    $class = new ReflectionClass($anonymous);
    $method = $class->getMethod('own');
    $property = $class->getProperty('traitProperty');
    $private = new ReflectionMethod(SnapshotHookParent::class, 'privateMethod');
    $hook = new ReflectionProperty(SnapshotHookChild::class, 'virtual')->getHook(PropertyHookType::Get);

    foreach ([$method, $private, $hook] as $original) {
        $copy = ReflectorSnapshot::methodDeclaration($original);
        expect($copy)->not->toBe($original)
            ->and(ReflectorSnapshot::sameDeclaration($original, $copy))->toBeTrue()
            ->and($copy->getDeclaringClass()->getName())->toBe($original->getDeclaringClass()->getName())
            ->and((string) $copy)->toBe((string) $original);
    }

    $copy = ReflectorSnapshot::propertyDeclaration($property);
    expect($copy)->not->toBe($property)
        ->and(ReflectorSnapshot::sameDeclaration($property, $copy))->toBeTrue()
        ->and($copy->getDeclaringClass()->getName())->toBe(SnapshotHookParent::class)
        ->and($copy->getValue($anonymous))->toBe('trait');
});

test('native lookup optimization never selects an overridden method or property hook', function (): void {
    $parent = new ReflectionProperty(SnapshotHookParent::class, 'virtual')->getHook(PropertyHookType::Get);
    $child = new ReflectionProperty(SnapshotHookChild::class, 'virtual')->getHook(PropertyHookType::Get);
    $lookup = new ReflectionClass(SnapshotHookChild::class);

    $copy = ReflectorSnapshot::methodDeclaration($parent, $lookup);
    expect(ReflectorSnapshot::sameDeclaration($parent, $copy))->toBeTrue()
        ->and(ReflectorSnapshot::sameDeclaration($child, $copy))->toBeFalse()
        ->and($copy->invoke(new SnapshotHookChild()))->toBe('trait');
});

#[\Attribute(\Attribute::TARGET_PARAMETER)]
final class WideParameterMarker {}

function wideFunction(
    int $first,
    string $second,
    ?object $third,
    #[WideParameterMarker] int &$fourth,
    object $fifth = new \stdClass(),
    string ...$rest,
): void {}

trait WideSnapshotTrait
{
    public static function wide(
        int $first,
        string $second,
        ?object $third,
        #[WideParameterMarker] int &$fourth,
        object $fifth = new \stdClass(),
        string ...$rest,
    ): string {
        return static::class;
    }
}

class WideSnapshotParent
{
    use WideSnapshotTrait { wide as private alternate; }
}

final class WideSnapshotChild extends WideSnapshotParent {}

test('wide named parameter snapshots preserve native metadata and declaration scope', function (): void {
    $anonymous = new class {
        use WideSnapshotTrait;
    };
    $functions = [
        new ReflectionFunction(__NAMESPACE__ . '\\wideFunction'),
        new ReflectionMethod(WideSnapshotChild::class, 'wide'),
        new ReflectionMethod(WideSnapshotParent::class, 'alternate'),
        new ReflectionMethod(WideSnapshotTrait::class, 'wide'),
        new ReflectionMethod($anonymous, 'wide'),
    ];
    foreach ($functions as $function) {
        foreach ($function->getParameters() as $source) {
            $declaration = $source->getDeclaringFunction();
            $expected = $declaration->getParameters()[$source->getPosition()];
            $copy = ReflectorSnapshot::parameterDeclaration($source);
            expect($copy)->not->toBe($source)
                ->and(ReflectorSnapshot::sameDeclaration($source, $copy))->toBeTrue()
                ->and((string) $copy)->toBe((string) $expected)
                ->and((string) $copy->getDeclaringFunction())->toBe((string) $declaration)
                ->and($copy->getAttributes(WideParameterMarker::class) !== [])->toBe($expected->getAttributes(WideParameterMarker::class) !== []);
            if ($copy->isDefaultValueAvailable()) {
                expect($copy->getDefaultValue())->toEqual($expected->getDefaultValue())
                    ->and($copy->getDefaultValue())->not->toBe($copy->getDefaultValue());
            }
        }
    }

    $parameter = new DerivedParameter([WideSnapshotParent::class, 'wide'], 3);
    expect(ReflectorSnapshot::parameterDeclaration($parameter)->getPosition())->toBe(3);
});

test('wide captured closures retain their receiver and called class', function (): void {
    $closure = WideSnapshotChild::wide(...);
    $source = new ReflectionFunction($closure)->getParameters()[3];
    $copy = ReflectorSnapshot::parameterDeclaration($source);
    expect($copy->isPassedByReference())->toBeTrue()
        ->and($copy->getDeclaringFunction()->getClosureCalledClass()?->getName())->toBe(WideSnapshotChild::class)
        ->and($copy->getAttributes(WideParameterMarker::class))->toHaveCount(1);

    $receiver = new class {
        public function run($a, $b, $c, $d, $e, $f): object { return $this; }
    };
    $source = new ReflectionFunction($receiver->run(...))->getParameters()[5];
    expect(ReflectorSnapshot::parameterDeclaration($source)->getDeclaringFunction()->getClosureThis())->toBe($receiver);
});

final class DerivedProperty extends ReflectionProperty
{
    public function getName(): string { return 'unrelated'; }
    public function getDeclaringClass(): ReflectionClass { return new ReflectionClass(\stdClass::class); }
    public function isDefault(): bool { return !parent::isDefault(); }
}

final class OtherDeclaration
{
    public string $value = 'other';
    public static function run(int &$number, string $label = 'label'): string { return $label; }
}

function firstNamed(int $value, int $other = 0): int { return $value; }
function secondNamed(int $value, int $other = 0): int { return $value; }

/**
 * Each group is assigned by the fixture declaration, not by the implementation.
 * Null identity means that the native declaration cannot be reconstructed.
 *
 * @param list<array{ReflectionClass|ReflectionMethod|ReflectionProperty|ReflectionParameter, ?string}> $declarations
 */
function assertDeclarationIdentity(array $declarations): void
{
    foreach ($declarations as $leftIndex => [$left, $leftIdentity]) {
        foreach ($declarations as $rightIndex => [$right, $rightIdentity]) {
            expect(ReflectorSnapshot::sameDeclaration($left, $right))
                ->toBe($leftIdentity !== null && $leftIdentity === $rightIdentity,
                    sprintf('declarations %d (%s) and %d (%s)', $leftIndex, $leftIdentity ?? 'unknown', $rightIndex, $rightIdentity ?? 'unknown'));
        }
    }
}

test('class identity ignores subclass readers but distinguishes different native declarations', function (): void {
    $subject = new Subject();
    $child = new Child();
    assertDeclarationIdentity([
        [new ReflectionClass(Subject::class), 'subject'],
        [new ReflectionObject($subject), 'subject'],
        [new DerivedClass(Subject::class), 'subject'],
        [new ReflectionClass(Child::class), 'child'],
        [new ReflectionObject($child), 'child'],
        [new DerivedClass(Child::class), 'child'],
        [new ReflectionClass(\stdClass::class), 'std'],
    ]);

    expect(ReflectorSnapshot::classDeclaration(new ReflectionObject($child))->getName())->toBe(Child::class)
        ->and(ReflectorSnapshot::classDeclaration(new DerivedClass(Child::class))->getName())->toBe(Child::class);
});

test('method identity distinguishes owners names and instance-specific captures in both directions', function (): void {
    $closure = static fn (int $value): int => $value;
    assertDeclarationIdentity([
        [new ReflectionMethod(Subject::class, 'run'), 'subject-run'],
        [new ReflectionMethod(Child::class, 'RUN'), 'subject-run'],
        [new DerivedMethod(Subject::class, 'run'), 'subject-run'],
        [new DerivedMethod(Child::class, 'run'), 'subject-run'],
        [new ReflectionMethod(Subject::class, 'instance'), 'subject-instance'],
        [new DerivedMethod(Subject::class, 'instance'), 'subject-instance'],
        [new ReflectionMethod(OtherDeclaration::class, 'run'), 'other-run'],
        [new DerivedMethod(OtherDeclaration::class, 'run'), 'other-run'],
        [new ReflectionMethod($closure, '__invoke'), null],
        [new DerivedMethod($closure, '__invoke'), null],
    ]);

    expect(ReflectorSnapshot::methodDeclaration(new DerivedMethod($closure, '__invoke')))->toBeNull()
        ->and(ReflectorSnapshot::methodDeclaration(new ReflectionMethod(StaticLookupChild::class, 'called'), new DerivedClass(StaticLookupChild::class))->invoke(null))
        ->toBe(StaticLookupChild::class);
});

test('property identity distinguishes native declarations from dynamic properties despite overridden readers', function (): void {
    $dynamicOwner = new \stdClass();
    $dynamicOwner->value = 'dynamic';
    assertDeclarationIdentity([
        [new ReflectionProperty(Subject::class, 'value'), 'subject-value'],
        [new ReflectionProperty(Child::class, 'value'), 'subject-value'],
        [new DerivedProperty(Subject::class, 'value'), 'subject-value'],
        [new DerivedProperty(Child::class, 'value'), 'subject-value'],
        [new ReflectionProperty(Subject::class, 'hook'), 'subject-hook'],
        [new DerivedProperty(Subject::class, 'hook'), 'subject-hook'],
        [new ReflectionProperty(OtherDeclaration::class, 'value'), 'other-value'],
        [new DerivedProperty(OtherDeclaration::class, 'value'), 'other-value'],
        [new ReflectionProperty($dynamicOwner, 'value'), null],
        [new DerivedProperty($dynamicOwner, 'value'), null],
    ]);

    $copy = ReflectorSnapshot::propertyDeclaration(new DerivedProperty(Subject::class, 'value'));
    expect($copy)->toBeInstanceOf(ReflectionProperty::class)
        ->and($copy->getName())->toBe('value')
        ->and($copy->getDeclaringClass()->getName())->toBe(Subject::class)
        ->and($copy->getValue(new Subject()))->toBe('original')
        ->and(ReflectorSnapshot::propertyDeclaration(new DerivedProperty($dynamicOwner, 'value')))->toBeNull();
});

test('parameter identity distinguishes positions functions methods and native closure instances', function (): void {
    $first = __NAMESPACE__ . '\\firstNamed';
    $second = __NAMESPACE__ . '\\secondNamed';
    $closure = Closure::bind(static fn (int $value, int $other = 0): int => $value, null, null);
    $anotherClosure = Closure::bind(static fn (int $value, int $other = 0): int => $value, null, null);
    assertDeclarationIdentity([
        [new ReflectionParameter($first, 0), 'first-0'],
        [new DerivedParameter($first, 0), 'first-0'],
        [new ReflectionParameter($first, 1), 'first-1'],
        [new DerivedParameter($first, 1), 'first-1'],
        [new ReflectionParameter($second, 0), 'second-0'],
        [new DerivedParameter($second, 0), 'second-0'],
        [new ReflectionParameter([Subject::class, 'run'], 0), 'run-0'],
        [new DerivedParameter([Child::class, 'run'], 0), 'run-0'],
        [new ReflectionParameter([Subject::class, 'run'], 1), 'run-1'],
        [new DerivedParameter([Subject::class, 'run'], 1), 'run-1'],
        [new ReflectionParameter([OtherDeclaration::class, 'run'], 0), 'other-run-0'],
        [new ReflectionParameter($closure, 0), 'closure-0'],
        [new ReflectionParameter($closure, 0), 'closure-0'],
        [new ReflectionParameter($closure, 1), 'closure-1'],
        [new ReflectionParameter($anotherClosure, 0), 'other-closure-0'],
    ]);
});

test('different reflector kinds never identify the same declaration', function (): void {
    assertDeclarationIdentity([
        [new ReflectionClass(Subject::class), 'class'],
        [new DerivedClass(Subject::class), 'class'],
        [new ReflectionMethod(Subject::class, 'run'), 'method'],
        [new DerivedMethod(Subject::class, 'run'), 'method'],
        [new ReflectionProperty(Subject::class, 'value'), 'property'],
        [new DerivedProperty(Subject::class, 'value'), 'property'],
        [new ReflectionParameter([Subject::class, 'run'], 0), 'parameter'],
        [new DerivedParameter([Subject::class, 'run'], 0), 'parameter'],
    ]);
});

