<?php

declare(strict_types=1);

namespace Componenta\Reflection\Internal;

use InvalidArgumentException;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType as NativeReflectionType;
use ReflectionUnionType;

use function array_unique;
use function array_values;
use function in_array;
use function sprintf;
use function strcasecmp;
use function strlen;
use function strtolower;

/** @internal Collect type names and check membership without converting values. */
final class TypeNames
{
    private const string RULES = __DIR__ . '/TypeOperations.php';

    private function __construct() {}

    /**
     * @param ReflectionClass<covariant object>|class-string|null $scope
     * @return list<string>
     */
    public static function getTypeNames(
        ?NativeReflectionType $type,
        ReflectionClass|string|null $scope,
    ): array {
        if ($type === null) {
            return [];
        }

        if ($scope === null && $type instanceof ReflectionNamedType) {
            $name = $type->getName();
            return $type->allowsNull() && $name !== 'mixed' && $name !== 'null' ? [$name, 'null'] : [$name];
        }
        if ($scope !== null) {
            static $loaded = require_once self::RULES;
        }
        $names = [];
        self::collectTypeNames($type, is_string($scope) ? TypeOperations::resolveScope($scope) : $scope, $names);

        // A named type contributes at most its name and a distinct null.
        return $type instanceof ReflectionNamedType ? $names : array_values(array_unique($names));
    }

    /** @param ReflectionClass<covariant object>|class-string|null $scope */
    public static function contains(
        ?NativeReflectionType $type,
        string $typeName,
        ReflectionClass|string|null $scope,
    ): bool {
        if ($type === null) {
            return false;
        }

        if ($scope === null && $type::class === ReflectionNamedType::class) {
            $name = $type->getName();
            if ($typeName === $name) {
                return true;
            }
            if ($typeName === 'null') {
                return $type->allowsNull() && $name !== 'mixed';
            }
        }

        // Resolve the entire declaration, including invalid relative scopes
        // in later branches, as getTypeNames() does. Membership does not
        // need deduplication or reindexing.
        if ($scope !== null) {
            static $loaded = require_once self::RULES;
        }
        $names = [];
        self::collectTypeNames($type, is_string($scope) ? TypeOperations::resolveScope($scope) : $scope, $names);
        if (in_array($typeName, $names, true)) {
            return true;
        }
        if ($scope === null && strlen($typeName) <= 6) {
            static $relativeLoaded = require_once self::RULES;
            if (!in_array(strtolower($typeName), TypeOperations::RELATIVE_KEYWORDS, true)) {
                return false;
            }
            foreach ($names as $name) {
                if (strcasecmp($name, $typeName) === 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param ReflectionClass<covariant object>|null $scope
     * @param list<string> $names
     */
    private static function collectTypeNames(
        NativeReflectionType $type,
        ?ReflectionClass $scope,
        array &$names,
    ): void {
        if ($type instanceof ReflectionNamedType) {
            // A missing scope preserves the exact spelling even for relative names.
            $name = $scope === null ? $type->getName() : TypeOperations::resolveNamedTypeName($type, $scope);
            $names[] = $name;

            if ($type->allowsNull() && $name !== 'mixed' && $name !== 'null') {
                $names[] = 'null';
            }

            return;
        }

        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $subType) {
                self::collectTypeNames($subType, $scope, $names);
            }
            return;
        }

        throw new InvalidArgumentException(sprintf('Unsupported type: %s', $type::class));
    }
}
