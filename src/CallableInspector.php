<?php

declare(strict_types=1);

namespace Componenta\Reflection;

use Closure;
use Error;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use TypeError;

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
        if ($value instanceof Closure) {
            return $value;
        }
        if (is_array($value)) {
            $value = self::methodPair($value, $allowDeprecatedForms);
            if ($value === null) {
                return null;
            }
        } elseif (!is_string($value) && !is_object($value)) {
            return null;
        } elseif (!$allowDeprecatedForms && is_string($value) && self::hasRelativeOwner($value)) {
            return null;
        }

        /** @var (Closure(mixed): bool)|null $probe */
        static $probe = null;
        $probe ??= Closure::bind(
            static fn (mixed $candidate): bool => is_callable($candidate),
            null,
            null,
        );

        try {
            if (!$probe($value)) {
                return null;
            }
            /** @var callable $value Native probe validated the detached candidate. */
            return $value;
        } catch (Error $error) {
            if (!$deferAbstractDispatch
                || $error::class !== Error::class
                || $error->getFile() !== __FILE__
                || ($error->getTrace()[0]['function'] ?? null) !== 'is_callable'
                || !str_starts_with($error->getMessage(), 'Cannot call abstract method ')
            ) {
                throw $error;
            }
            return null;
        }
    }

    public static function isCallable(mixed $value, bool $allowDeprecatedForms = true): bool
    {
        return self::tryInspect($value, allowDeprecatedForms: $allowDeprecatedForms) !== null;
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
        if ($value instanceof Closure) {
            return $value;
        }
        if (is_array($value)) {
            $value = self::methodPair($value, $allowDeprecatedForms);
            if ($value === null) {
                return null;
            }
        } elseif (!is_string($value) && !is_object($value)) {
            return null;
        } elseif (!$allowDeprecatedForms && is_string($value) && self::hasRelativeOwner($value)) {
            return null;
        }

        /** @var (Closure(mixed, bool): ?Closure)|null $capture */
        static $capture = null;
        $capture ??= Closure::bind(
            static function (mixed $candidate, bool $defer): ?Closure {
                try {
                    // The native operation itself validates mixed input; do not probe twice.
                    $line = __LINE__ + 2;
                    // @phpstan-ignore argument.type (Invalid native routes are handled below.)
                    return Closure::fromCallable($candidate);
                } catch (Error $error) {
                    $origin = $error->getTrace()[0] ?? [];
                    if ($error->getFile() !== __FILE__ || $error->getLine() !== $line
                        || ($origin['class'] ?? null) !== Closure::class
                        || $origin['function'] !== 'fromCallable'
                        || ($origin['file'] ?? null) !== __FILE__
                        || ($origin['line'] ?? null) !== $line
                    ) {
                        throw $error;
                    }
                    if ($error instanceof TypeError) {
                        $previous = $error->getPrevious();
                        if ($previous === null) {
                            return null;
                        }
                        $error = $previous;
                    }
                    $origin = $error->getTrace()[0] ?? [];
                    if ($defer && $error::class === Error::class
                        && $error->getFile() === __FILE__ && $error->getLine() === $line
                        && ($origin['class'] ?? null) === Closure::class
                        && $origin['function'] === 'fromCallable'
                        && ($origin['file'] ?? null) === __FILE__ && ($origin['line'] ?? null) === $line
                        && str_starts_with($error->getMessage(), 'Cannot call abstract method ')
                    ) {
                        return null;
                    }
                    throw $error;
                }
            },
            null,
            null,
        );

        return $capture($value, $deferAbstractDispatch);
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array{0: object|string, 1: string}|null
     */
    private static function methodPair(array $value, bool $allowDeprecatedForms): ?array
    {
        if (count($value) !== 2 || !isset($value[0], $value[1])) {
            return null;
        }

        $owner = $value[0];
        $method = $value[1];
        if ((!is_string($owner) && !is_object($owner)) || !is_string($method)) {
            return null;
        }
        if (!$allowDeprecatedForms && (str_contains($method, '::')
            || (is_string($owner) && self::isRelativeOwner($owner)))
        ) {
            return null;
        }

        // Select both slots before any probe can autoload application code.
        return array_key_first($value) === 0 ? [$owner, $method] : [1 => $method, 0 => $owner];
    }

    private static function hasRelativeOwner(string $value): bool
    {
        $separator = strrpos($value, '::');
        return $separator !== false && self::isRelativeOwner(substr($value, 0, $separator));
    }

    private static function isRelativeOwner(string $owner): bool
    {
        return in_array(strtolower(ltrim($owner, '\\')), ['self', 'parent', 'static'], true);
    }

    /** A captured magic route has no concrete callable declaration to inspect. */
    public static function isMagicClosure(ReflectionFunctionAbstract $reflection): bool
    {
        if (!$reflection instanceof ReflectionFunction || !$reflection->isInternal()
            || ($scope = $reflection->getClosureScopeClass()) === null
        ) {
            return false;
        }

        $name = $reflection->getName();
        if (!$scope->hasMethod($name)) {
            return true;
        }

        $method = $scope->getMethod($name);
        return !$method->isInternal() || $method->getDeclaringClass()->getName() !== $scope->getName();
    }

    /** Includes the instance-specific native Closure::__invoke reflector. */
    public static function isClosureDeclaration(ReflectionFunctionAbstract $reflection): bool
    {
        return $reflection->isClosure()
            || ($reflection instanceof ReflectionMethod
                && $reflection->getDeclaringClass()->getName() === Closure::class
                && strcasecmp($reflection->getName(), '__invoke') === 0);
    }
}
