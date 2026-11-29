<?php

declare(strict_types=1);

namespace Componenta\Reflection\Tests\DeepIndex;

use Attribute;
use Componenta\Reflection\Reflection;
use ReflectionClass;
use ReflectionObject;
use WeakReference;

#[Attribute(Attribute::TARGET_ALL | Attribute::IS_REPEATABLE)]
final class Flag
{
    public static int $constructed = 0;
    public function __construct(public string $value)
    {
        ++self::$constructed;
    }
}

#[Attribute(Attribute::TARGET_ALL)]
final class Other
{
    public function __construct(public string $value) {}
}

class ParentSubject
{
    #[Flag('parent')]
    public function inherited(): void {}
}

#[Flag('class-1'), Other('class-other'), Flag('class-2')]
final class Subject extends ParentSubject
{
    #[Flag('method'), Other('method-other')]
    public function run(): void {}

    #[Flag('property')]
    public string $value = '';

    public string $hook {
        #[Flag('get')]
        get => 'value';
    }

    #[Flag('constant')]
    public const VALUE = 1;
}

function shape(array $metadata): array
{
    return array_map(
        static fn (array $attributes): array => array_map(
            static fn (object $attribute): array => [$attribute::class, $attribute->value],
            $attributes,
        ),
        $metadata,
    );
}

test('indexed deep metadata preserves native filtering order and independent instances', function (): void {
    Reflection::clearReflectors();
    $cached = Reflection::class(Subject::class);
    $native = new ReflectionClass(Subject::class);
    Flag::$constructed = 0;
    expect(Reflection::hasDeepMetadata($cached, Flag::class))->toBeTrue()
        ->and(Flag::$constructed)->toBe(0);
    $first = Reflection::getFirstDeepMetadata($cached, Flag::class);
    expect($first->value)->toBe('class-1')
        ->and(Flag::$constructed)->toBe(1);
    $alias = __NAMESPACE__ . '\\FlagAlias';
    class_alias(Flag::class, $alias);
    $expectedFlags = [
        Subject::class => [[Flag::class, 'class-1'], [Flag::class, 'class-2']],
        Subject::class . '::run()' => [[Flag::class, 'method']],
        Subject::class . '::inherited()' => [[Flag::class, 'parent']],
        Subject::class . '::$value' => [[Flag::class, 'property']],
        Subject::class . '::$hook::get()' => [[Flag::class, 'get']],
        Subject::class . '::VALUE' => [[Flag::class, 'constant']],
    ];
    foreach ([$cached, $native] as $reflector) {
        expect(shape(Reflection::getDeepMetadata($reflector, Flag::class)))->toEqual($expectedFlags);
    }
    foreach ([null, Flag::class, strtolower(Flag::class), Other::class, $alias, '\\' . Flag::class, ''] as $name) {
        expect(shape(Reflection::getDeepMetadata($cached, $name)))
            ->toBe(shape(Reflection::getDeepMetadata($native, $name)));
    }

    $first->value = 'modified';
    $a = Reflection::getDeepMetadata($cached, Flag::class);
    $b = Reflection::getDeepMetadata($cached, Flag::class);
    expect($a[Subject::class][0]->value)->toBe('class-1')
        ->and($a[Subject::class][0])->not->toBe($b[Subject::class][0])
        ->and(Reflection::getFirstDeepMetadata($cached, Flag::class)->value)->toBe('class-1');
    Reflection::clearReflectors();
    expect(shape(Reflection::getDeepMetadata($cached)))->toBe(shape(Reflection::getDeepMetadata($native)));
});

#[Attribute(Attribute::TARGET_ALL)]
final class ClearOnConstruct
{
    public static int $calls = 0;
    public function __construct(public string $value)
    {
        ++self::$calls;
        Reflection::clearReflectors();
    }
}

#[ClearOnConstruct('class')]
final class Reentrant
{
    #[ClearOnConstruct('method')]
    public function handle(): void {}
}

test('index publishes definitions before constructors and survives cache clearing during instantiation', function (): void {
    $cached = Reflection::class(Reentrant::class);
    ClearOnConstruct::$calls = 0;
    expect(Reflection::hasDeepMetadata($cached, ClearOnConstruct::class))->toBeTrue()
        ->and(ClearOnConstruct::$calls)->toBe(0);
    $result = Reflection::getDeepMetadata($cached, ClearOnConstruct::class);
    expect(array_keys($result))->toBe([Reentrant::class, Reentrant::class . '::handle()'])
        ->and(ClearOnConstruct::$calls)->toBe(2)
        ->and($result[Reentrant::class . '::handle()'][0]->value)->toBe('method');
    expect(Reflection::getFirstDeepMetadata($cached, ClearOnConstruct::class)->value)->toBe('class');
});

test('deep metadata indexes do not retain class reflectors after clearing', function (): void {
    $cached = Reflection::class(Subject::class);
    $weak = WeakReference::create($cached);
    Reflection::getDeepMetadata($cached);
    for ($i = 0; $i < 128; ++$i) {
        expect(Reflection::hasDeepMetadata($cached, 'MissingFlag' . $i))->toBeFalse();
    }
    Reflection::clearReflectors();
    unset($cached);
    gc_collect_cycles();
    expect($weak->get())->toBeNull();
});

test('borrowed class and object reflectors continue to follow the selected declaration', function (): void {
    $native = new ReflectionClass(Subject::class);
    expect(Reflection::hasDeepMetadata($native, Flag::class))->toBeTrue();
    $native->__construct(Reentrant::class);
    expect(Reflection::hasDeepMetadata($native, Flag::class))->toBeFalse()
        ->and(Reflection::hasDeepMetadata($native, ClearOnConstruct::class))->toBeTrue();

    $object = new Subject();
    $reflector = Reflection::object($object);
    expect(shape(Reflection::getDeepMetadata($reflector, Flag::class)))
        ->toBe(shape(Reflection::getDeepMetadata(new ReflectionObject($object), Flag::class)));
});


test('short deep lookups promote to a bounded declaration index and release an otherwise unowned reflector', function (): void {
    Reflection::clearReflectors();
    $cached = new \Componenta\Reflection\Internal\CachedClassReflection(Subject::class);
    $weak = WeakReference::create($cached);
    $indexProperty = new \ReflectionProperty(\Componenta\Reflection\Internal\DeepMetadataIndex::class, 'indexes');
    for ($i = 0; $i < 16; ++$i) {
        expect(Reflection::hasDeepMetadata($cached, 'MissingShortFlag' . $i))->toBeFalse();
    }
    $indexes = $indexProperty->getValue();
    $index = $indexes[$cached];
    $first = new \ReflectionProperty($index, 'first');
    $all = new \ReflectionProperty($index, 'all');
    $names = new \ReflectionProperty($index, 'byName');
    expect(count($first->getValue($index)))->toBe(16)
        ->and($all->getValue($index))->toBeNull()
        ->and(Reflection::hasDeepMetadata($cached, 'missingshortflag0'))->toBeFalse()
        ->and($all->getValue($index))->toBeNull();

    expect(Reflection::hasDeepMetadata($cached, Flag::class))->toBeTrue()
        ->and(Reflection::getFirstDeepMetadata($cached, Flag::class)->value)->toBe('class-1');
    for ($i = 16; $i < 128; ++$i) {
        expect(Reflection::hasDeepMetadata($cached, 'MissingShortFlag' . $i))->toBeFalse();
    }

    expect($all->getValue($index))->not->toBeNull()
        ->and($first->getValue($index))->toBe([])
        ->and(count($names->getValue($index)))->toBe(2)
        ->and(shape(Reflection::getDeepMetadata($cached, Flag::class)))
        ->toBe(shape(Reflection::getDeepMetadata(new ReflectionClass(Subject::class), Flag::class)));

    unset($index, $cached);
    gc_collect_cycles();
    expect($weak->get())->toBeNull()
        ->and(count($indexes))->toBe(0);
});


// Unresolved attributes must remain discoverable without autoload, and an
// unsuccessful attempt to instantiate them must not poison the index.
#[LateLoadedDeepAttribute('late')]
final class LateLoadedDeepSubject {}

test('deep index preserves unresolved definitions and observes later attribute loading', function (): void {
    Reflection::clearReflectors();
    $name = __NAMESPACE__ . '\\LateLoadedDeepAttribute';
    $cached = Reflection::class(LateLoadedDeepSubject::class);
    $native = new ReflectionClass(LateLoadedDeepSubject::class);
    $loads = 0;
    $load = false;
    $loader = static function (string $class) use ($name, &$loads, &$load): void {
        if ($class !== $name) {
            return;
        }
        ++$loads;
        if ($load) {
            eval('namespace ' . __NAMESPACE__ . '; #[\\Attribute] final class LateLoadedDeepAttribute { public function __construct(public string $value) {} }');
        }
    };
    spl_autoload_register($loader, prepend: true);
    try {
        expect(Reflection::hasDeepMetadata($cached, $name))->toBeTrue()
            ->and($loads)->toBe(0);
        for ($i = 0; $i < 17; ++$i) {
            expect(Reflection::hasDeepMetadata($cached, 'AbsentLateAttribute' . $i))->toBeFalse();
        }
        expect(Reflection::hasDeepMetadata($cached, $name))->toBeTrue()
            ->and($loads)->toBe(0)
            ->and(fn () => Reflection::getFirstDeepMetadata($cached, $name))->toThrow(\Error::class);
        expect($loads)->toBe(1);

        $load = true;
        $first = Reflection::getFirstDeepMetadata($cached, $name);
        expect($first->value)->toBe('late')
            ->and($loads)->toBe(2)
            ->and(shape(Reflection::getDeepMetadata($cached, $name)))
            ->toBe(shape(Reflection::getDeepMetadata($native, $name)))
            ->and(Reflection::getFirstDeepMetadata($cached, $name))->not->toBe($first);
    } finally {
        spl_autoload_unregister($loader);
    }
});

final class AttributeValue
{
    public int $state = 0;
}

#[Attribute(Attribute::TARGET_ALL)]
final class ObjectArgument
{
    public function __construct(public AttributeValue $value) {}
}

#[ObjectArgument(new AttributeValue())]
final class ObjectArgumentSubject
{
    #[ObjectArgument(new AttributeValue())]
    public function handle(): void {}
}

test('indexed attributes recreate object arguments just like native reflection', function (): void {
    $cached = Reflection::class(ObjectArgumentSubject::class);
    $native = new ReflectionClass(ObjectArgumentSubject::class);
    $first = Reflection::getDeepMetadata($cached, ObjectArgument::class);
    $first[ObjectArgumentSubject::class][0]->value->state = 9;
    $second = Reflection::getDeepMetadata($cached, ObjectArgument::class);
    $nativeResult = Reflection::getDeepMetadata($native, ObjectArgument::class);

    $paths = [ObjectArgumentSubject::class, ObjectArgumentSubject::class . '::handle()'];
    expect(array_keys($first))->toBe($paths)
        ->and(array_keys($second))->toBe($paths)
        ->and(array_keys($nativeResult))->toBe($paths);

    foreach ($paths as $path) {
        expect($first[$path])->toHaveCount(1)
            ->and($second[$path])->toHaveCount(1)
            ->and($nativeResult[$path])->toHaveCount(1)
            ->and($second[$path][0])->not->toBe($first[$path][0])
            ->and($second[$path][0]->value)->not->toBe($first[$path][0]->value)
            ->and($second[$path][0]->value->state)->toBe(0)
            ->and($nativeResult[$path][0]->value->state)->toBe(0);
    }
    expect($first[ObjectArgumentSubject::class][0]->value->state)->toBe(9);
});

final class MethodOnly
{
    #[Flag('method')]
    public function handle(): void {}
}

final class PropertyOnly
{
    #[Flag('property')]
    public string $value = '';
}

final class GetterOnly
{
    public string $value {
        #[Flag('get')]
        get => 'value';
    }
}

final class SetterOnly
{
    public string $value {
        get => $this->value;
        #[Flag('set')]
        set { $this->value = $value; }
    }
}

final class ConstantOnly
{
    #[Flag('constant')]
    public const VALUE = 1;
}

test('short and full deep metadata lookups discover each member kind without instantiating on existence checks', function (string $class, string $member, string $value, string $mode): void {
    $reflector = match ($mode) {
        'cached' => Reflection::class($class),
        'native' => new ReflectionClass($class),
        'object' => new ReflectionObject(new $class()),
    };
    Flag::$constructed = 0;
    try {
        expect(Reflection::hasDeepMetadata($reflector, Other::class))->toBeFalse()
            ->and(Reflection::getFirstDeepMetadata($reflector, Other::class))->toBeNull()
            ->and(Reflection::hasDeepMetadata($reflector, Flag::class))->toBeTrue()
            ->and(Flag::$constructed)->toBe(0);

        $first = Reflection::getFirstDeepMetadata($reflector, Flag::class);
        expect($first)->toBeInstanceOf(Flag::class)
            ->and($first->value)->toBe($value)
            ->and(Flag::$constructed)->toBe(1);

        expect(shape(Reflection::getDeepMetadata($reflector, Flag::class)))
            ->toBe([$class . $member => [[Flag::class, $value]]])
            ->and(Flag::$constructed)->toBe(2)
            ->and(Reflection::hasDeepMetadata($reflector, Flag::class))->toBeTrue()
            ->and(Reflection::hasDeepMetadata($reflector, Other::class))->toBeFalse()
            ->and(Flag::$constructed)->toBe(2);

        $next = Reflection::getFirstDeepMetadata($reflector, Flag::class);
        expect($next)->not->toBe($first)
            ->and($next->value)->toBe($value)
            ->and(Flag::$constructed)->toBe(3);
    } finally {
        Flag::$constructed = 0;
    }
})->with([
    'method' => [MethodOnly::class, '::handle()', 'method'],
    'property' => [PropertyOnly::class, '::$value', 'property'],
    'get hook' => [GetterOnly::class, '::$value::get()', 'get'],
    'set hook' => [SetterOnly::class, '::$value::set()', 'set'],
    'constant' => [ConstantOnly::class, '::VALUE', 'constant'],
])->with(['cached', 'native', 'object']);

