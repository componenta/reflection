<?php

declare(strict_types=1);

namespace Componenta\Reflection\Tests;

use Componenta\Reflection\ReflectionType;
use ErrorException;
use Generator;
use InvalidArgumentException;
use ReflectionFunction;
use stdClass;
use TypeError;

function intReflectionType(): \ReflectionType
{
    return (new ReflectionFunction(static fn (int $value) => null))->getParameters()[0]->getType()
        ?? throw new \LogicException('Expected reflected int type.');
}

function arrayReflectionType(): \ReflectionType
{
    return (new ReflectionFunction(static fn (array $value) => null))->getParameters()[0]->getType()
        ?? throw new \LogicException('Expected reflected array type.');
}

test('array coercion validates iterable keys during conversion', function (string $keyType): void {
    $type = arrayReflectionType();
    $iterator = (static function () use ($keyType): Generator {
        yield ($keyType === 'object' ? new stdClass() : ['invalid']) => 'value';
    })();

    expect(ReflectionType::canCoerce($type, $iterator))->toBeTrue()
        ->and(fn () => ReflectionType::coerce($type, $iterator))->toThrow(InvalidArgumentException::class, 'invalid array key');
})->with(['object', 'array']);

test('array conversion keeps native keys and checks iterable eligibility without iteration', function (): void {
    $type = arrayReflectionType();
    $traversals = 0;
    $iterator = (static function () use (&$traversals): Generator {
        ++$traversals;
        yield 'label' => 'first';
        yield 4 => 'second';
    })();

    expect(ReflectionType::canCoerce($type, $iterator))->toBeTrue()
        ->and($traversals)->toBe(0)
        ->and(ReflectionType::coerce($type, $iterator))->toBe(['label' => 'first', 4 => 'second'])
        ->and($traversals)->toBe(1);
});

test('array coercion propagates TypeError from application iterators', function (): void {
    $type = arrayReflectionType();
    $failure = new TypeError('Cannot access offset of type stdClass on array');
    $iterator = (static function () use ($failure): Generator {
        yield 'valid' => 'value';
        throw $failure;
    })();

    try {
        ReflectionType::coerce($type, $iterator);
    } catch (TypeError $error) {
        expect($error)->toBe($failure);
        return;
    }

    throw new \LogicException('Expected the application iterator failure.');
});

test('integer coercion rejects non-finite and overflowing numeric values', function (): void {
    $type = intReflectionType();

    foreach ([INF, -INF, NAN, 1.0e20, -1.0e20, '1e20'] as $value) {
        expect(ReflectionType::canCoerce($type, $value))->toBeFalse();
        expect(fn () => ReflectionType::coerce($type, $value))
            ->toThrow(InvalidArgumentException::class);
    }
});

test('integer coercion preserves supported weak numeric conversions', function (): void {
    $type = intReflectionType();

    expect(ReflectionType::canCoerce($type, 3.7))->toBeTrue()
        ->and(ReflectionType::coerce($type, 3.7))->toBe(3)
        ->and(ReflectionType::canCoerce($type, '3.7'))->toBeTrue()
        ->and(ReflectionType::coerce($type, '3.7'))->toBe(3)
        ->and(ReflectionType::canCoerce($type, true))->toBeTrue()
        ->and(ReflectionType::coerce($type, true))->toBe(1)
        ->and(ReflectionType::coerce($type, (string) PHP_INT_MAX))->toBe(PHP_INT_MAX)
        ->and(ReflectionType::coerce($type, (string) PHP_INT_MIN))->toBe(PHP_INT_MIN);
});

test('loose integer matching rejects values outside the platform integer range', function (): void {
    $type = intReflectionType();

    expect(ReflectionType::match($type, '42'))->toBeTrue()
        ->and(ReflectionType::match($type, 3.7))->toBeTrue()
        ->and(ReflectionType::match($type, INF))->toBeFalse()
        ->and(ReflectionType::match($type, NAN))->toBeFalse()
        ->and(ReflectionType::match($type, '1e20'))->toBeFalse();
});

test('decimal and scientific strings preserve the integer value and range', function (string $value, int $expected): void {
    $type = intReflectionType();

    expect(ReflectionType::match($type, $value))->toBeTrue()
        ->and(ReflectionType::canCoerce($type, $value))->toBeTrue()
        ->and(ReflectionType::coerce($type, $value))->toBe($expected);
})->with([
    'maximum with decimals' => [PHP_INT_MAX . '.0', PHP_INT_MAX],
    'minimum in scientific notation' => [PHP_INT_MIN . '0e-1', PHP_INT_MIN],
    'truncate near minimum' => [(PHP_INT_MIN + 1) . '.75', PHP_INT_MIN + 1],
    'truncate through a positive exponent' => ["\f +.00379e+3 \t", 3],
    'zero with a large exponent' => ['0e999999999999999999999', 0],
    'tiny with a large negative exponent' => ['-2e-999999999999999999999', 0],
]);

test('an out of range integer is rejected without casting warnings', function (string|float $value): void {
    $type = intReflectionType();
    set_error_handler(static function (int $level, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $level, $file, $line);
    });

    try {
        expect(ReflectionType::match($type, $value))->toBeFalse()
            ->and(ReflectionType::canCoerce($type, $value))->toBeFalse()
            ->and(fn () => ReflectionType::coerce($type, $value))->toThrow(InvalidArgumentException::class);
    } finally {
        restore_error_handler();
    }
})->with([
    'fraction above maximum' => [PHP_INT_MAX . '.1'],
    'fraction below minimum' => [PHP_INT_MIN . '.1'],
    'scientific value below minimum' => [PHP_INT_MIN . '1e-1'],
    'huge positive exponent' => ['2e999999999999999999999'],
    'float beyond maximum' => [-(float) PHP_INT_MIN],
]);

test('integer conversion preserves the exact inclusive lower floating point boundary', function (): void {
    $type = intReflectionType();
    $minimum = (float) PHP_INT_MIN;

    expect(ReflectionType::match($type, $minimum))->toBeTrue()
        ->and(ReflectionType::canCoerce($type, $minimum))->toBeTrue()
        ->and(ReflectionType::coerce($type, $minimum))->toBe(PHP_INT_MIN);
});

test('integer conversion checks the native range at the 32-bit floating boundaries', function (): void {
    $type = intReflectionType();

    expect(ReflectionType::coerce($type, 2147483647.0))->toBe(2147483647)
        ->and(ReflectionType::coerce($type, 2147483646.5))->toBe(2147483646)
        ->and(ReflectionType::coerce($type, -2147483647.5))->toBe(-2147483647);

    if (PHP_INT_SIZE === 4) {
        foreach ([2147483647.5, -2147483648.5] as $outside) {
            expect(ReflectionType::match($type, $outside))->toBeFalse()
                ->and(ReflectionType::canCoerce($type, $outside))->toBeFalse()
                ->and(fn () => ReflectionType::coerce($type, $outside))->toThrow(InvalidArgumentException::class);
        }

        return;
    }

    expect(ReflectionType::coerce($type, 2147483647.5))->toBe(2147483647)
        ->and(ReflectionType::coerce($type, -2147483648.5))->toBe(-2147483648);
});

test('integer conversion preserves exponent padding and truncation at zero', function (string $value, int $expected): void {
    $type = intReflectionType();

    expect(ReflectionType::canCoerce($type, $value))->toBeTrue()
        ->and(ReflectionType::coerce($type, $value))->toBe($expected);
})->with([
    'positive exponent with implicit zeroes' => ['1.25e3', 1250],
    'integer mantissa and positive exponent' => ['1e3', 1000],
    'exponent reaches the zero boundary' => ['12e-2', 0],
    'negative fraction truncates towards zero' => ['-3.2e-1', 0],
    'positive integer with surrounding whitespace' => ["\t +42 \n", 42],
]);

test('integer conversion rejects the first representable decimal string outside either signed boundary', function (): void {
    $type = intReflectionType();
    $above = substr((string) PHP_INT_MAX, 0, -1) . '8.0';
    $below = substr((string) PHP_INT_MIN, 0, -1) . '9.0';

    foreach ([$above, $below] as $value) {
        expect(ReflectionType::match($type, $value))->toBeFalse()
            ->and(ReflectionType::canCoerce($type, $value))->toBeFalse()
            ->and(fn () => ReflectionType::coerce($type, $value))->toThrow(InvalidArgumentException::class);
    }
});

