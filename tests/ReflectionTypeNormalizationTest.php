<?php

declare(strict_types=1);

namespace Componenta\Reflection\Tests;

use Componenta\Reflection\ReflectionType;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;

trait RelativeTypeTrait
{
    public function acceptSelf(self $value): void {}
}

final class RelativeTypeConsumer
{
    use RelativeTypeTrait;
}

test('type name normalization handles missing and nullable types', function (): void {
    $untyped = (new ReflectionFunction(static fn ($value) => null))->getParameters()[0]->getType();
    $nullable = (new ReflectionFunction(static fn (?int $value) => null))->getParameters()[0]->getType();
    $mixed = (new ReflectionFunction(static fn (mixed $value) => null))->getParameters()[0]->getType();

    expect($untyped)->toBeNull()
        ->and($nullable)->not->toBeNull()
        ->and($mixed)->not->toBeNull()
        ->and(ReflectionType::getTypeNames($untyped))->toBe([])
        ->and(ReflectionType::getTypeNames($nullable))->toBe(['int', 'null'])
        ->and(ReflectionType::contains($nullable, 'null'))->toBeTrue()
        ->and(ReflectionType::getTypeNames($mixed))->toBe(['mixed']);
});

test('trait relative types require a consuming class scope', function (): void {
    $traitMethod = new ReflectionMethod(RelativeTypeTrait::class, 'acceptSelf');
    $traitType = $traitMethod->getParameters()[0]->getType();
    $traitScope = new ReflectionClass(RelativeTypeTrait::class);

    expect($traitType)->not->toBeNull();

    expect(fn () => ReflectionType::getTypeNames($traitType, $traitScope))
        ->toThrow(InvalidArgumentException::class, 'consuming class context');

    $consumerMethod = new ReflectionMethod(RelativeTypeConsumer::class, 'acceptSelf');
    $consumerType = $consumerMethod->getParameters()[0]->getType();
    $consumerScope = new ReflectionClass(RelativeTypeConsumer::class);

    expect($consumerType)->not->toBeNull()
        ->and(ReflectionType::match(
            $consumerType,
            new RelativeTypeConsumer(),
            strict: true,
            scope: $consumerScope,
        ))->toBeTrue()
        ->and(ReflectionType::contains(
            $consumerType,
            RelativeTypeConsumer::class,
            $consumerScope,
        ))->toBeTrue();
});

trait RelativeUnionTypeTrait
{
    public function accept(\stdClass|self $value): void {}
}

test('type membership preserves DNF deduplication order and full relative scope validation', function (): void {
    $type = (new ReflectionFunction(static fn ((FirstType&SecondType)|(FirstType&ThirdType)|null $value) => null))
        ->getParameters()[0]->getType();

    expect(ReflectionType::getTypeNames($type))->toBe([FirstType::class, SecondType::class, ThirdType::class, 'null'])
        ->and(ReflectionType::contains($type, FirstType::class))->toBeTrue()
        ->and(ReflectionType::contains($type, 'null'))->toBeTrue()
        ->and(ReflectionType::contains($type, 'int'))->toBeFalse();

    $relative = new ReflectionMethod(RelativeUnionTypeTrait::class, 'accept')->getParameters()[0]->getType();
    $scope = new ReflectionClass(RelativeUnionTypeTrait::class);
    // Even an earlier matching ordinary branch must not hide an invalid
    // later relative scope during declaration-name membership queries.
    expect(fn () => ReflectionType::contains($relative, \stdClass::class, $scope))
        ->toThrow(InvalidArgumentException::class, 'consuming class context')
        ->and(fn () => ReflectionType::getTypeNames($relative, $scope))
        ->toThrow(InvalidArgumentException::class, 'consuming class context');
});
