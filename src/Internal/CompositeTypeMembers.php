<?php

declare(strict_types=1);

namespace Componenta\Reflection\Internal;

use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionUnionType;
use WeakMap;

/** @internal Reuse only immutable native composite type structure. */
final class CompositeTypeMembers
{
    /** @var WeakMap<ReflectionUnionType|ReflectionIntersectionType, array<ReflectionNamedType|ReflectionIntersectionType>>|null */
    private static ?WeakMap $cache = null;

    private function __construct() {}

    /** @return array<ReflectionNamedType|ReflectionIntersectionType> */
    public static function get(ReflectionUnionType|ReflectionIntersectionType $type): array
    {
        // Derived readers may be stateful and may return different members.
        if ($type::class !== ReflectionUnionType::class && $type::class !== ReflectionIntersectionType::class) {
            return $type->getTypes();
        }

        $cache = self::$cache ??= new WeakMap();
        return $cache[$type] ??= $type->getTypes();
    }

    public static function clear(): void
    {
        self::$cache = null;
    }
}
