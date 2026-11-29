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


test('short deep lookups bound negative entries and release an otherwise unowned reflector', function (): void {
    Reflection::clearReflectors();
    $cached = new \Componenta\Reflection\Internal\CachedClassReflection(Subject::class);
    $weak = WeakReference::create($cached);
    $indexProperty = new \ReflectionProperty(\Componenta\Reflection\Internal\DeepMetadataIndex::class, 'indexes');
    for ($i = 0; $i < 128; ++$i) {
        expect(Reflection::hasDeepMetadata($cached, 'MissingShortFlag' . $i))->toBeFalse();
    }
    $indexes = $indexProperty->getValue();
    $index = $indexes[$cached];
    $first = new \ReflectionProperty($index, 'first');
    expect(count($first->getValue($index)))->toBe(16)
        ->and(Reflection::hasDeepMetadata($cached, Flag::class))->toBeTrue()
        ->and(count($first->getValue($index)))->toBe(17);

    unset($index, $cached);
    gc_collect_cycles();
    expect($weak->get())->toBeNull()
        ->and(count($indexes))->toBe(0);
});
