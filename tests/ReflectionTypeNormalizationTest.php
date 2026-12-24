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

class RelativeReturnParent {}

trait UnresolvedRelativeTypes
{
    public function parentValue(parent $value): void {}
    public function selfValue(self $value): void {}
    public function lateValue(): static { return $this; }
    public function mixedCase(?SeLf $child, PARENT $base): void {}
}

final class RelativeReturnChild extends RelativeReturnParent
{
    use UnresolvedRelativeTypes;
}

test('trait relative keywords resolve regardless of their spelling', function (int $position, array $names): void {
    $type = new ReflectionMethod(UnresolvedRelativeTypes::class, 'mixedCase')->getParameters()[$position]->getType();
    $scope = RelativeReturnChild::class;
    $value = new $names[0]();

    expect(ReflectionType::getTypeNames($type, $scope))->toBe($names)
        ->and(ReflectionType::contains($type, $names[0], $scope))->toBeTrue()
        ->and(ReflectionType::match($type, $value, strict: true, scope: $scope))->toBeTrue()
        ->and(ReflectionType::canCoerce($type, $value, $scope))->toBeTrue()
        ->and(ReflectionType::coerce($type, $value, $scope))->toBe($value)
        ->and(fn () => ReflectionType::match($type, $value))->toThrow(InvalidArgumentException::class, 'requires declaring class context')
        ->and(fn () => ReflectionType::getTypeNames($type, UnresolvedRelativeTypes::class))
        ->toThrow(InvalidArgumentException::class, 'consuming class context');
})->with([
    'nullable self' => [0, [RelativeReturnChild::class, 'null']],
    'parent' => [1, [RelativeReturnParent::class]],
]);

test('unresolved relative membership ignores case and preserves the declared spelling', function (): void {
    [$child, $base] = new ReflectionMethod(UnresolvedRelativeTypes::class, 'mixedCase')->getParameters();
    $static = new ReflectionMethod(UnresolvedRelativeTypes::class, 'lateValue')->getReturnType();

    expect(ReflectionType::getTypeNames($child->getType()))->toBe(['SeLf', 'null'])
        ->and(ReflectionType::contains($child->getType(), 'self'))->toBeTrue()
        ->and(ReflectionType::contains($base->getType(), 'Parent'))->toBeTrue()
        ->and(ReflectionType::contains($static, 'STATIC'))->toBeTrue()
        ->and(ReflectionType::contains($base->getType(), 'self'))->toBeFalse()
        ->and(ReflectionType::contains($child->getType(), 'self', RelativeReturnChild::class))->toBeFalse();
});

test('relative type operations accept a valid class name as the declaring scope', function (): void {
    $scope = RelativeReturnChild::class;
    $child = new RelativeReturnChild();
    $parent = new RelativeReturnParent();
    $self = (new ReflectionMethod(UnresolvedRelativeTypes::class, 'selfValue'))->getParameters()[0]->getType();
    $parentType = (new ReflectionMethod(UnresolvedRelativeTypes::class, 'parentValue'))->getParameters()[0]->getType();
    $static = (new ReflectionMethod(UnresolvedRelativeTypes::class, 'lateValue'))->getReturnType();

    foreach ([[$self, $child, $scope], [$parentType, $parent, RelativeReturnParent::class], [$static, $child, $scope]] as [$type, $value, $name]) {
        expect(ReflectionType::getTypeNames($type, $scope))->toBe([$name])
            ->and(ReflectionType::contains($type, $name, $scope))->toBeTrue()
            ->and(ReflectionType::match($type, $value, strict: true, scope: $scope))->toBeTrue()
            ->and(ReflectionType::canCoerce($type, $value, $scope))->toBeTrue()
            ->and(ReflectionType::coerce($type, $value, $scope))->toBe($value);
    }
    expect(ReflectionType::match($static, $parent, strict: true, scope: $scope))->toBeFalse();
});

test('relative name inspection retains unresolved names while value matching requires a scope', function (): void {
    $self = (new ReflectionMethod(UnresolvedRelativeTypes::class, 'selfValue'))->getParameters()[0]->getType();
    $parent = (new ReflectionMethod(UnresolvedRelativeTypes::class, 'parentValue'))->getParameters()[0]->getType();
    $static = (new ReflectionMethod(UnresolvedRelativeTypes::class, 'lateValue'))->getReturnType();

    foreach ([[$self, 'self'], [$parent, 'parent'], [$static, 'static']] as [$type, $name]) {
        expect(ReflectionType::getTypeNames($type))->toBe([$name])
            ->and(ReflectionType::contains($type, $name))->toBeTrue()
            ->and(fn () => ReflectionType::match($type, new RelativeReturnChild(), strict: true))
            ->toThrow(InvalidArgumentException::class, 'requires declaring class context')
            ->and(fn () => ReflectionType::canCoerce($type, new RelativeReturnChild()))
            ->toThrow(InvalidArgumentException::class, 'requires declaring class context')
            ->and(fn () => ReflectionType::coerce($type, new RelativeReturnChild()))
            ->toThrow(InvalidArgumentException::class, 'requires declaring class context');
    }
});

test('parent type rejects a scope without a parent instead of returning an unrelated class', function (): void {
    $type = (new ReflectionMethod(UnresolvedRelativeTypes::class, 'parentValue'))->getParameters()[0]->getType();

    expect(fn () => ReflectionType::getTypeNames($type, RelativeReturnParent::class))
        ->toThrow(InvalidArgumentException::class, 'has no parent class')
        ->and(fn () => ReflectionType::contains($type, RelativeReturnParent::class, RelativeReturnParent::class))
        ->toThrow(InvalidArgumentException::class, 'has no parent class')
        ->and(fn () => ReflectionType::match($type, new RelativeReturnParent(), scope: RelativeReturnParent::class))
        ->toThrow(InvalidArgumentException::class, 'has no parent class');
});

