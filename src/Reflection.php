<?php

declare(strict_types=1);

namespace Componenta\Reflection;

use Closure;
use Componenta\Reflection\Internal\CachedClassReflection;
use Componenta\Reflection\Internal\CachedObjectReflection;
use Componenta\Reflection\Internal\CallableReflector;
use Componenta\Reflection\Internal\DeepMetadataIndex;
use Componenta\Reflection\Internal\Metadata;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionConstant;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionObject;
use ReflectionParameter;
use ReflectionProperty;
use WeakMap;
use WeakReference;

use function class_exists;
use function interface_exists;
use function str_starts_with;
use function strtolower;
use function substr;
use function trait_exists;

/** @phpstan-type MetadataSource ReflectionFunctionAbstract|ReflectionClass<covariant object>|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty */
final class Reflection
{
    private static ?CallableReflector $callables = null;
    private static ?Metadata $metadata = null;

    /** @var WeakMap<CachedClassReflection<covariant object>, DeepMetadataIndex>|null */
    private static ?WeakMap $indexes = null;

    /** @var array<string, ReflectionClass<covariant object>> */
    private static array $classes = [];

    /** @var WeakMap<object, WeakReference<ReflectionObject<covariant object>>>|null */
    private static ?WeakMap $objects = null;

    private static function loadMetadata(): Metadata
    {
        // A prepended autoloader could retarget a borrowed reflector before the read.
        if (!class_exists(Metadata::class, false)) {
            require_once __DIR__ . '/Internal/Metadata.php';
        }
        return new Metadata();
    }

    private static function loadCallables(): CallableReflector
    {
        require_once __DIR__ . '/Internal/CallableReflector.php';
        return new CallableReflector();
    }

    /**
     * @template T of object
     * @param MetadataSource $reflector
     * @param class-string<T>|null $name
     * @return list<T>|null
     */
    public static function getMetadata(
        ReflectionFunctionAbstract|ReflectionClass|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector,
        ?string $name = null,
    ): ?array {
        return (self::$metadata ??= self::loadMetadata())->getMetadata($reflector, $name);
    }

    /**
     * @template T of object
     * @param MetadataSource $reflector
     * @param class-string<T> $name
     * @return T|null
     */
    public static function getFirstMetadata(
        ReflectionFunctionAbstract|ReflectionClass|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector,
        string $name,
    ): ?object {
        /** @var list<ReflectionAttribute<T>>|null $definitions */
        $definitions = (self::$metadata ??= self::loadMetadata())->definitions($reflector, $name);
        return $definitions === null ? null : $definitions[0]->newInstance();
    }

    /**
     * @param MetadataSource $reflector
     * @param class-string $name
     */
    public static function hasMetadata(
        ReflectionFunctionAbstract|ReflectionClass|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector,
        string $name,
    ): bool {
        if (!$reflector instanceof ReflectionConstant) {
            return $reflector->getAttributes($name) !== [];
        }
        return (self::$metadata ??= self::loadMetadata())->definitions($reflector, $name) !== null;
    }

    /** @return ReflectionFunctionAbstract|ReflectionClass<covariant object>|null */
    public static function reflect(mixed $value): ReflectionFunctionAbstract|ReflectionClass|ReflectionObject|null
    {
        return (self::$callables ??= self::loadCallables())->reflect($value);
    }

    /** @param callable|array<array-key, mixed> $callable */
    public static function callable(callable|array $callable): ReflectionFunctionAbstract
    {
        return (self::$callables ??= self::loadCallables())->callable($callable);
    }

    /** @return ($value is Closure ? ReflectionFunction|null : ReflectionFunctionAbstract|null) */
    public static function tryCallable(mixed $value, bool $cached = true): ?ReflectionFunctionAbstract
    {
        if (!$cached && $value instanceof Closure) {
            $reflection = new ReflectionFunction($value);
            return CallableInspector::isMagicClosure($reflection) ? null : $reflection;
        }
        return (self::$callables ??= self::loadCallables())->tryCallable($value, $cached);
    }

    /**
     * @template T of object
     * @param T $object
     * @return ReflectionObject<T>
     */
    public static function object(object $object): ReflectionObject
    {
        /** @var ReflectionObject<T>|null $reflection */
        $reflection = (self::$objects[$object] ?? null)?->get();
        if ($reflection === null) {
            if (!class_exists(CachedObjectReflection::class, false)) {
                require_once __DIR__ . '/Internal/CachedObjectReflection.php';
            }
            $reflection = new CachedObjectReflection($object);
            self::$objects ??= new WeakMap();
            self::$objects[$object] = WeakReference::create($reflection);
        }
        return $reflection;
    }

    /**
     * @template T of string
     * @param T $class
     * @return ReflectionClass<new<T>>|null
     */
    public static function class(string $class): ?ReflectionClass
    {
        $key = strtolower(str_starts_with($class, '\\') ? substr($class, 1) : $class);
        $cached = self::$classes[$key] ?? null;
        if ($cached !== null) {
            /** @var ReflectionClass<new<T>> */
            return $cached;
        }

        // class_exists also covers enums. Only the first lookup may autoload.
        if (!class_exists($class) && !interface_exists($class, false) && !trait_exists($class, false)) {
            return null;
        }

        static $loaded = require_once __DIR__ . '/Internal/CachedClassReflection.php';
        /** @var ReflectionClass<new<T>> */
        return self::$classes[$key] ??= new CachedClassReflection($class);
    }

    /**
     * @template T of object
     * @param ReflectionClass<covariant object> $reflector
     * @param class-string<T>|null $name
     * @return array<string, list<T>>
     */
    public static function getDeepMetadata(ReflectionClass $reflector, ?string $name = null): array
    {
        $index = $reflector instanceof CachedClassReflection
            ? (self::$indexes[$reflector] ?? self::createIndex($reflector))
            : null;
        return (self::$metadata ??= self::loadMetadata())->getDeepMetadata($reflector, $name, $index);
    }

    /**
     * @template T of object
     * @param ReflectionClass<covariant object> $reflector
     * @param class-string<T> $name
     * @return T|null
     */
    public static function getFirstDeepMetadata(ReflectionClass $reflector, string $name): ?object
    {
        if ($reflector instanceof CachedClassReflection) {
            $index = self::$indexes[$reflector] ?? self::createIndex($reflector);
            /** @var T|null */
            return $index->first($reflector, $name)?->newInstance();
        }

        return (self::$metadata ??= self::loadMetadata())->getFirstDeepMetadata($reflector, $name);
    }

    /**
     * @param ReflectionClass<covariant object> $reflector
     * @param class-string $name
     */
    public static function hasDeepMetadata(ReflectionClass $reflector, string $name): bool
    {
        if ($reflector instanceof CachedClassReflection) {
            $index = self::$indexes[$reflector] ?? self::createIndex($reflector);
            return $index->first($reflector, $name) !== null;
        }

        return (self::$metadata ??= self::loadMetadata())->hasDeepMetadata($reflector, $name);
    }

    /** @param CachedClassReflection<covariant object> $reflector */
    private static function createIndex(CachedClassReflection $reflector): DeepMetadataIndex
    {
        static $loaded = require_once __DIR__ . '/Internal/DeepMetadataIndex.php';
        self::$indexes ??= new WeakMap();
        return self::$indexes[$reflector] = new DeepMetadataIndex();
    }

    public static function clearReflectors(): void
    {
        self::$classes = [];
        self::$objects = null;
        // An autoloader can clear and repopulate these caches mid-lookup.
        // Keep the owner shared with the suspended lookup.
        self::$callables?->clear();
        self::$metadata = null;
        self::$indexes = null;
    }
}
