<?php

declare(strict_types=1);

namespace Componenta\Reflection\Tests\MethodCache;

use Componenta\Reflection\Reflection;

final class MagicRoutes
{
    public function concrete(): string { return 'instance'; }
    private function hidden(): string { return 'private'; }
    public function __call(string $method, array $arguments): string { return 'magic'; }
    public static function __callStatic(string $method, array $arguments): string { return 'static magic'; }
}

test('cached method declarations do not bypass receiver and visibility checks', function (): void {
    $receiver = new MagicRoutes();
    $ordinary = Reflection::callable([$receiver, 'concrete']);

    expect(Reflection::tryCallable([MagicRoutes::class, 'concrete']))->toBeNull()
        ->and(Reflection::tryCallable([$receiver, 'hidden']))->toBeNull()
        ->and(Reflection::tryCallable([MagicRoutes::class, 'missing']))->toBeNull()
        ->and(Reflection::callable([$receiver, 'concrete']))->toBe($ordinary);
});


class InvokableBase
{
    public function __invoke(string $value): string { return $value; }
}

final class InvokableChild extends InvokableBase {}

test('direct invokable objects and explicit invocation pairs share cached declarations without retaining receivers', function (): void {
    Reflection::clearReflectors();
    $first = new InvokableChild();
    $second = new InvokableChild();
    $weak = \WeakReference::create($first);
    $cached = Reflection::callable($first);
    $pair = Reflection::callable([$second, '__INVOKE']);
    $fresh = Reflection::tryCallable($first, cached: false);

    expect($cached)->toBe($pair)
        ->and(Reflection::reflect($second))->toBe($cached)
        ->and(Reflection::tryCallable($second))->toBe($cached)
        ->and($cached->getDeclaringClass()->getName())->toBe(InvokableBase::class)
        ->and($fresh::class)->toBe(\ReflectionMethod::class)
        ->and($fresh)->not->toBe($cached)
        ->and($cached->invoke($second, 'value'))->toBe('value');
    unset($fresh, $first);
    gc_collect_cycles();
    expect($weak->get())->toBeNull();

    Reflection::clearReflectors();
    $explicit = Reflection::callable([$second, '__invoke']);
    expect(Reflection::callable($second))->toBe($explicit)
        ->and($explicit)->not->toBe($cached);
});

test('the direct invocation cache never makes instance methods static', function (): void {
    $receiver = new class {
        public function __invoke(): string { return 'direct'; }
        public static function __callStatic(string $name, array $arguments): string { return 'magic'; }
    };
    $cached = Reflection::callable($receiver);
    expect(Reflection::tryCallable([$receiver::class, '__invoke']))->toBeNull()
        ->and(Reflection::callable([$receiver, '__invoke']))->toBe($cached);
});
