<?php

declare(strict_types=1);

namespace Componenta\Reflection;

use Componenta\Reflection\Internal\TypeNames;
use Componenta\Reflection\Internal\TypeOperations;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionType as NativeReflectionType;

use function class_exists;

/** @phpstan-type Scope ReflectionClass<covariant object>|class-string|null */
final class ReflectionType
{
    // A direct first-use load keeps application autoloaders out of route selection.
    private const string RULES = __DIR__ . '/Internal/TypeOperations.php';

    /** @param Scope $scope */
    public static function match(
        ?NativeReflectionType $type,
        mixed $var,
        bool $strict = false,
        ReflectionClass|string|null $scope = null,
    ): bool {
        if ($type === null) {
            return true;
        }

        if (!class_exists(TypeOperations::class, false)) {
            require_once self::RULES;
        }
        return TypeOperations::matchType($type, $var, $strict, $scope);
    }

    /** @param Scope $scope */
    public static function canCoerce(
        NativeReflectionType $type,
        mixed $value,
        ReflectionClass|string|null $scope = null,
    ): bool {
        if (!class_exists(TypeOperations::class, false)) {
            require_once self::RULES;
        }
        return TypeOperations::canCoerceType($type, $value, $scope);
    }

    /**
     * @param Scope $scope
     * @throws InvalidArgumentException When the conversion is impossible or ambiguous.
     */
    public static function coerce(
        NativeReflectionType $type,
        mixed $value,
        ReflectionClass|string|null $scope = null,
    ): mixed {
        if (!class_exists(TypeOperations::class, false)) {
            require_once self::RULES;
        }
        return TypeOperations::coerceType($type, $value, $scope);
    }

    public static function toString(NativeReflectionType $type): string
    {
        return (string) $type;
    }

    /**
     * @param Scope $scope
     * @return list<string>
     */
    public static function getTypeNames(
        ?NativeReflectionType $type,
        ReflectionClass|string|null $scope = null,
    ): array {
        if (!class_exists(TypeNames::class, false)) {
            require_once __DIR__ . '/Internal/TypeNames.php';
        }
        return TypeNames::getTypeNames($type, $scope);
    }

    /** @param Scope $scope */
    public static function contains(
        ?NativeReflectionType $type,
        string $typeName,
        ReflectionClass|string|null $scope = null,
    ): bool {
        if (!class_exists(TypeNames::class, false)) {
            require_once __DIR__ . '/Internal/TypeNames.php';
        }
        return TypeNames::contains($type, $typeName, $scope);
    }
}
