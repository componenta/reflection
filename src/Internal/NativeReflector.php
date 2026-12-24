<?php

declare(strict_types=1);

namespace Componenta\Reflection\Internal;

use Closure;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionObject;
use ReflectionParameter;
use ReflectionProperty;

use function strcasecmp;

/**
 * Read native declarations without invoking subclass overrides. The static
 * readers describe only PHP's built-in methods and never bind to a subject.
 *
 * @internal
 */
final class NativeReflector
{
    private static ReflectionMethod $getClassName;
    private static ReflectionMethod $isClosure;
    private static ReflectionMethod $isInternal;
    private static ReflectionMethod $getClosureScope;
    private static ReflectionMethod $getFunctionName;
    private static ReflectionMethod $getDeclaringFunction;
    private static ReflectionMethod $getPosition;
    private static ReflectionMethod $isDefault;

    /** @var array<ReflectionMethod::class|ReflectionProperty::class, ReflectionMethod> */
    private static array $owners = [];

    /** @var array<ReflectionMethod::class|ReflectionProperty::class, ReflectionMethod> */
    private static array $names = [];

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

        $getName = self::$getClassName ??= new ReflectionMethod(ReflectionClass::class, 'getName');
        /** @var class-string<T> */
        return $getName->invoke($source);
    }

    public static function hasNativeFunctionReaders(ReflectionFunctionAbstract $source): bool
    {
        $type = $source::class;
        return $type === ReflectionFunction::class || $type === ReflectionMethod::class
            || $type === CachedFunctionReflection::class || $type === CachedMethodReflection::class;
    }

    public static function isClosure(ReflectionFunctionAbstract $source): bool
    {
        if (self::hasNativeFunctionReaders($source)) {
            return $source->isClosure();
        }

        $isClosure = self::$isClosure ??= new ReflectionMethod(ReflectionFunctionAbstract::class, 'isClosure');
        return $isClosure->invoke($source) === true;
    }

    /** @return array{ReflectionClass<object>, string}|null */
    public static function closureScope(ReflectionFunction $reflection): ?array
    {
        $isInternal = self::$isInternal ??= new ReflectionMethod(ReflectionFunctionAbstract::class, 'isInternal');
        if ($isInternal->invoke($reflection) !== true) {
            return null;
        }
        $getScope = self::$getClosureScope ??= new ReflectionMethod(ReflectionFunctionAbstract::class, 'getClosureScopeClass');
        /** @var ReflectionClass<object>|null $scope */
        $scope = $getScope->invoke($reflection);
        if ($scope === null) {
            return null;
        }
        $getName = self::$getFunctionName ??= new ReflectionMethod(ReflectionFunctionAbstract::class, 'getName');
        /** @var string $name */
        $name = $getName->invoke($reflection);
        return [$scope, $name];
    }

    /** Read a subclass without invoking overridden methods. */
    public static function isClosureDeclaration(ReflectionFunctionAbstract $reflection): bool
    {
        if (self::isClosure($reflection)) {
            return true;
        }
        if (!$reflection instanceof ReflectionMethod) {
            return false;
        }

        [$owner, $name] = self::member($reflection);
        return $owner === Closure::class && strcasecmp($name, '__invoke') === 0;
    }

    /** @return array{ReflectionFunctionAbstract, int} */
    public static function parameter(ReflectionParameter $source): array
    {
        if ($source::class === ReflectionParameter::class) {
            return [$source->getDeclaringFunction(), $source->getPosition()];
        }

        $getFunction = self::$getDeclaringFunction ??= new ReflectionMethod(ReflectionParameter::class, 'getDeclaringFunction');
        $getPosition = self::$getPosition ??= new ReflectionMethod(ReflectionParameter::class, 'getPosition');
        /** @var ReflectionFunctionAbstract $function */
        $function = $getFunction->invoke($source);
        /** @var int $position */
        $position = $getPosition->invoke($source);
        return [$function, $position];
    }

    /** @return array{class-string, string} */
    public static function member(ReflectionMethod|ReflectionProperty $source): array
    {
        $base = $source instanceof ReflectionMethod ? ReflectionMethod::class : ReflectionProperty::class;
        if ($source::class === $base || $source instanceof CachedMethodReflection) {
            return [
                $source->class ?? $source->getDeclaringClass()->getName(),
                $source->name ?? $source->getName(),
            ];
        }

        // The two possible keys are PHP's ReflectionMethod and ReflectionProperty.
        /** @var ReflectionClass<object> $owner */
        $owner = (self::$owners[$base] ??= new ReflectionMethod($base, 'getDeclaringClass'))->invoke($source);
        /** @var string $name */
        $name = (self::$names[$base] ??= new ReflectionMethod($base, 'getName'))->invoke($source);
        return [$owner->getName(), $name];
    }

    public static function isDeclaredProperty(ReflectionProperty $source): bool
    {
        if ($source::class === ReflectionProperty::class) {
            return $source->isDefault();
        }

        $isDefault = self::$isDefault ??= new ReflectionMethod(ReflectionProperty::class, 'isDefault');
        return $isDefault->invoke($source) === true;
    }
}
