<?php

declare(strict_types=1);

namespace Componenta\Reflection;

use Closure;
use PropertyHookType;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;
use Reflector;

/**
 * Reconstruct native declaration reflectors without sharing caller-owned handles.
 * This is not a general clone of a reflector or its instance-specific metadata.
 */
final class ReflectorSnapshot
{
    private function __construct() {}

    /**
     * Copy the class declaration, not the state of a reflected object.
     *
     * @template T of object
     * @param ReflectionClass<covariant T> $source
     * @return ReflectionClass<covariant T>
     */
    public static function classDeclaration(ReflectionClass $source): ReflectionClass
    {
        if ($source::class === ReflectionClass::class) {
            return new ReflectionClass($source->getName());
        }

        /** @var class-string<T> $name */
        $name = self::native($source, ReflectionClass::class, 'getName');
        return new ReflectionClass($name);
    }

    /**
     * Reconstruct a concrete method or property hook.
     * Method reflectors carrying a captured closure, including Closure::__invoke,
     * cannot be reconstructed with their bound scope and receiver intact.
     * Reflect the original Closure instead.
     *
     * @param ReflectionClass<covariant object>|null $lookupClass
     */
    public static function methodDeclaration(
        ReflectionMethod $source,
        ?ReflectionClass $lookupClass = null,
    ): ?ReflectionMethod {
        [$owner, $name] = self::member($source);
        if (self::isInstanceSpecificMethod($source, $owner, $name)) {
            return null;
        }

        if (str_starts_with($name, '$')) {
            [$property, $hook] = explode('::', substr($name, 1), 2);
            return $owner->getProperty($property)->getHook(PropertyHookType::from($hook));
        }

        if ($lookupClass !== null) {
            $lookup = self::classDeclaration($lookupClass);
            if ($lookup->hasMethod($name)) {
                $method = $lookup->getMethod($name);
                if ($method->getDeclaringClass()->getName() === $owner->getName()) {
                    return $method;
                }
            }
        }

        return $owner->getMethod($name);
    }

    /** Reconstruct a declared property, or null for a dynamic property. */
    public static function propertyDeclaration(ReflectionProperty $source): ?ReflectionProperty
    {
        if (!self::isDeclaredProperty($source)) {
            return null;
        }

        [$owner, $name] = self::member($source);
        return $owner->getProperty($name);
    }

    /**
     * Reconstruct the parameter from its native declaring function and position.
     * Retains bound-closure and instance-specific Closure::__invoke metadata.
     */
    public static function parameterDeclaration(ReflectionParameter $source): ReflectionParameter
    {
        [$function, $position] = self::parameter($source);
        return $function->getParameters()[$position];
    }

    /**
     * Compare native declaration identity, not reflector identity or lookup scope.
     * False also means identity cannot be established, as with method reflectors
     * carrying a captured closure whose originating Closure is not exposed.
     *
     * @param ReflectionClass<covariant object>|ReflectionMethod|ReflectionProperty|ReflectionParameter $first
     * @param ReflectionClass<covariant object>|ReflectionMethod|ReflectionProperty|ReflectionParameter $second
     */
    public static function sameDeclaration(
        ReflectionClass|ReflectionMethod|ReflectionProperty|ReflectionParameter $first,
        ReflectionClass|ReflectionMethod|ReflectionProperty|ReflectionParameter $second,
    ): bool {
        if ($first instanceof ReflectionClass && $second instanceof ReflectionClass) {
            return self::classDeclaration($first)->getName() === self::classDeclaration($second)->getName();
        }

        if ($first instanceof ReflectionParameter && $second instanceof ReflectionParameter) {
            [$left, $leftPosition] = self::parameter($first);
            [$right, $rightPosition] = self::parameter($second);
            return $leftPosition === $rightPosition && self::sameFunction($left, $right);
        }

        if ($first instanceof ReflectionMethod && $second instanceof ReflectionMethod) {
            [$left, $leftName] = self::member($first);
            [$right, $rightName] = self::member($second);
            return !self::isInstanceSpecificMethod($first, $left, $leftName)
                && !self::isInstanceSpecificMethod($second, $right, $rightName)
                && $leftName === $rightName && $left->getName() === $right->getName();
        }

        if ($first instanceof ReflectionProperty && $second instanceof ReflectionProperty
            && self::isDeclaredProperty($first) && self::isDeclaredProperty($second)
        ) {
            [$left, $leftName] = self::member($first);
            [$right, $rightName] = self::member($second);
            return $leftName === $rightName && $left->getName() === $right->getName();
        }

        return false;
    }

    /** @param ReflectionClass<object> $owner */
    private static function isInstanceSpecificMethod(ReflectionMethod $method, ReflectionClass $owner, string $name): bool
    {
        if ($owner->getName() === Closure::class && strcasecmp($name, '__invoke') === 0) {
            return true;
        }

        return $method::class === ReflectionMethod::class
            ? $method->isClosure()
            : self::native($method, ReflectionMethod::class, 'isClosure') === true;
    }

    private static function sameFunction(ReflectionFunctionAbstract $first, ReflectionFunctionAbstract $second): bool
    {
        if ($first instanceof ReflectionMethod && $second instanceof ReflectionMethod) {
            return self::sameDeclaration($first, $second);
        }
        if (!$first instanceof ReflectionFunction || !$second instanceof ReflectionFunction) {
            return false;
        }
        if ($first->isClosure() || $second->isClosure()) {
            return $first->isClosure() && $second->isClosure()
                && $first->getClosure() === $second->getClosure();
        }

        return $first->getName() === $second->getName();
    }

    /** @return array{ReflectionFunctionAbstract, int} */
    private static function parameter(ReflectionParameter $source): array
    {
        if ($source::class === ReflectionParameter::class) {
            return [$source->getDeclaringFunction(), $source->getPosition()];
        }

        /** @var ReflectionFunctionAbstract $function */
        $function = self::native($source, ReflectionParameter::class, 'getDeclaringFunction');
        /** @var int $position */
        $position = self::native($source, ReflectionParameter::class, 'getPosition');
        return [$function, $position];
    }

    /** @return array{ReflectionClass<object>, string} */
    private static function member(ReflectionMethod|ReflectionProperty $source): array
    {
        $base = $source instanceof ReflectionMethod ? ReflectionMethod::class : ReflectionProperty::class;
        if ($source::class === $base) {
            return [$source->getDeclaringClass(), $source->getName()];
        }

        /** @var ReflectionClass<object> $owner */
        $owner = self::native($source, $base, 'getDeclaringClass');
        /** @var string $name */
        $name = self::native($source, $base, 'getName');
        return [$owner, $name];
    }

    private static function isDeclaredProperty(ReflectionProperty $source): bool
    {
        return $source::class === ReflectionProperty::class
            ? $source->isDefault()
            : self::native($source, ReflectionProperty::class, 'isDefault') === true;
    }

    /** @param class-string $base */
    private static function native(Reflector $source, string $base, string $method): mixed
    {
        /** @var array<class-string, array<string, ReflectionMethod>> $readers */
        static $readers = [];
        return ($readers[$base][$method] ??= new ReflectionMethod($base, $method))->invoke($source);
    }
}
