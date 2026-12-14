<?php

declare(strict_types=1);

namespace Componenta\Reflection\Internal;

use Generator;
use ReflectionAttribute;
use WeakMap;

use function array_key_exists;
use function strtolower;

/**
 * A lazy index for immutable, library-owned class declarations.
 * No object reflector, attribute instance, query result or application value
 * is retained. Only native attribute definitions are indexed.
 *
 * @internal
 * @phpstan-type Entry array{string, list<ReflectionAttribute<object>>}
 */
final class DeepMetadataIndex
{
    private const int MISS_LIMIT = 16;

    /** @var WeakMap<CachedClassReflection<covariant object>, self>|null */
    private static ?WeakMap $indexes = null;

    /** @var list<Entry>|null */
    private ?array $all = null;

    /** @var array<string, list<Entry>> */
    private array $byName = [];

    /** @var array<string, ReflectionAttribute<object>|null> */
    private array $first = [];

    private int $misses = 0;

    private function __construct() {}

    /** @param CachedClassReflection<covariant object> $reflector */
    public static function for(CachedClassReflection $reflector): self
    {
        $indexes = self::$indexes ??= new WeakMap();
        return $indexes[$reflector] ??= new self();
    }

    public static function clear(): void
    {
        self::$indexes = null;
    }

    /**
     * Short lookups keep their original short-circuit behavior until the full
     * index is needed. Cache hits and a bounded number of negative queries.
     * Repeated distinct misses justify building the complete declaration index.
     *
     * @param CachedClassReflection<covariant object> $reflector
     * @return ReflectionAttribute<object>|null
     */
    public function first(CachedClassReflection $reflector, string $name): ?ReflectionAttribute
    {
        $key = strtolower($name);
        if ($this->all !== null) {
            return $this->byName[$key][0][1][0] ?? null;
        }

        if (array_key_exists($key, $this->first)) {
            return $this->first[$key];
        }

        // A class-level hit does not require a generator or a member path.
        $attribute = $reflector->getAttributes($name)[0] ?? null;
        if ($attribute !== null) {
            return $this->first[$key] = $attribute;
        }

        if ($this->misses >= self::MISS_LIMIT) {
            // Stop repeatedly scanning for arbitrary absent names. The full
            // index grows only with declared attributes, not query strings.
            return $this->definitions($reflector, $name)[0][1][0] ?? null;
        }

        foreach (self::scanMembers($reflector, $name) as [, $attributes]) {
            return $this->first[$key] = $attributes[0];
        }

        ++$this->misses;
        return $this->first[$key] = null;
    }

    /**
     * Build the name index for a full traversal or repeated distinct misses.
     * Publish the complete index before any attribute constructor can run.
     *
     * @param CachedClassReflection<covariant object> $reflector
     * @return list<Entry>
     */
    public function definitions(CachedClassReflection $reflector, ?string $name): array
    {
        if ($this->all === null) {
            $all = [];
            $byName = [];
            foreach (self::scan($reflector, null) as [$path, $attributes]) {
                $entry = [$path, $attributes];
                $all[] = $entry;
                // A declaration with one attribute can share the same tuple
                // in both indexes, without allocating another list or path.
                if (count($attributes) === 1) {
                    $byName[strtolower($attributes[0]->getName())][] = $entry;
                    continue;
                }
                $groups = [];
                foreach ($attributes as $attribute) {
                    $groups[strtolower($attribute->getName())][] = $attribute;
                }
                foreach ($groups as $key => $group) {
                    $byName[$key][] = [$path, $group];
                }
            }
            $this->byName = $byName;
            $this->all = $all;
            $this->first = [];
            $this->misses = 0;
        }

        return $name === null ? $this->all : ($this->byName[strtolower($name)] ?? []);
    }

    /**
     * Only called with an immutable class reflector, never a ReflectionObject
     * (which may initialize a lazy object) or a caller-defined subclass.
     *
     * @param CachedClassReflection<covariant object> $reflector
     * @return Generator<int, Entry>
     */
    private static function scan(CachedClassReflection $reflector, ?string $name): Generator
    {
        $class = $reflector->getName();
        $attributes = $reflector->getAttributes($name);
        if ($attributes !== []) {
            yield [$class, $attributes];
        }

        yield from self::scanMembers($reflector, $name);
    }

    /**
     * @param CachedClassReflection<covariant object> $reflector
     * @return Generator<int, Entry>
     */
    private static function scanMembers(CachedClassReflection $reflector, ?string $name): Generator
    {
        $class = $reflector->getName();
        foreach ($reflector->getMethods() as $method) {
            $attributes = $method->getAttributes($name);
            if ($attributes !== []) {
                yield [$class . '::' . $method->getName() . '()', $attributes];
            }
        }

        foreach ($reflector->getProperties() as $property) {
            $attributes = $property->getAttributes($name);
            if ($attributes !== []) {
                yield [$class . '::$' . $property->getName(), $attributes];
            }
            foreach ($property->getHooks() as $hook) {
                $attributes = $hook->getAttributes($name);
                if ($attributes !== []) {
                    yield [$class . '::' . $hook->getName() . '()', $attributes];
                }
            }
        }

        foreach ($reflector->getReflectionConstants() as $constant) {
            $attributes = $constant->getAttributes($name);
            if ($attributes !== []) {
                yield [$class . '::' . $constant->getName(), $attributes];
            }
        }
    }
}
