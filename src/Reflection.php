<?php

declare(strict_types=1);

namespace Componenta\Reflection;

use Closure;
use Componenta\Reflection\Internal\CachedClassReflection;
use Componenta\Reflection\Internal\CachedFunctionReflection;
use Componenta\Reflection\Internal\CachedMethodReflection;
use Componenta\Reflection\Internal\CachedObjectReflection;
use Componenta\Reflection\Internal\CompositeTypeMembers;
use Componenta\Reflection\Internal\DeepMetadataIndex;
use Componenta\Reflection\Internal\NativeReflector;
use Componenta\Reflection\Internal\UnreflectableCallable;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionConstant;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionObject;
use ReflectionParameter;
use ReflectionProperty;
use Reflector;
use TypeError;
use WeakMap;
use WeakReference;

use function Componenta\Reflection\Internal\capture_callable;
use function Componenta\Reflection\Internal\is_relative_callable_owner;
use function Componenta\Reflection\Internal\inspect_callable;

final class Reflection
{
    private const int METADATA_MISS_CACHE_LIMIT = 16;

    /** @var array<string, ReflectionClass<covariant object>> */
    private static array $classes = [];

    /** @var array<string, ReflectionFunction> */
    private static array $functions = [];

    /** @var array<string, ReflectionMethod> */
    private static array $methods = [];

    /** @var WeakMap<Closure, WeakReference<ReflectionFunction>>|null */
    private static ?WeakMap $closures = null;

    /** @var WeakMap<object, WeakReference<ReflectionObject<covariant object>>>|null */
    private static ?WeakMap $objects = null;

    /** @var WeakMap<Reflector, array<string, list<ReflectionAttribute<object>>|null>>|null */
    private static ?WeakMap $metadata = null;

    /**
     * @template T of object
     * @param ReflectionFunctionAbstract|ReflectionClass<covariant object>|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector
     * @param class-string<T>|null $name
     * @return list<T>|null
     */
    public static function getMetadata(
        ReflectionFunctionAbstract|ReflectionClass|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector,
        ?string $name = null,
    ): ?array {
        /** @var list<ReflectionAttribute<T>>|null $definitions */
        $definitions = self::metadataDefinitions($reflector, $name);
        return $definitions === null ? null : self::instantiateMetadata($definitions);
    }

    /**
     * @template T of object
     * @param ReflectionFunctionAbstract|ReflectionClass<covariant object>|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector
     * @param class-string<T> $name
     * @return T|null
     */
    public static function getFirstMetadata(
        ReflectionFunctionAbstract|ReflectionClass|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector,
        string $name,
    ): ?object {
        $definitions = self::metadataDefinitions($reflector, $name);
        if ($definitions === null) {
            return null;
        }

        /** @var T $instance */
        $instance = $definitions[0]->newInstance();

        return $instance;
    }

    /**
     * @param ReflectionFunctionAbstract|ReflectionClass<covariant object>|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector
     * @param class-string $name
     */
    public static function hasMetadata(
        ReflectionFunctionAbstract|ReflectionClass|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector,
        string $name,
    ): bool {
        return self::metadataDefinitions($reflector, $name) !== null;
    }

    /** @return ReflectionFunctionAbstract|ReflectionClass<covariant object>|null */
    public static function reflect(mixed $value): ReflectionFunctionAbstract|ReflectionClass|ReflectionObject|null
    {
        $callable = inspect_callable($value);
        if ($callable !== null) {
            return is_string($callable)
                ? self::reflectString($callable, true)
                : self::reflectNonStringCallable($callable);
        }

        return match (true) {
            is_object($value) => self::object($value),
            is_string($value) => self::class($value),
            default => null,
        };
    }

    /** @param callable $callable */
    public static function callable(callable|array $callable): ReflectionFunctionAbstract
    {
        if (is_string($callable)) {
            return self::reflectString($callable, true)
                ?? throw self::noConcreteSignature($callable);
        }
        if (is_object($callable)) {
            return $callable instanceof Closure
                ? (self::closure($callable, true) ?? throw self::noConcreteSignature($callable))
                : self::invokable($callable, true);
        }
        if (is_array($callable)) {
            $callable = inspect_callable($callable, deferAbstractDispatch: false);
            if ($callable === null) {
                throw new TypeError(sprintf(
                    '%s(): Argument #1 ($callable) must be of type callable, array given.',
                    __METHOD__,
                ));
            }
        }

        return self::reflectNonStringCallable($callable)
            ?? throw self::noConcreteSignature($callable);
    }

    /**
     * Return a concrete reflector or null for invalid and magic-dispatched routes.
     * Disable caching for callers that must own an independent native reflector.
     * Autoloader exceptions are propagated.
     */
    public static function tryCallable(mixed $value, bool $cached = true): ?ReflectionFunctionAbstract
    {
        if ($value instanceof Closure) {
            return self::closure($value, $cached);
        }
        $callable = inspect_callable($value);
        if ($callable === null) {
            return null;
        }

        return is_string($callable)
            ? self::reflectString($callable, $cached)
            : self::reflectNonStringCallable($callable, $cached);
    }

    /** @param callable $callable */
    private static function reflectNonStringCallable(mixed $callable, bool $cached = true): ?ReflectionFunctionAbstract
    {
        if ($callable instanceof Closure) {
            return self::closure($callable, $cached);
        }

        if (is_array($callable)) {
            [$owner, $method] = $callable;
            $staticOwner = is_string($owner);
            if (!$staticOwner && $owner instanceof Closure && strcasecmp((string) $method, '__invoke') === 0) {
                return self::closure($owner, $cached);
            }
            if (str_contains((string) $method, '::')) {
                return self::qualifiedMethod($callable, $staticOwner, $cached);
            }
            return self::method($staticOwner ? $owner : $owner::class, (string) $method, $cached, $staticOwner);
        }

        if (!is_object($callable)) {
            throw new \LogicException('Unsupported callable representation.');
        }

        return self::invokable($callable, $cached);
    }

    /** Inspect a string already validated as a native callable. */
    private static function reflectString(string $callable, bool $cached): ?ReflectionFunctionAbstract
    {
        $separator = strrpos($callable, '::');
        if ($separator !== false) {
            $class = substr($callable, 0, $separator);
            $method = substr($callable, $separator + 2);

            // Native callable parameter validation can admit relative names in
            // this class's scope. Reject them before autoloading a pseudo-owner.
            if (($separator <= 6 || $class[0] === '\\') && is_relative_callable_owner($class)) {
                throw new TypeError('Relative callable owners require an explicitly captured Closure.');
            }

            return self::method($class, $method, $cached, staticOwner: true);
        }

        if (!$cached) {
            return new ReflectionFunction($callable);
        }
        $key = self::functionKey($callable);

        return self::$functions[$key] ??= new CachedFunctionReflection($callable);
    }

    /**
     * @template T of object
     * @param T $object
     * @return ReflectionObject<T>
     */
    public static function object(object $object): ReflectionObject
    {
        $cache = self::$objects ??= new WeakMap();
        /** @var ReflectionObject<T>|null $reflection */
        $reflection = ($cache[$object] ?? null)?->get();
        if ($reflection === null) {
            $reflection = new CachedObjectReflection($object);
            $cache[$object] = WeakReference::create($reflection);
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
        $key = self::classKey($class);
        if (isset(self::$classes[$key])) {
            /** @var ReflectionClass<new<T>> */
            return self::$classes[$key];
        }

        if (!class_exists($class)
            && !interface_exists($class, false)
            && !trait_exists($class, false)
            && !enum_exists($class, false)
        ) {
            return null;
        }

        /** @var class-string<new<T>> $class */
        $reflection = new CachedClassReflection($class);
        /** @var ReflectionClass<new<T>> */
        return self::$classes[$key] ??= $reflection;
    }

    /**
     * @template T of object
     * @param ReflectionClass<covariant object> $reflector
     * @param class-string<T>|null $name
     * @return array<string, list<T>>
     */
    public static function getDeepMetadata(ReflectionClass $reflector, ?string $name = null): array
    {
        if ($reflector instanceof CachedClassReflection) {
            /** @var list<array{string, list<ReflectionAttribute<T>>}> $definitions */
            $definitions = DeepMetadataIndex::for($reflector)->definitions($reflector, $name);
            $result = [];
            foreach ($definitions as [$path, $attributes]) {
                $result[$path] = self::instantiateMetadata($attributes);
            }
            return $result;
        }

        // Attribute constructors can change a caller-owned reflector.
        /** @var list<array{string, list<ReflectionAttribute<T>>}> $definitions */
        $definitions = [];
        [$className, $reflector, $classDefinitions, $ownerName] = self::deepClassDefinitions($reflector, $name);
        if ($classDefinitions !== null) {
            $definitions[] = [$className, $classDefinitions];
        }

        foreach ($ownerName === null ? $reflector->getMethods() : self::readDeepMembers($reflector, $ownerName, 'getMethods') as $method) {
            self::appendMetadataDefinitions($definitions, $className . '::' . $method->getName() . '()', $method, $name);
        }

        foreach ($ownerName === null ? $reflector->getProperties() : self::readDeepMembers($reflector, $ownerName, 'getProperties') as $property) {
            self::appendMetadataDefinitions($definitions, $className . '::$' . $property->getName(), $property, $name);

            foreach ($property->getHooks() as $hook) {
                self::appendMetadataDefinitions($definitions, $className . '::' . $hook->getName() . '()', $hook, $name);
            }
        }

        foreach ($ownerName === null ? $reflector->getReflectionConstants() : self::readDeepMembers($reflector, $ownerName, 'getReflectionConstants') as $constant) {
            self::appendMetadataDefinitions($definitions, $className . '::' . $constant->getName(), $constant, $name);
        }

        $result = [];
        foreach ($definitions as [$path, $attributes]) {
            $result[$path] = self::instantiateMetadata($attributes);
        }

        return $result;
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
            /** @var T|null */
            return DeepMetadataIndex::for($reflector)->first($reflector, $name)?->newInstance();
        }

        [, $reflector, $classDefinitions, $ownerName] = self::deepClassDefinitions($reflector, $name);
        if ($classDefinitions !== null) {
            return $classDefinitions[0]->newInstance();
        }

        foreach ($ownerName === null ? $reflector->getMethods() : self::readDeepMembers($reflector, $ownerName, 'getMethods') as $method) {
            $attribute = self::getFirstMetadata($method, $name);
            if ($attribute !== null) {
                return $attribute;
            }
        }

        foreach ($ownerName === null ? $reflector->getProperties() : self::readDeepMembers($reflector, $ownerName, 'getProperties') as $property) {
            $attribute = self::getFirstMetadata($property, $name);
            if ($attribute !== null) {
                return $attribute;
            }

            foreach ($property->getHooks() as $hook) {
                $attribute = self::getFirstMetadata($hook, $name);
                if ($attribute !== null) {
                    return $attribute;
                }
            }
        }

        foreach ($ownerName === null ? $reflector->getReflectionConstants() : self::readDeepMembers($reflector, $ownerName, 'getReflectionConstants') as $constant) {
            $attribute = self::getFirstMetadata($constant, $name);
            if ($attribute !== null) {
                return $attribute;
            }
        }

        return null;
    }

    /**
     * @param ReflectionClass<covariant object> $reflector
     * @param class-string $name
     */
    public static function hasDeepMetadata(ReflectionClass $reflector, string $name): bool
    {
        if ($reflector instanceof CachedClassReflection) {
            return DeepMetadataIndex::for($reflector)->first($reflector, $name) !== null;
        }

        [, $reflector, $classDefinitions, $ownerName] = self::deepClassDefinitions($reflector, $name);
        if ($classDefinitions !== null) {
            return true;
        }

        foreach ($ownerName === null ? $reflector->getMethods() : self::readDeepMembers($reflector, $ownerName, 'getMethods') as $method) {
            if (self::hasMetadata($method, $name)) {
                return true;
            }
        }

        foreach ($ownerName === null ? $reflector->getProperties() : self::readDeepMembers($reflector, $ownerName, 'getProperties') as $property) {
            if (self::hasMetadata($property, $name)) {
                return true;
            }

            foreach ($property->getHooks() as $hook) {
                if (self::hasMetadata($hook, $name)) {
                    return true;
                }
            }
        }

        foreach ($ownerName === null ? $reflector->getReflectionConstants() : self::readDeepMembers($reflector, $ownerName, 'getReflectionConstants') as $constant) {
            if (self::hasMetadata($constant, $name)) {
                return true;
            }
        }

        return false;
    }

    public static function clearReflectors(): void
    {
        self::$classes = [];
        self::$functions = [];
        self::$methods = [];
        self::$closures = null;
        self::$objects = null;
        self::$metadata = null;
        NativeReflector::clear();
        CompositeTypeMembers::clear();
        DeepMetadataIndex::clear();
    }

    /**
     * @template T of object
     * @param ReflectionClass<covariant object> $reflector
     * @param class-string<T>|null $name
     * @return array{class-string, ReflectionClass<covariant object>, list<ReflectionAttribute<T>>|null, class-string|null}
     */
    private static function deepClassDefinitions(ReflectionClass $reflector, ?string $name): array
    {
        $ownerName = match ($reflector::class) {
            ReflectionClass::class, ReflectionObject::class, CachedClassReflection::class, CachedObjectReflection::class => null,
            default => NativeReflector::className($reflector),
        };
        $className = $reflector->getName();
        // Read the path offered by the caller and keep the native declaration selected at entry.
        if ($ownerName !== null && NativeReflector::className($reflector) !== $ownerName) {
            $reflector = new ReflectionClass($ownerName);
            $ownerName = null;
        }

        $definitions = self::metadataDefinitions($reflector, $name);
        // Custom attribute readers may retarget the borrowed reflector during a read.
        if ($ownerName !== null && NativeReflector::className($reflector) !== $ownerName) {
            $reflector = new ReflectionClass($ownerName);
            $ownerName = null;
            $definitions = self::metadataDefinitions($reflector, $name);
        }
        if ($reflector::class === ReflectionObject::class) {
            // Reading properties can initialize the reflected object.
            $ownerName = $className;
        }

        /** @var list<ReflectionAttribute<T>>|null $definitions */
        return [$className, $reflector, $definitions, $ownerName];
    }

    /**
     * @param ReflectionClass<covariant object> $reflector
     * @param class-string $ownerName
     * @param 'getMethods'|'getProperties'|'getReflectionConstants' $query
     * @return ($query is 'getMethods' ? list<ReflectionMethod> : ($query is 'getProperties' ? list<ReflectionProperty> : list<ReflectionClassConstant>))
     */
    private static function readDeepMembers(ReflectionClass $reflector, string $ownerName, string $query): array
    {
        if (NativeReflector::className($reflector) === $ownerName) {
            $members = $reflector->$query();
            if (NativeReflector::className($reflector) === $ownerName) {
                return $members;
            }
        }

        return new ReflectionClass($ownerName)->$query();
    }

    /**
     * @param ReflectionFunctionAbstract|ReflectionClass<covariant object>|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector
     * @return list<ReflectionAttribute<object>>|null
     */
    private static function metadataDefinitions(
        ReflectionFunctionAbstract|ReflectionClass|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector,
        ?string $name,
    ): ?array {
        if (!$reflector instanceof CachedClassReflection
            && !$reflector instanceof CachedFunctionReflection
            && !$reflector instanceof CachedMethodReflection
            && !$reflector instanceof CachedObjectReflection
        ) {
            $definitions = self::attributeDefinitions($reflector, $name);
            return $definitions === [] ? null : $definitions;
        }

        $cache = self::$metadata ??= new WeakMap();
        $key = $name === null ? 'all' : 'name:' . strtolower($name);
        $byName = $cache[$reflector] ?? [];

        if (array_key_exists($key, $byName)) {
            return $byName[$key];
        }

        $definitions = self::attributeDefinitions($reflector, $name);
        if ($definitions === [] && $name !== null && count($byName) >= self::METADATA_MISS_CACHE_LIMIT) {
            // Only observed definitions and a bounded set of misses belong in this cache.
            return null;
        }
        $byName[$key] = $definitions === [] ? null : $definitions;
        $cache[$reflector] = $byName;

        return $byName[$key];
    }

    /**
     * @param ReflectionFunctionAbstract|ReflectionClass<covariant object>|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector
     * @return list<ReflectionAttribute<object>>
     */
    private static function attributeDefinitions(
        ReflectionFunctionAbstract|ReflectionClass|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector,
        ?string $name,
    ): array {
        if (!$reflector instanceof ReflectionConstant) {
            /** @var list<ReflectionAttribute<object>> */
            return $reflector->getAttributes($name);
        }

        $method = self::constantAttributeMethod();
        if (!method_exists($reflector, $method)) {
            return [];
        }

        /** @var list<ReflectionAttribute<object>> $attributes */
        $attributes = new ReflectionMethod($reflector, $method)->invoke($reflector, $name);

        return $attributes;
    }

    /**
     * @template T of object
     * @param list<array{string, list<ReflectionAttribute<T>>}> $result
     * @param-out list<array{string, list<ReflectionAttribute<T>>}> $result
     * @param ReflectionFunctionAbstract|ReflectionClass<covariant object>|ReflectionParameter|ReflectionClassConstant|ReflectionProperty $reflector
     * @param class-string<T>|null $name
     */
    private static function appendMetadataDefinitions(
        array &$result,
        string $path,
        ReflectionFunctionAbstract|ReflectionClass|ReflectionParameter|ReflectionClassConstant|ReflectionProperty $reflector,
        ?string $name,
    ): void {
        /** @var list<ReflectionAttribute<T>>|null $definitions */
        $definitions = self::metadataDefinitions($reflector, $name);
        if ($definitions !== null) {
            $result[] = [$path, $definitions];
        }
    }

    /**
     * @template T of object
     * @param list<ReflectionAttribute<T>> $definitions
     * @return list<T>
     */
    private static function instantiateMetadata(array $definitions): array
    {
        $instances = [];
        foreach ($definitions as $definition) {
            $instances[] = $definition->newInstance();
        }

        return $instances;
    }

    private static function constantAttributeMethod(): string
    {
        return 'getAttributes';
    }

    /** @param array<array-key, mixed> $callable */
    private static function qualifiedMethod(array $callable, bool $staticOwner, bool $cached): ?ReflectionFunction
    {
        // The detached pair has already passed the native probe. A second
        // callable parameter check would emit duplicate deprecation diagnostics.
        // Native capture preserves which ancestor and called scope PHP selected.
        $closure = capture_callable($callable, deferAbstractDispatch: false);
        if ($closure === null) {
            return null;
        }
        if ($closure === $callable[0]) {
            return self::closure($closure, $cached);
        }

        $reflection = $cached ? new CachedFunctionReflection($closure) : new ReflectionFunction($closure);
        if (CallableInspector::isMagicClosure($reflection)) {
            return null;
        }
        $scope = $reflection->getClosureScopeClass();
        if ($scope === null || self::method($scope->getName(), $reflection->getName(), $cached, staticOwner: $staticOwner) === null) {
            return null;
        }
        return $reflection;
    }

    private static function closure(Closure $closure, bool $cached): ?ReflectionFunction
    {
        if (!$cached) {
            $reflection = new ReflectionFunction($closure);
            return CallableInspector::isMagicClosure($reflection) ? null : $reflection;
        }
        $cache = self::$closures ??= new WeakMap();
        $reflection = ($cache[$closure] ?? null)?->get();
        if ($reflection === null) {
            $reflection = new CachedFunctionReflection($closure);
            if (CallableInspector::isMagicClosure($reflection)) {
                return null;
            }
            $cache[$closure] = WeakReference::create($reflection);
        }
        return $reflection;
    }

    /**
     * The object is already known to be callable. PHP also permits direct
     * invocation of __invoke declarations that are not public.
     */
    private static function invokable(object $object, bool $cached): ReflectionMethod
    {
        $class = $object::class;
        if (!$cached) {
            return new ReflectionMethod($class, '__invoke');
        }

        // Share the same declaration cache with explicit method pairs.
        return self::$methods[strtolower($class) . '::__invoke'] ??= new CachedMethodReflection($class, '__invoke');
    }

    /** Validate visibility and dispatch for an explicit method route. */
    private static function method(string $class, string $method, bool $cached, bool $staticOwner): ?ReflectionMethod
    {
        if ($cached) {
            $key = self::classKey($class) . '::' . strtolower($method);
            $reflection = self::$methods[$key] ?? null;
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

        $reflection = $cached ? new CachedMethodReflection($class, $method) : new ReflectionMethod($class, $method);
        if (!$reflection->isPublic() || ($staticOwner && !$reflection->isStatic())) {
            return null;
        }

        return $cached ? (self::$methods[$key] ??= $reflection) : $reflection;
    }

    /** @param callable $callable */
    private static function noConcreteSignature(mixed $callable): UnreflectableCallable
    {
        $name = match (true) {
            is_string($callable) => $callable,
            is_array($callable) => (is_object($callable[0]) ? $callable[0]::class : (string) $callable[0]) . '::' . $callable[1],
            default => get_debug_type($callable),
        };

        return new UnreflectableCallable(sprintf(
            'Callable %s is resolved through magic dispatch and has no concrete signature to reflect.',
            $name,
        ));
    }

    private static function classKey(string $class): string
    {
        return strtolower(str_starts_with($class, '\\') ? substr($class, 1) : $class);
    }

    private static function functionKey(string $function): string
    {
        return strtolower(ltrim($function, '\\'));
    }
}
