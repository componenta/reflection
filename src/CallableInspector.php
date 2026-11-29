<?php

declare(strict_types=1);

namespace Componenta\Reflection;

use Closure;
use Componenta\Reflection\Internal\NativeReflector;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use function Componenta\Reflection\Internal\capture_callable;
use function Componenta\Reflection\Internal\inspect_callable;

/** Native callable inspection without container resolution or invocation. */
final class CallableInspector
{
    private function __construct() {}

    /**
     * Detach top-level reference cells before application autoload can change a route.
     * Preserves keys, order, nested values and object identity.
     *
     * @template TKey of array-key
     * @template TValue
     * @param array<TKey, TValue> $value
     * @return array<TKey, TValue>
     */
    public static function snapshot(array $value): array
    {
        $copy = [];
        foreach ($value as $key => $item) {
            $copy[$key] = $item;
        }
        return $copy;
    }

    /**
     * Return the validated route, or null for a native miss.
     * The mixed native return avoids a second PHP callable type check.
     * Application autoloader exceptions are never converted to misses.
     * Native qualified pairs can require capture before direct invocation.
     * Set allowDeprecatedForms to false to reject them before native diagnostics.
     *
     * @return callable|null
     */
    public static function tryInspect(
        mixed $value,
        bool $deferAbstractDispatch = true,
        bool $allowDeprecatedForms = true,
    ): mixed {
        return $value instanceof Closure ? $value : inspect_callable($value, $deferAbstractDispatch, $allowDeprecatedForms);
    }

    public static function isCallable(mixed $value, bool $allowDeprecatedForms = true): bool
    {
        return $value instanceof Closure || inspect_callable($value, allowDeprecatedForms: $allowDeprecatedForms) !== null;
    }

    /**
     * Capture the selected native callable without granting library class scope.
     * Native qualified forms retain PHP's behavior, including deprecation diagnostics,
     * unless explicitly rejected with allowDeprecatedForms: false.
     * Existing closures are returned unchanged.
     */
    public static function tryCapture(
        mixed $value,
        bool $deferAbstractDispatch = true,
        bool $allowDeprecatedForms = true,
    ): ?Closure {
        return $value instanceof Closure ? $value : capture_callable($value, $deferAbstractDispatch, $allowDeprecatedForms);
    }

    /** A captured magic route has no concrete callable declaration to inspect. */
    public static function isMagicClosure(ReflectionFunctionAbstract $reflection): bool
    {
        if (!$reflection instanceof ReflectionFunction) {
            return false;
        }

        if ($reflection::class === ReflectionFunction::class
            || $reflection::class === Internal\CachedFunctionReflection::class
        ) {
            if (!$reflection->isInternal() || ($scope = $reflection->getClosureScopeClass()) === null) {
                return false;
            }
            $name = $reflection->getName();
        } else {
            if (NativeReflector::read($reflection, ReflectionFunctionAbstract::class, 'isInternal') !== true) {
                return false;
            }
            /** @var ReflectionClass<object>|null $scope */
            $scope = NativeReflector::read($reflection, ReflectionFunctionAbstract::class, 'getClosureScopeClass');
            if ($scope === null) {
                return false;
            }
            /** @var string $name */
            $name = NativeReflector::read($reflection, ReflectionFunctionAbstract::class, 'getName');
        }
        if (!$scope->hasMethod($name)) {
            return true;
        }

        $method = $scope->getMethod($name);
        return !$method->isInternal() || $method->getDeclaringClass()->getName() !== $scope->getName();
    }

    /** Includes the instance-specific native Closure::__invoke reflector. */
    public static function isClosureDeclaration(ReflectionFunctionAbstract $reflection): bool
    {
        $type = $reflection::class;
        if ($type === ReflectionFunction::class || $type === Internal\CachedFunctionReflection::class) {
            return $reflection->isClosure();
        }
        if ($reflection instanceof ReflectionMethod
            && ($type === ReflectionMethod::class || $type === Internal\CachedMethodReflection::class)
        ) {
            return $reflection->isClosure()
                || (($reflection->class ?? $reflection->getDeclaringClass()->getName()) === Closure::class
                    && strcasecmp($reflection->name ?? $reflection->getName(), '__invoke') === 0);
        }

        if (NativeReflector::read($reflection, ReflectionFunctionAbstract::class, 'isClosure') === true) {
            return true;
        }
        if (!$reflection instanceof ReflectionMethod) {
            return false;
        }

        /** @var ReflectionClass<object> $owner */
        $owner = NativeReflector::read($reflection, ReflectionMethod::class, 'getDeclaringClass');
        /** @var string $name */
        $name = NativeReflector::read($reflection, ReflectionFunctionAbstract::class, 'getName');

        return $owner->getName() === Closure::class && strcasecmp($name, '__invoke') === 0;
    }
}
