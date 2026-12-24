<?php

declare(strict_types=1);

namespace Componenta\Reflection;

use Closure;
use Componenta\Reflection\Internal\NativeReflector;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;

use function class_exists;
use function strcasecmp;
use function Componenta\Reflection\Internal\capture_callable;
use function Componenta\Reflection\Internal\inspect_callable;

/* Native callable inspection without container resolution or invocation. */
final class CallableInspector
{
    private static bool $functionsLoaded = false;

    private function __construct() {}

    private static function loadFunctions(): void
    {
        require_once __DIR__ . '/Internal/CallableFunctions.php';
        self::$functionsLoaded = true;
    }

    /**
     * @template TKey of array-key
     * @template TValue
     * @param array<TKey, TValue> $value
     * @return array<TKey, TValue>
     */
    public static function snapshot(array $value): array
    {
        // Detach top-level references before autoload can change a route.
        $copy = [];
        foreach ($value as $key => $item) {
            $copy[$key] = $item;
        }
        return $copy;
    }

    /** @return callable|null */
    public static function tryInspect(
        mixed $value,
        bool $deferAbstractDispatch = true,
        bool $allowDeprecatedForms = true,
    ): mixed {
        // A callable return type would validate the route a second time.
        if ($value instanceof Closure) {
            return $value;
        }
        if (!self::$functionsLoaded) {
            self::loadFunctions();
        }
        return inspect_callable($value, $deferAbstractDispatch, $allowDeprecatedForms);
    }

    public static function isCallable(mixed $value, bool $allowDeprecatedForms = true): bool
    {
        if ($value instanceof Closure) {
            return true;
        }
        if (!self::$functionsLoaded) {
            self::loadFunctions();
        }
        return inspect_callable($value, allowDeprecatedForms: $allowDeprecatedForms) !== null;
    }

    /*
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
        if ($value instanceof Closure) {
            return $value;
        }
        if (!self::$functionsLoaded) {
            self::loadFunctions();
        }
        return capture_callable($value, $deferAbstractDispatch, $allowDeprecatedForms);
    }

    /* A captured magic route has no concrete callable declaration to inspect. */
    public static function isMagicClosure(ReflectionFunctionAbstract $reflection): bool
    {
        $type = $reflection::class;
        if ($type === ReflectionFunction::class || $type === Internal\CachedFunctionReflection::class) {
            if (!$reflection->isInternal() || ($scope = $reflection->getClosureScopeClass()) === null) {
                return false;
            }
            $name = $reflection->getName();
        } else {
            if (!$reflection instanceof ReflectionFunction) {
                return false;
            }
            if (!class_exists(NativeReflector::class, false)) {
                require_once __DIR__ . '/Internal/NativeReflector.php';
            }
            $route = NativeReflector::closureScope($reflection);
            if ($route === null) {
                return false;
            }
            [$scope, $name] = $route;
        }
        if (!$scope->hasMethod($name)) {
            return true;
        }

        $method = $scope->getMethod($name);
        return !$method->isInternal() || $method->getDeclaringClass()->getName() !== $scope->getName();
    }

    /* Includes the instance-specific native Closure::__invoke reflector. */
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

        if (!class_exists(NativeReflector::class, false)) {
            require_once __DIR__ . '/Internal/NativeReflector.php';
        }
        return NativeReflector::isClosureDeclaration($reflection);
    }
}
