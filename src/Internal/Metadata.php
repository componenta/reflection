<?php

declare(strict_types=1);

namespace Componenta\Reflection\Internal;

use Componenta\Reflection\Reflection;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionConstant;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionObject;
use ReflectionParameter;
use ReflectionProperty;
use Reflector;
use WeakMap;

use function array_key_exists;
use function count;
use function method_exists;
use function strtolower;

/** @internal Read and cache attribute definitions without retaining their instances. */
final class Metadata
{
    private const int METADATA_MISS_CACHE_LIMIT = 16;

    /** @var WeakMap<Reflector, array<string, list<ReflectionAttribute<object>>|null>>|null */
    private ?WeakMap $metadata = null;

    /**
     * @template T of object
     * @param ReflectionFunctionAbstract|ReflectionClass<covariant object>|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector
     * @param class-string<T>|null $name
     * @return list<T>|null
     */
    public function getMetadata(
        ReflectionFunctionAbstract|ReflectionClass|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector,
        ?string $name,
    ): ?array {
        /** @var list<ReflectionAttribute<T>>|null $definitions */
        $definitions = $this->definitions($reflector, $name);
        if ($definitions === null) {
            return null;
        }
        return count($definitions) === 1
            ? [$definitions[0]->newInstance()]
            : $this->instantiateMetadata($definitions);
    }

    /**
     * @template T of object
     * @param ReflectionClass<covariant object> $reflector
     * @param class-string<T>|null $name
     * @return array<string, list<T>>
     */
    public function getDeepMetadata(ReflectionClass $reflector, ?string $name, ?DeepMetadataIndex $index): array
    {
        if ($index !== null && $reflector instanceof CachedClassReflection) {
            /** @var list<array{string, list<ReflectionAttribute<T>>}> $definitions */
            $definitions = $index->definitions($reflector, $name);
            $result = [];
            foreach ($definitions as [$path, $attributes]) {
                $result[$path] = count($attributes) === 1
                    ? [$attributes[0]->newInstance()]
                    : $this->instantiateMetadata($attributes);
            }
            return $result;
        }

        // Attribute constructors can change a caller-owned reflector.
        /** @var list<array{string, list<ReflectionAttribute<T>>}> $definitions */
        $definitions = [];
        [$className, $reflector, $classDefinitions, $ownerName] = $this->deepClassDefinitions($reflector, $name);
        if ($classDefinitions !== null) {
            $definitions[] = [$className, $classDefinitions];
        }

        foreach ($ownerName === null ? $reflector->getMethods() : $this->readDeepMembers($reflector, $ownerName, 'getMethods') as $method) {
            $this->appendMetadataDefinitions($definitions, $className . '::' . $method->getName() . '()', $method, $name);
        }

        foreach ($ownerName === null ? $reflector->getProperties() : $this->readDeepMembers($reflector, $ownerName, 'getProperties') as $property) {
            $this->appendMetadataDefinitions($definitions, $className . '::$' . $property->getName(), $property, $name);

            foreach ($property->getHooks() as $hook) {
                $this->appendMetadataDefinitions($definitions, $className . '::' . $hook->getName() . '()', $hook, $name);
            }
        }

        foreach ($ownerName === null ? $reflector->getReflectionConstants() : $this->readDeepMembers($reflector, $ownerName, 'getReflectionConstants') as $constant) {
            $this->appendMetadataDefinitions($definitions, $className . '::' . $constant->getName(), $constant, $name);
        }

        $result = [];
        foreach ($definitions as [$path, $attributes]) {
            $result[$path] = $this->instantiateMetadata($attributes);
        }

        return $result;
    }

    /**
     * @template T of object
     * @param ReflectionClass<covariant object> $reflector
     * @param class-string<T> $name
     * @return T|null
     */
    public function getFirstDeepMetadata(ReflectionClass $reflector, string $name): ?object
    {
        [, $reflector, $classDefinitions, $ownerName] = $this->deepClassDefinitions($reflector, $name);
        if ($classDefinitions !== null) {
            return $classDefinitions[0]->newInstance();
        }

        foreach ($ownerName === null ? $reflector->getMethods() : $this->readDeepMembers($reflector, $ownerName, 'getMethods') as $method) {
            $attribute = Reflection::getFirstMetadata($method, $name);
            if ($attribute !== null) {
                return $attribute;
            }
        }

        foreach ($ownerName === null ? $reflector->getProperties() : $this->readDeepMembers($reflector, $ownerName, 'getProperties') as $property) {
            $attribute = Reflection::getFirstMetadata($property, $name);
            if ($attribute !== null) {
                return $attribute;
            }

            foreach ($property->getHooks() as $hook) {
                $attribute = Reflection::getFirstMetadata($hook, $name);
                if ($attribute !== null) {
                    return $attribute;
                }
            }
        }

        foreach ($ownerName === null ? $reflector->getReflectionConstants() : $this->readDeepMembers($reflector, $ownerName, 'getReflectionConstants') as $constant) {
            $attribute = Reflection::getFirstMetadata($constant, $name);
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
    public function hasDeepMetadata(ReflectionClass $reflector, string $name): bool
    {
        [, $reflector, $classDefinitions, $ownerName] = $this->deepClassDefinitions($reflector, $name);
        if ($classDefinitions !== null) {
            return true;
        }

        foreach ($ownerName === null ? $reflector->getMethods() : $this->readDeepMembers($reflector, $ownerName, 'getMethods') as $method) {
            if (Reflection::hasMetadata($method, $name)) {
                return true;
            }
        }

        foreach ($ownerName === null ? $reflector->getProperties() : $this->readDeepMembers($reflector, $ownerName, 'getProperties') as $property) {
            if (Reflection::hasMetadata($property, $name)) {
                return true;
            }

            foreach ($property->getHooks() as $hook) {
                if (Reflection::hasMetadata($hook, $name)) {
                    return true;
                }
            }
        }

        foreach ($ownerName === null ? $reflector->getReflectionConstants() : $this->readDeepMembers($reflector, $ownerName, 'getReflectionConstants') as $constant) {
            if (Reflection::hasMetadata($constant, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @template T of object
     * @param ReflectionClass<covariant object> $reflector
     * @param class-string<T>|null $name
     * @return array{class-string, ReflectionClass<covariant object>, list<ReflectionAttribute<T>>|null, class-string|null}
     */
    private function deepClassDefinitions(ReflectionClass $reflector, ?string $name): array
    {
        // Load native readers before an application autoloader can retarget the source.
        if ($reflector::class !== ReflectionClass::class) {
            static $loaded = require_once __DIR__ . '/NativeReflector.php';
        }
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

        $definitions = $this->definitions($reflector, $name);
        // Custom attribute readers may retarget the borrowed reflector during a read.
        if ($ownerName !== null && NativeReflector::className($reflector) !== $ownerName) {
            $reflector = new ReflectionClass($ownerName);
            $ownerName = null;
            $definitions = $this->definitions($reflector, $name);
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
    private function readDeepMembers(ReflectionClass $reflector, string $ownerName, string $query): array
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
    public function definitions(
        ReflectionFunctionAbstract|ReflectionClass|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector,
        ?string $name,
    ): ?array {
        if (!$reflector instanceof CachedClassReflection
            && !$reflector instanceof CachedFunctionReflection
            && !$reflector instanceof CachedMethodReflection
            && !$reflector instanceof CachedObjectReflection
        ) {
            $definitions = $this->attributeDefinitions($reflector, $name);
            return $definitions === [] ? null : $definitions;
        }

        $cache = $this->metadata ??= new WeakMap();
        $key = $name === null ? 'all' : 'name:' . strtolower($name);
        $byName = $cache[$reflector] ?? [];

        if (array_key_exists($key, $byName)) {
            return $byName[$key];
        }

        $definitions = $this->attributeDefinitions($reflector, $name);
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
    private function attributeDefinitions(
        ReflectionFunctionAbstract|ReflectionClass|ReflectionParameter|ReflectionClassConstant|ReflectionConstant|ReflectionProperty $reflector,
        ?string $name,
    ): array {
        if (!$reflector instanceof ReflectionConstant) {
            /** @var list<ReflectionAttribute<object>> */
            return $reflector->getAttributes($name);
        }

        $method = $this->constantAttributeMethod();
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
    private function appendMetadataDefinitions(
        array &$result,
        string $path,
        ReflectionFunctionAbstract|ReflectionClass|ReflectionParameter|ReflectionClassConstant|ReflectionProperty $reflector,
        ?string $name,
    ): void {
        /** @var list<ReflectionAttribute<T>>|null $definitions */
        $definitions = $this->definitions($reflector, $name);
        if ($definitions !== null) {
            $result[] = [$path, $definitions];
        }
    }

    /**
     * @template T of object
     * @param list<ReflectionAttribute<T>> $definitions
     * @return list<T>
     */
    private function instantiateMetadata(array $definitions): array
    {
        $instances = [];
        foreach ($definitions as $definition) {
            $instances[] = $definition->newInstance();
        }

        return $instances;
    }

    private function constantAttributeMethod(): string
    {
        return 'getAttributes';
    }
}
