<?php

declare(strict_types=1);

namespace Componenta\Reflection\Internal;

use Componenta\Arrayable\Arrayable;
use Componenta\Reflection\CallableInspector;
use Componenta\Reflection\Reflection;
use Componenta\Reflection\ReflectionType;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType as NativeReflectionType;
use ReflectionUnionType;
use Stringable;
use TypeError;

use function count;
use function get_debug_type;
use function in_array;
use function is_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_iterable;
use function is_numeric;
use function is_object;
use function is_resource;
use function is_scalar;
use function is_string;
use function ltrim;
use function preg_match;
use function sprintf;
use function str_pad;
use function strcmp;
use function strlen;
use function strtolower;
use function substr;
use function trim;

/** @internal Native matching and conversion rules shared by named and composite types. */
final class TypeOperations
{
    public const array RELATIVE_KEYWORDS = ['self', 'parent', 'static'];

    private function __construct() {}

    /** @return ReflectionClass<object> */
    public static function resolveScope(string $scope): ReflectionClass
    {
        $reflection = Reflection::class($scope);
        if ($reflection === null) {
            throw new InvalidArgumentException(sprintf(
                'Invalid reflection type scope: %s.',
                $scope,
            ));
        }

        return $reflection;
    }

    /**
     * Scope autoload and custom readers can rebind either slot before the
     * native callable probe. With native types alone the probe detaches them.
     *
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>|null
     */
    private static function snapshotPair(array $value): ?array
    {
        return count($value) === 2 ? CallableInspector::snapshot($value) : null;
    }

    /**
     * @param ReflectionClass<covariant object>|class-string|null $scope
     */
    public static function matchType(
        NativeReflectionType $type,
        mixed $var,
        bool $strict,
        ReflectionClass|string|null $scope,
    ): bool {
        if (is_array($var)) {
            if ($scope === null && $type::class === ReflectionNamedType::class) {
                if ($type->getName() === 'callable') {
                    return CallableInspector::tryInspect($var) !== null;
                }
            } elseif ($scope !== null || $type::class !== ReflectionUnionType::class) {
                $var = self::snapshotPair($var) ?? $var;
            }
        }
        if (is_string($scope)) {
            $scope = self::resolveScope($scope);
        }
        if ($type instanceof ReflectionNamedType) {
            if ($type->allowsNull() && $var === null) {
                return true;
            }

            if ($type->isBuiltin()) {
                return self::matchBuiltinType($type->getName(), $var, $strict);
            }

            $name = self::resolveNamedTypeName($type, $scope);

            return is_object($var) && $var instanceof $name;
        }

        if ($type instanceof ReflectionUnionType) {
            return self::matchesOrdinaryMember($type->getTypes(), $var, $strict, $scope, $callable)
                || ($callable !== null && CallableInspector::tryInspect($var) !== null);
        }

        if ($type instanceof ReflectionIntersectionType) {
            if ($type::class === ReflectionIntersectionType::class) {
                // Native intersections contain only class and interface names.
                // Derived type readers still go through the full matcher below.
                foreach ($type->getTypes() as $member) {
                    $name = $member->getName();
                    if (!is_object($var) || !$var instanceof $name) {
                        return false;
                    }
                }
                return true;
            }
            foreach ($type->getTypes() as $subType) {
                if (!self::matchType($subType, $var, $strict, $scope)) {
                    return false;
                }
            }

            return true;
        }

        throw new InvalidArgumentException(sprintf('Unsupported type: %s', $type::class));
    }

    /**
     * Finish matching ordinary members before probing a callable. Retain the
     * deferred declaration so coercion can return the exact pair validated.
     *
     * @param array<NativeReflectionType> $members
     * @param ReflectionClass<covariant object>|null $scope
     * @param-out ReflectionNamedType|null $callable
     */
    private static function matchesOrdinaryMember(
        array $members,
        mixed $value,
        bool $strict,
        ?ReflectionClass $scope,
        ?ReflectionNamedType &$callable,
    ): bool {
        $callable = null;
        foreach ($members as $member) {
            $name = $member instanceof ReflectionNamedType ? $member->getName() : null;
            if ($name === 'callable') {
                $callable = $member;
                continue;
            }
            // Only native members have immutable names. Do not skip any
            // overridden readers or probe a callable before an array match.
            if ($member::class === ReflectionNamedType::class) {
                if ($name === 'array' && is_array($value)) {
                    return true;
                }
                if ($member->isBuiltin()) {
                    if (($value === null && $member->allowsNull()) || self::matchBuiltinType($name, $value, $strict)) {
                        return true;
                    }
                    continue;
                }
            }
            if (self::matchType($member, $value, $strict, $scope)) {
                return true;
            }
        }
        return false;
    }

    private static function matchBuiltinType(string $typeName, mixed $var, bool $strict): bool
    {
        return match ($typeName) {
            'mixed' => true,
            'null' => $var === null,
            'object' => is_object($var),
            'array' => is_array($var),
            'bool' => is_bool($var),
            'int' => $strict ? is_int($var) : self::integerValue($var) !== null,
            'float' => $strict ? is_float($var) : is_numeric($var),
            'string' => $strict ? is_string($var) : is_string($var) || $var instanceof Stringable,
            'false' => $var === false,
            'true' => $var === true,
            'callable' => CallableInspector::tryInspect($var) !== null,
            'iterable' => is_iterable($var),
            'resource' => is_resource($var),
            'never', 'void' => false,
            default => false,
        };
    }

    /** @param ReflectionClass<covariant object>|class-string|null $scope */
    public static function canCoerceType(
        NativeReflectionType $type,
        mixed $value,
        ReflectionClass|string|null $scope,
    ): bool {
        if (is_array($value) && ($scope !== null
            || ($type::class !== ReflectionNamedType::class && $type::class !== ReflectionUnionType::class)
        )) {
            $value = self::snapshotPair($value) ?? $value;
        }
        if (is_string($scope)) {
            $scope = self::resolveScope($scope);
        }
        if ($type instanceof ReflectionNamedType) {
            return self::canCoerceNamedType($type, $value, $scope);
        }

        if ($type instanceof ReflectionIntersectionType) {
            return self::matchType($type, $value, strict: true, scope: $scope);
        }

        if ($type instanceof ReflectionUnionType) {
            $members = $type->getTypes();
            if (self::matchesOrdinaryMember($members, $value, true, $scope, $callable)
                || ($callable !== null && CallableInspector::tryInspect($value) !== null)
            ) {
                return true;
            }

            // Native union members are immutable. Preserve the previous
            // two-read behavior for caller-defined ReflectionUnionType
            // subclasses, whose overridden getter can be stateful.
            if ($type::class !== ReflectionUnionType::class) {
                $members = $type->getTypes();
            }

            $coercible = 0;
            foreach ($members as $subType) {
                if ($subType instanceof ReflectionNamedType && $subType->getName() === 'callable') {
                    continue;
                }
                if (!self::canCoerceType($subType, $value, $scope)) {
                    continue;
                }

                ++$coercible;
                if ($coercible > 1) {
                    return false;
                }
            }

            return $coercible === 1;
        }

        throw new InvalidArgumentException(sprintf('Unsupported type: %s', $type::class));
    }

    /** @param ReflectionClass<covariant object>|null $scope */
    private static function canCoerceNamedType(
        ReflectionNamedType $type,
        mixed $value,
        ?ReflectionClass $scope,
    ): bool {
        if ($value === null) {
            return $type->allowsNull();
        }

        if (!$type->isBuiltin()) {
            return self::matchType($type, $value, strict: true, scope: $scope);
        }

        return match ($type->getName()) {
            'mixed' => true,
            'int' => is_bool($value) || self::integerValue($value) !== null,
            'float' => is_int($value)
                || is_float($value)
                || is_bool($value)
                || (is_string($value) && is_numeric($value)),
            'string' => is_scalar($value) || $value instanceof Stringable,
            'bool' => is_scalar($value),
            'array' => is_array($value) || is_iterable($value) || $value instanceof Arrayable,
            'object' => is_object($value) || is_array($value),
            'iterable' => is_iterable($value),
            'callable' => CallableInspector::tryInspect($value) !== null,
            'null', 'false', 'true', 'resource' => self::matchBuiltinType($type->getName(), $value, strict: true),
            'never', 'void' => false,
            default => self::matchBuiltinType($type->getName(), $value, strict: true),
        };
    }

    /**
     * @param ReflectionClass<covariant object>|class-string|null $scope
     */
    public static function coerceType(
        NativeReflectionType $type,
        mixed $value,
        ReflectionClass|string|null $scope,
    ): mixed {
        // Preserve the original value and its references for a matching array branch.
        $pair = null;
        if (is_array($value)) {
            if ($scope === null && $type::class === ReflectionNamedType::class) {
                if ($type->getName() === 'callable') {
                    return CallableInspector::tryInspect($value) ?? throw self::coercionException($type, $value);
                }
            } elseif ($scope !== null || $type::class !== ReflectionUnionType::class) {
                $pair = self::snapshotPair($value);
            }
        }
        if (is_string($scope)) {
            $scope = self::resolveScope($scope);
        }
        if ($type instanceof ReflectionNamedType) {
            return self::coerceNamedType($type, $value, $scope, $pair);
        }

        if ($type instanceof ReflectionIntersectionType) {
            if (self::matchType($type, $value, strict: true, scope: $scope)) {
                return $value;
            }

            throw self::coercionException($type, $value);
        }

        if ($type instanceof ReflectionUnionType) {
            $members = $type->getTypes();
            if (self::matchesOrdinaryMember($members, $value, true, $scope, $callableMember)) {
                return $value;
            }

            // Return the validated pair when the callable branch matches.
            if ($callableMember !== null && ($callable = CallableInspector::tryInspect($pair ?? $value)) !== null) {
                return $callable;
            }

            $candidate = null;
            $convertedInt = null;
            $nativeUnion = $type::class === ReflectionUnionType::class;
            foreach ($members as $subType) {
                if ($subType === $callableMember) {
                    continue;
                }
                // The conversion is pure for a native int member. Keep the
                // exact result locally rather than parsing a numeric string
                // twice. Still test every candidate for ambiguity.
                if ($nativeUnion && $subType instanceof ReflectionNamedType && $subType->getName() === 'int') {
                    $convertedInt = is_bool($value) ? (int) $value : self::integerValue($value);
                    if ($convertedInt === null) {
                        continue;
                    }
                } elseif (!self::canCoerceType($subType, $value, $scope)) {
                    continue;
                }

                if ($candidate !== null) {
                    throw new InvalidArgumentException(sprintf(
                        'Value of type %s has an ambiguous coercion to %s.',
                        get_debug_type($value),
                        ReflectionType::toString($type),
                    ));
                }

                $candidate = $subType;
            }

            if ($candidate === null) {
                throw self::coercionException($type, $value);
            }

            return $convertedInt ?? self::coerceType($candidate, $value, $scope);
        }

        throw new InvalidArgumentException(sprintf('Unsupported type: %s', $type::class));
    }

    /**
     * @param ReflectionClass<covariant object>|null $scope
     * @param array<array-key, mixed>|null $pair
     */
    private static function coerceNamedType(
        ReflectionNamedType $type,
        mixed $value,
        ?ReflectionClass $scope,
        ?array $pair,
    ): mixed {
        if ($value === null && $type->allowsNull()) {
            return null;
        }

        if (!$type->isBuiltin()) {
            if (self::matchType($type, $value, strict: true, scope: $scope)) {
                return $value;
            }

            throw self::coercionException($type, $value);
        }

        $name = $type->getName();
        if ($name === 'int') {
            return (is_bool($value) ? (int) $value : self::integerValue($value))
                ?? throw self::coercionException($type, $value);
        }
        if ($name === 'callable') {
            return CallableInspector::tryInspect($pair ?? $value) ?? throw self::coercionException($type, $value);
        }

        // These conversions already validate their own inputs. Only skip the
        // redundant native eligibility check; derived getters retain their
        // original observable read sequence.
        $direct = $type::class === ReflectionNamedType::class
            && ($name === 'float' || $name === 'string' || $name === 'array');
        if (!$direct && !self::canCoerceNamedType($type, $value, $scope)) {
            throw self::coercionException($type, $value);
        }

        return match ($name) {
            'float' => self::coerceToFloat($value, $direct ? $type : null),
            'string' => self::coerceToString($value, $direct ? $type : null),
            'bool' => (bool) $value,
            'array' => self::coerceToArray($value, $direct ? $type : null),
            'object' => is_object($value) ? $value : (object) $value,
            default => $value,
        };
    }

    private static function integerValue(mixed $value): ?int
    {
        return match (true) {
            is_int($value) => $value,
            is_float($value) && self::floatFitsInt($value) => (int) $value,
            is_string($value) => self::integerFromString($value),
            default => null,
        };
    }

    private static function floatFitsInt(float $value): bool
    {
        // On 64-bit PHP the floating-point comparison rounds PHP_INT_MAX up.
        return is_finite($value) && $value >= PHP_INT_MIN && $value <= PHP_INT_MAX
            && $value < -(float) PHP_INT_MIN;
    }

    private static function integerFromString(string $value): ?int
    {
        if (!is_numeric($value)) {
            return null;
        }

        $number = +$value;
        if (is_int($number)) {
            return $number;
        }

        // Decimal and scientific notation need exact digit arithmetic near the platform limits.
        $value = trim($value, " \t\n\r\v\f");
        if (preg_match('/\A([+-]?)([0-9]*)(?:\.([0-9]*))?(?:[eE]([+-]?[0-9]+))?\z/', $value, $parts) !== 1) {
            return null;
        }
        $fraction = $parts[3] ?? '';
        $digits = ltrim($parts[2] . $fraction, '0');
        if ($digits === '') {
            return 0;
        }

        $negative = $parts[1] === '-';
        $limit = $negative
            ? substr((string) PHP_INT_MIN, 1)
            : (string) PHP_INT_MAX;
        $limitLength = strlen($limit);
        $exponent = (int) ($parts[4] ?? '0');
        $wholeLength = strlen($digits) - strlen($fraction);

        // Check the exponent before adding it or allocating any zero padding.
        if ($exponent <= -$wholeLength) {
            return 0;
        }
        if ($exponent > $limitLength - $wholeLength) {
            return null;
        }
        $wholeLength += $exponent;
        $whole = str_pad(substr($digits, 0, $wholeLength), $wholeLength, '0');
        if ($wholeLength === $limitLength) {
            $comparison = strcmp($whole, $limit);
            if ($comparison > 0 || ($comparison === 0 && trim(substr($digits, $wholeLength), '0') !== '')) {
                return null;
            }
        }

        return (int) ($negative ? '-' . $whole : $whole);
    }

    private static function coerceToFloat(mixed $value, ?NativeReflectionType $type = null): float
    {
        if (is_float($value)) {
            return $value;
        }

        if (is_int($value) || is_bool($value) || (is_string($value) && is_numeric($value))) {
            return (float) $value;
        }

        throw $type !== null ? self::coercionException($type, $value) : new InvalidArgumentException(sprintf(
            'Value of type %s cannot be coerced to float.',
            get_debug_type($value),
        ));
    }

    private static function coerceToString(mixed $value, ?NativeReflectionType $type = null): string
    {
        if (is_scalar($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        throw $type !== null ? self::coercionException($type, $value) : new InvalidArgumentException(sprintf(
            'Value of type %s cannot be coerced to string.',
            get_debug_type($value),
        ));
    }

    /** @return array<array-key, mixed> */
    private static function coerceToArray(mixed $value, ?NativeReflectionType $type = null): array
    {
        if (is_array($value)) {
            return $value;
        }

        if ($value instanceof Arrayable) {
            return $value->toArray();
        }

        if (is_iterable($value)) {
            try {
                return iterator_to_array($value);
            } catch (TypeError $error) {
                if ($error->getFile() !== __FILE__ || ($error->getTrace()[0]['function'] ?? null) !== 'iterator_to_array') {
                    throw $error;
                }

                throw new InvalidArgumentException('Cannot coerce iterable with an invalid array key.', previous: $error);
            }
        }

        throw $type !== null ? self::coercionException($type, $value) : new InvalidArgumentException(sprintf(
            'Value of type %s cannot be coerced to array.',
            get_debug_type($value),
        ));
    }

    /** @param ReflectionClass<covariant object>|null $scope */
    public static function resolveNamedTypeName(
        ReflectionNamedType $type,
        ?ReflectionClass $scope,
    ): string {
        $name = $type->getName();
        // An unresolved trait type can retain the keyword's original case.
        if (strlen($name) > 6) {
            return $name;
        }
        $relative = strtolower($name);
        if (!in_array($relative, self::RELATIVE_KEYWORDS, true)) {
            return $name;
        }

        if ($scope === null) {
            throw new InvalidArgumentException(sprintf(
                'Type "%s" requires declaring class context.',
                $name,
            ));
        }

        if ($scope->isTrait()) {
            throw new InvalidArgumentException(sprintf(
                'Type "%s" cannot be resolved from trait %s without the consuming class context.',
                $name,
                $scope->getName(),
            ));
        }

        if ($relative === 'self' || $relative === 'static') {
            return $scope->getName();
        }

        $parent = $scope->getParentClass();
        if ($parent === false) {
            throw new InvalidArgumentException(sprintf(
                'Type "parent" cannot be resolved because %s has no parent class.',
                $scope->getName(),
            ));
        }

        return $parent->getName();
    }

    private static function coercionException(NativeReflectionType $type, mixed $value): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf(
            'Value of type %s cannot be coerced to %s.',
            get_debug_type($value),
            ReflectionType::toString($type),
        ));
    }
}
