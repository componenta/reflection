<?php

declare(strict_types=1);

namespace Componenta\Reflection;

use Closure;
use Componenta\Reflection\Internal\NativeReflector;
use PropertyHookType;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;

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
        return new ReflectionClass($source::class === ReflectionClass::class
            ? ($source->name ?? $source->getName())
            : NativeReflector::className($source));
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
        if ($source::class === ReflectionMethod::class
            ? ($source->isClosure() || ($owner === Closure::class && strcasecmp($name, '__invoke') === 0))
            : self::isInstanceSpecificMethod($source, $owner, $name)
        ) {
            return null;
        }

        if (str_starts_with($name, '$')) {
            [$property, $hook] = explode('::', substr($name, 1), 2);
            return new ReflectionProperty($owner, $property)->getHook(PropertyHookType::from($hook));
        }

        if ($lookupClass !== null) {
            // Native ReflectionClass lookup cannot execute overridden readers.
            $lookup = $lookupClass::class === ReflectionClass::class
                ? $lookupClass
                : self::classDeclaration($lookupClass);
            if ($lookup->hasMethod($name)) {
                $method = $lookup->getMethod($name);
                if (($method->class ?? $method->getDeclaringClass()->getName()) === $owner) {
                    return $method;
                }
            }
        }

        return new ReflectionMethod($owner, $name);
    }

    /** Reconstruct a declared property, or null for a dynamic property. */
    public static function propertyDeclaration(ReflectionProperty $source): ?ReflectionProperty
    {
        if (!self::isDeclaredProperty($source)) {
            return null;
        }

        [$owner, $name] = self::member($source);
        return new ReflectionProperty($owner, $name);
    }

    /**
     * Reconstruct the parameter from its native declaring function and position.
     * Retains bound-closure and instance-specific Closure::__invoke metadata.
     */
    public static function parameterDeclaration(ReflectionParameter $source): ReflectionParameter
    {
        [$function, $position] = self::parameter($source);

        // A single parameter constructor avoids allocating every sibling in a
        // wide declaration. Short signatures are cheaper through getParameters().
        // Instance-specific closure and property-hook metadata cannot be safely
        // reconstructed from a class or function name.
        if ($function->getNumberOfParameters() > 4 && !$function->isClosure()) {
            if ($function instanceof ReflectionFunction) {
                return new ReflectionParameter($function->name, $position);
            }
            if ($function instanceof ReflectionMethod
                && $function->class !== Closure::class
                && !str_starts_with($function->name, '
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
            if ($first::class === ReflectionClass::class && $second::class === ReflectionClass::class) {
                return ($first->name ?? $first->getName()) === ($second->name ?? $second->getName());
            }
            return NativeReflector::className($first) === NativeReflector::className($second);
        }

        if ($first instanceof ReflectionParameter && $second instanceof ReflectionParameter) {
            if ($first::class === ReflectionParameter::class && $second::class === ReflectionParameter::class) {
                return $first->getPosition() === $second->getPosition()
                    && self::sameFunction($first->getDeclaringFunction(), $second->getDeclaringFunction());
            }
            [$left, $leftPosition] = self::parameter($first);
            [$right, $rightPosition] = self::parameter($second);
            return $leftPosition === $rightPosition && self::sameFunction($left, $right);
        }

        if ($first instanceof ReflectionMethod && $second instanceof ReflectionMethod) {
            if ($first::class === ReflectionMethod::class && $second::class === ReflectionMethod::class) {
                return self::sameNativeMethod($first, $second);
            }
            [$left, $leftName] = self::member($first);
            [$right, $rightName] = self::member($second);
            return !self::isInstanceSpecificMethod($first, $left, $leftName)
                && !self::isInstanceSpecificMethod($second, $right, $rightName)
                && $leftName === $rightName && $left === $right;
        }

        if ($first instanceof ReflectionProperty && $second instanceof ReflectionProperty
            && self::isDeclaredProperty($first) && self::isDeclaredProperty($second)
        ) {
            if ($first::class === ReflectionProperty::class && $second::class === ReflectionProperty::class) {
                return ($first->class ?? $first->getDeclaringClass()->getName())
                    === ($second->class ?? $second->getDeclaringClass()->getName())
                    && ($first->name ?? $first->getName()) === ($second->name ?? $second->getName());
            }
            [$left, $leftName] = self::member($first);
            [$right, $rightName] = self::member($second);
            return $leftName === $rightName && $left === $right;
        }

        return false;
    }

    /** Native properties identify the declaring class, not the lookup class. */
    private static function sameNativeMethod(ReflectionMethod $first, ReflectionMethod $second): bool
    {
        // Native reflector properties can be unset without changing their
        // declarations. Use the native getters when a property is absent.
        $owner = $first->class ?? $first->getDeclaringClass()->getName();
        $name = $first->name ?? $first->getName();
        return $owner === ($second->class ?? $second->getDeclaringClass()->getName())
            && $name === ($second->name ?? $second->getName())
            && !($owner === Closure::class && strcasecmp($name, '__invoke') === 0)
            && !$first->isClosure() && !$second->isClosure();
    }

    /** @param class-string $owner */
    private static function isInstanceSpecificMethod(ReflectionMethod $method, string $owner, string $name): bool
    {
        if ($owner === Closure::class && strcasecmp($name, '__invoke') === 0) {
            return true;
        }

        return NativeReflector::isClosure($method);
    }

    private static function sameFunction(ReflectionFunctionAbstract $first, ReflectionFunctionAbstract $second): bool
    {
        if ($first instanceof ReflectionMethod && $second instanceof ReflectionMethod) {
            // getDeclaringFunction() creates native reflectors, not subclasses.
            return self::sameNativeMethod($first, $second);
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
        $function = NativeReflector::read($source, ReflectionParameter::class, 'getDeclaringFunction');
        /** @var int $position */
        $position = NativeReflector::read($source, ReflectionParameter::class, 'getPosition');
        return [$function, $position];
    }

    /** @return array{class-string, string} */
    private static function member(ReflectionMethod|ReflectionProperty $source): array
    {
        $base = $source instanceof ReflectionMethod ? ReflectionMethod::class : ReflectionProperty::class;
        if ($source::class === $base) {
            return [
                $source->class ?? $source->getDeclaringClass()->getName(),
                $source->name ?? $source->getName(),
            ];
        }

        /** @var ReflectionClass<object> $owner */
        $owner = NativeReflector::read($source, $base, 'getDeclaringClass');
        /** @var string $name */
        $name = NativeReflector::read($source, $base, 'getName');
        return [$owner->getName(), $name];
    }

    private static function isDeclaredProperty(ReflectionProperty $source): bool
    {
        return $source::class === ReflectionProperty::class
            ? $source->isDefault()
            : NativeReflector::read($source, ReflectionProperty::class, 'isDefault') === true;
    }
}
)
            ) {
                return new ReflectionParameter([$function->class, $function->name], $position);
            }
        }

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
            if ($first::class === ReflectionClass::class && $second::class === ReflectionClass::class) {
                return ($first->name ?? $first->getName()) === ($second->name ?? $second->getName());
            }
            return NativeReflector::className($first) === NativeReflector::className($second);
        }

        if ($first instanceof ReflectionParameter && $second instanceof ReflectionParameter) {
            if ($first::class === ReflectionParameter::class && $second::class === ReflectionParameter::class) {
                return $first->getPosition() === $second->getPosition()
                    && self::sameFunction($first->getDeclaringFunction(), $second->getDeclaringFunction());
            }
            [$left, $leftPosition] = self::parameter($first);
            [$right, $rightPosition] = self::parameter($second);
            return $leftPosition === $rightPosition && self::sameFunction($left, $right);
        }

        if ($first instanceof ReflectionMethod && $second instanceof ReflectionMethod) {
            if ($first::class === ReflectionMethod::class && $second::class === ReflectionMethod::class) {
                return self::sameNativeMethod($first, $second);
            }
            [$left, $leftName] = self::member($first);
            [$right, $rightName] = self::member($second);
            return !self::isInstanceSpecificMethod($first, $left, $leftName)
                && !self::isInstanceSpecificMethod($second, $right, $rightName)
                && $leftName === $rightName && $left === $right;
        }

        if ($first instanceof ReflectionProperty && $second instanceof ReflectionProperty
            && self::isDeclaredProperty($first) && self::isDeclaredProperty($second)
        ) {
            if ($first::class === ReflectionProperty::class && $second::class === ReflectionProperty::class) {
                return ($first->class ?? $first->getDeclaringClass()->getName())
                    === ($second->class ?? $second->getDeclaringClass()->getName())
                    && ($first->name ?? $first->getName()) === ($second->name ?? $second->getName());
            }
            [$left, $leftName] = self::member($first);
            [$right, $rightName] = self::member($second);
            return $leftName === $rightName && $left === $right;
        }

        return false;
    }

    /** Native properties identify the declaring class, not the lookup class. */
    private static function sameNativeMethod(ReflectionMethod $first, ReflectionMethod $second): bool
    {
        // Native reflector properties can be unset without changing their
        // declarations. Use the native getters when a property is absent.
        $owner = $first->class ?? $first->getDeclaringClass()->getName();
        $name = $first->name ?? $first->getName();
        return $owner === ($second->class ?? $second->getDeclaringClass()->getName())
            && $name === ($second->name ?? $second->getName())
            && !($owner === Closure::class && strcasecmp($name, '__invoke') === 0)
            && !$first->isClosure() && !$second->isClosure();
    }

    /** @param class-string $owner */
    private static function isInstanceSpecificMethod(ReflectionMethod $method, string $owner, string $name): bool
    {
        if ($owner === Closure::class && strcasecmp($name, '__invoke') === 0) {
            return true;
        }

        return NativeReflector::isClosure($method);
    }

    private static function sameFunction(ReflectionFunctionAbstract $first, ReflectionFunctionAbstract $second): bool
    {
        if ($first instanceof ReflectionMethod && $second instanceof ReflectionMethod) {
            // getDeclaringFunction() creates native reflectors, not subclasses.
            return self::sameNativeMethod($first, $second);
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
        $function = NativeReflector::read($source, ReflectionParameter::class, 'getDeclaringFunction');
        /** @var int $position */
        $position = NativeReflector::read($source, ReflectionParameter::class, 'getPosition');
        return [$function, $position];
    }

    /** @return array{class-string, string} */
    private static function member(ReflectionMethod|ReflectionProperty $source): array
    {
        $base = $source instanceof ReflectionMethod ? ReflectionMethod::class : ReflectionProperty::class;
        if ($source::class === $base) {
            return [
                $source->class ?? $source->getDeclaringClass()->getName(),
                $source->name ?? $source->getName(),
            ];
        }

        /** @var ReflectionClass<object> $owner */
        $owner = NativeReflector::read($source, $base, 'getDeclaringClass');
        /** @var string $name */
        $name = NativeReflector::read($source, $base, 'getName');
        return [$owner->getName(), $name];
    }

    private static function isDeclaredProperty(ReflectionProperty $source): bool
    {
        return $source::class === ReflectionProperty::class
            ? $source->isDefault()
            : NativeReflector::read($source, ReflectionProperty::class, 'isDefault') === true;
    }
}
