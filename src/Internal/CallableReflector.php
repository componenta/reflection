<?php

declare(strict_types=1);

namespace Componenta\Reflection\Internal;

use Closure;
use Componenta\Reflection\CallableInspector;
use Componenta\Reflection\Reflection;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionObject;
use TypeError;
use WeakMap;
use WeakReference;

use function get_debug_type;
use function is_array;
use function is_callable;
use function is_object;
use function is_string;
use function method_exists;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strcasecmp;
use function strrpos;
use function strtolower;
use function substr;

/** @internal Reflection of native callable routes and their declarations. */
final class CallableReflector
{
    // Load only the files needed by this route, once per call site.
    private const string FUNCTIONS = __DIR__ . '/CallableFunctions.php';
    private const string FUNCTION_REFLECTOR = __DIR__ . '/CachedFunctionReflection.php';
    private const string METHOD_REFLECTOR = __DIR__ . '/CachedMethodReflection.php';

    /** @var array<string, ReflectionFunction> */
    private array $functions = [];

    /** @var array<string, ReflectionMethod> */
    private array $methods = [];

    /** @var WeakMap<Closure, WeakReference<ReflectionFunction>>|null */
    private ?WeakMap $closures = null;

    public function clear(): void
    {
        $this->functions = [];
        $this->methods = [];
        $this->closures = null;
    }

    /** @return ReflectionFunctionAbstract|ReflectionClass<covariant object>|null */
    public function reflect(mixed $value): ReflectionFunctionAbstract|ReflectionClass|ReflectionObject|null
    {
        if ($value instanceof Closure) {
            return $this->closure($value, true);
        }
        if (is_object($value)) {
            return $this->methods[strtolower($value::class) . '::__invoke']
                ?? (is_callable($value) ? $this->invokable($value, true) : Reflection::object($value));
        }
        static $loaded = require_once self::FUNCTIONS;
        $callable = inspect_callable($value);
        if ($callable !== null) {
            return is_string($callable)
                ? $this->reflectString($callable, true)
                : $this->reflectNonStringCallable($callable);
        }

        return is_string($value) ? Reflection::class($value) : null;
    }

    /** @param callable|array<array-key, mixed> $callable */
    public function callable(mixed $callable): ReflectionFunctionAbstract
    {
        if (is_string($callable)) {
            return $this->reflectString($callable, true)
                ?? throw $this->noConcreteSignature($callable);
        }
        if (is_object($callable)) {
            if ($callable instanceof Closure) {
                return ($this->closures[$callable] ?? null)?->get()
                    ?? $this->cacheClosure($callable)
                    ?? throw $this->noConcreteSignature($callable);
            }
            return $this->methods[strtolower($callable::class) . '::__invoke'] ?? $this->invokable($callable, true);
        }
        if (is_array($callable)) {
            static $loaded = require_once self::FUNCTIONS;
            $callable = inspect_callable($callable, deferAbstractDispatch: false);
            if ($callable === null) {
                throw new TypeError(sprintf(
                    '%s(): Argument #1 ($callable) must be of type callable, array given.',
                    Reflection::class . '::callable',
                ));
            }
        }

        return $this->reflectNonStringCallable($callable)
            ?? throw $this->noConcreteSignature($callable);
    }

    /**
     * Return a concrete reflector or null for invalid and magic-dispatched routes.
     * Disable caching for callers that must own an independent native reflector.
     * Autoloader exceptions are propagated.
     */
    public function tryCallable(mixed $value, bool $cached = true): ?ReflectionFunctionAbstract
    {
        if ($value instanceof Closure) {
            return $this->closure($value, $cached);
        }
        static $loaded = require_once self::FUNCTIONS;
        $callable = inspect_callable($value);
        if ($callable === null) {
            return null;
        }

        return is_string($callable)
            ? $this->reflectString($callable, $cached)
            : $this->reflectNonStringCallable($callable, $cached);
    }

    /** @param callable $callable */
    private function reflectNonStringCallable(mixed $callable, bool $cached = true): ?ReflectionFunctionAbstract
    {
        if (is_array($callable)) {
            [$owner, $method] = $callable;
            $staticOwner = is_string($owner);
            if (!$staticOwner && $owner instanceof Closure && strcasecmp((string) $method, '__invoke') === 0) {
                return $this->closure($owner, $cached);
            }
            if (str_contains((string) $method, '::')) {
                return $this->qualifiedMethod($callable, $staticOwner, $cached);
            }
            return $this->method($staticOwner ? $owner : $owner::class, (string) $method, $cached, $staticOwner);
        }

        if (!is_object($callable)) {
            throw new \LogicException('Unsupported callable representation.');
        }

        return $this->invokable($callable, $cached);
    }

    /** Inspect a string already validated as a native callable. */
    private function reflectString(string $callable, bool $cached): ?ReflectionFunctionAbstract
    {
        if ($cached) {
            $key = strtolower(str_starts_with($callable, '\\') ? substr($callable, 1) : $callable);
            if (isset($this->functions[$key])) {
                return $this->functions[$key];
            }
            $hit = $this->methods[$key] ?? null;
            if ($hit !== null && $hit->isPublic() && $hit->isStatic()) {
                return $hit;
            }
        }
        $separator = strrpos($callable, '::');
        if ($separator !== false) {
            $class = substr($callable, 0, $separator);
            $method = substr($callable, $separator + 2);

            // Native callable parameter validation can admit relative names in
            // this class's scope. Reject them before autoloading a pseudo-owner.
            if ($separator <= 6 || $class[0] === '\\') {
                static $functions = require_once self::FUNCTIONS;
                if (is_relative_callable_owner($class)) {
                    throw new TypeError('Relative callable owners require an explicitly captured Closure.');
                }
            }

            return $this->method($class, $method, $cached, staticOwner: true);
        }

        if (!$cached) {
            return new ReflectionFunction($callable);
        }
        static $loaded = require_once self::FUNCTION_REFLECTOR;

        return $this->functions[$key] ??= new CachedFunctionReflection($callable);
    }

    /** @param array<array-key, mixed> $callable */
    private function qualifiedMethod(array $callable, bool $staticOwner, bool $cached): ?ReflectionFunction
    {
        // The detached pair has already passed the native probe. A second
        // callable parameter check would emit duplicate deprecation diagnostics.
        // Native capture preserves which ancestor and called scope PHP selected.
        $closure = capture_callable($callable, deferAbstractDispatch: false);
        if ($closure === null) {
            return null;
        }
        if ($closure === $callable[0]) {
            return $this->closure($closure, $cached);
        }

        if ($cached) {
            static $loaded = require_once self::FUNCTION_REFLECTOR;
            $reflection = new CachedFunctionReflection($closure);
        } else {
            $reflection = new ReflectionFunction($closure);
        }
        if (CallableInspector::isMagicClosure($reflection)) {
            return null;
        }
        $scope = $reflection->getClosureScopeClass();
        if ($scope === null || $this->method($scope->getName(), $reflection->getName(), $cached, staticOwner: $staticOwner) === null) {
            return null;
        }
        return $reflection;
    }

    private function closure(Closure $closure, bool $cached): ?ReflectionFunction
    {
        if (!$cached) {
            return Reflection::tryCallable($closure, cached: false);
        }
        return ($this->closures[$closure] ?? null)?->get() ?? $this->cacheClosure($closure);
    }

    private function cacheClosure(Closure $closure): ?ReflectionFunction
    {
        static $loaded = require_once self::FUNCTION_REFLECTOR;
        $reflection = new CachedFunctionReflection($closure);
        if (CallableInspector::isMagicClosure($reflection)) {
            return null;
        }
        $this->closures ??= new WeakMap();
        $this->closures[$closure] = WeakReference::create($reflection);
        return $reflection;
    }

    /**
     * The object is already known to be callable. PHP also permits direct
     * invocation of __invoke declarations that are not public.
     */
    private function invokable(object $object, bool $cached): ReflectionMethod
    {
        $class = $object::class;
        if (!$cached) {
            return new ReflectionMethod($class, '__invoke');
        }

        // Share the same declaration cache with explicit method pairs.
        static $loaded = require_once self::METHOD_REFLECTOR;
        return $this->methods[strtolower($class) . '::__invoke'] ??= new CachedMethodReflection($class, '__invoke');
    }

    /** Validate visibility and dispatch for an explicit method route. */
    private function method(string $class, string $method, bool $cached, bool $staticOwner): ?ReflectionMethod
    {
        if ($cached) {
            $key = strtolower((str_starts_with($class, '\\') ? substr($class, 1) : $class) . '::' . $method);
            $reflection = $this->methods[$key] ?? null;
            if ($reflection !== null) {
                if ($reflection->isPublic() && (!$staticOwner || $reflection->isStatic())) {
                    return $reflection;
                }
                return null;
            }
        }

        if (!method_exists($class, $method)) {
            return null;
        }

        if ($cached) {
            static $loaded = require_once self::METHOD_REFLECTOR;
            $reflection = new CachedMethodReflection($class, $method);
        } else {
            $reflection = new ReflectionMethod($class, $method);
        }
        if (!$reflection->isPublic() || ($staticOwner && !$reflection->isStatic())) {
            return null;
        }

        return $cached ? ($this->methods[$key] ??= $reflection) : $reflection;
    }

    /** @param callable $callable */
    private function noConcreteSignature(mixed $callable): UnreflectableCallable
    {
        $name = match (true) {
            is_string($callable) => $callable,
            is_array($callable) => (is_object($callable[0]) ? $callable[0]::class : (string) $callable[0]) . '::' . $callable[1],
            default => get_debug_type($callable),
        };

        static $loaded = require_once __DIR__ . '/UnreflectableCallable.php';
        return new UnreflectableCallable(sprintf(
            'Callable %s is resolved through magic dispatch and has no concrete signature to reflect.',
            $name,
        ));
    }
}
