<?php

declare(strict_types=1);

namespace Componenta\Reflection\Internal;

use Closure;
use Error;
use Throwable;
use TypeError;

use function array_is_list;
use function count;
use function in_array;
use function is_array;
use function is_object;
use function is_string;
use function ltrim;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;

/**
 * Reject deprecated route representations before native probing or capture.
 * The caller has checked both numeric slots. Only native string checks occur here.
 *
 * @internal
 */
function is_modern_method_pair(mixed $owner, mixed $method): bool
{
    return is_string($method) && !str_contains($method, '::')
        && (!is_string($owner) || (strlen($owner) > 6 && $owner[0] !== '\\')
            || !is_relative_callable_owner($owner));
}

/** @internal */
function has_relative_callable_owner(string $value): bool
{
    $separator = strrpos($value, '::');
    return $separator !== false
        && ($separator <= 6 || $value[0] === '\\')
        && is_relative_callable_owner(substr($value, 0, $separator));
}

/** @internal */
function is_relative_callable_owner(string $owner): bool
{
    // Relative owner tokens contain at most six characters, apart from
    // leading namespace separators. Avoid normalizing ordinary class names.
    if (strlen($owner) > 6 && $owner[0] !== '\\') {
        return false;
    }
    return in_array(strtolower(ltrim($owner, '\\')), ['self', 'parent', 'static'], true);
}

/**
 * Native inspection in function scope: never inherit library class visibility.
 * The mixed return avoids a second native callable check.
 *
 * @internal
 * @return callable|null
 */
function inspect_callable(
    mixed $value,
    bool $deferAbstractDispatch = true,
    bool $allowDeprecatedForms = true,
): mixed {
    if (is_array($value)) {
        if (count($value) !== 2) {
            return null;
        }
        $ordered = array_is_list($value);
        if (!$ordered && !isset($value[0], $value[1])) {
            return null;
        }

        // The strict syntax filter performs no autoload or application calls.
        // Reject prohibited forms before copying either slot.
        if (!$allowDeprecatedForms && !is_modern_method_pair($value[0], $value[1])) {
            return null;
        }

        // Preserve key order and detach both reference slots before native
        // validation, which can execute application autoloaders.
        $value = $ordered ? [$value[0], $value[1]] : [1 => $value[1], 0 => $value[0]];
    } elseif (!$allowDeprecatedForms && is_string($value) && has_relative_callable_owner($value)) {
        return null;
    }

    try {
        return \is_callable($value) ? $value : null;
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

/** @internal */
function is_native_capture_error(Throwable $error, int $line): bool
{
    $origin = $error->getTrace()[0] ?? [];
    return $error->getFile() === __FILE__ && $error->getLine() === $line
        && ($origin['class'] ?? null) === Closure::class
        && $origin['function'] === 'fromCallable'
        && ($origin['file'] ?? null) === __FILE__
        && ($origin['line'] ?? null) === $line;
}

/** @internal Native capture without a redundant callability probe. */
function capture_callable(
    mixed $value,
    bool $deferAbstractDispatch = true,
    bool $allowDeprecatedForms = true,
): ?Closure {
    if ($value instanceof Closure) {
        return $value;
    }
    if (is_array($value)) {
        if (count($value) !== 2) {
            return null;
        }
        $ordered = array_is_list($value);
        if (!$ordered && !isset($value[0], $value[1])) {
            return null;
        }

        // The strict syntax filter performs no autoload or application calls.
        // Reject prohibited forms before copying either slot.
        if (!$allowDeprecatedForms && !is_modern_method_pair($value[0], $value[1])) {
            return null;
        }

        // Preserve key order and detach both reference slots before native
        // validation, which can execute application autoloaders.
        $value = $ordered ? [$value[0], $value[1]] : [1 => $value[1], 0 => $value[0]];
    } elseif (!is_string($value) && !is_object($value)) {
        return null;
    } elseif (!$allowDeprecatedForms && is_string($value) && has_relative_callable_owner($value)) {
        return null;
    }

    try {
        $line = __LINE__ + 2;
        // @phpstan-ignore argument.type (The native operation validates the route.)
        return Closure::fromCallable($value);
    } catch (Error $error) {
        if (!is_native_capture_error($error, $line)) {
            throw $error;
        }
        if ($error instanceof TypeError) {
            $previous = $error->getPrevious();
            if ($previous === null) {
                return null;
            }
            $error = $previous;
        }
        if ($deferAbstractDispatch && $error::class === Error::class
            && is_native_capture_error($error, $line)
            && str_starts_with($error->getMessage(), 'Cannot call abstract method ')
        ) {
            return null;
        }
        throw $error;
    }
}
