<?php

declare(strict_types=1);

namespace Componenta\Reflection\Internal;

use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionObject;
use Reflector;

/** @internal Read native declarations without invoking subclass overrides. */
final class NativeReflector
{
    /** @var array<class-string, array<string, ReflectionMethod>> */
    private static array $readers = [];

    private function __construct() {}

    /**
     * @template T of object
     * @param ReflectionClass<covariant T> $source
     * @return class-string<T>
     */
    public static function className(ReflectionClass $source): string
    {
        $type = $source::class;
        if ($type === ReflectionClass::class || $type === ReflectionObject::class
            || $type === CachedClassReflection::class || $type === CachedObjectReflection::class
        ) {
            return $source->name ?? $source->getName();
        }

        /** @var class-string<T> */
        return self::read($source, ReflectionClass::class, 'getName');
    }

    public static function hasNativeFunctionReaders(ReflectionFunctionAbstract $source): bool
    {
        $type = $source::class;
        return $type === ReflectionFunction::class || $type === ReflectionMethod::class
            || $type === CachedFunctionReflection::class || $type === CachedMethodReflection::class;
    }

    public static function isClosure(ReflectionFunctionAbstract $source): bool
    {
        return self::hasNativeFunctionReaders($source)
            ? $source->isClosure()
            : self::read($source, ReflectionFunctionAbstract::class, 'isClosure') === true;
    }

    /** @param class-string $base */
    public static function read(Reflector $source, string $base, string $method): mixed
    {
        return (self::$readers[$base][$method] ??= new ReflectionMethod($base, $method))->invoke($source);
    }

    public static function clear(): void
    {
        self::$readers = [];
    }
}
