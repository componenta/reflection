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


test('direct non-public invocation and explicit magic invocation never share callable eligibility', function (): void {
    // PHP warns when declaring a non-public magic method. Preserve that
    // diagnostic in the test without adding a warning to the test file itself.
    $warnings = [];
    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
        if ($severity === E_WARNING && str_contains($message, '::__invoke() must have public visibility')) {
            $warnings[] = $message;
            return true;
        }
        return false;
    });
    try {
        $receiver = eval('return new class {
            protected function __invoke(): string { return "direct"; }
            public function __call(string $method, array $args): string { return "magic"; }
        };');
    } finally {
        restore_error_handler();
    }

    expect($warnings)->not->toBeEmpty()
        ->and(is_callable($receiver))->toBeTrue()
        ->and($receiver())->toBe('direct')
        ->and(is_callable([$receiver, '__invoke']))->toBeTrue()
        ->and($receiver->__invoke())->toBe('magic');

    foreach ([true, false] as $directFirst) {
        Reflection::clearReflectors();
        $pair = [$receiver, '__invoke'];
        if (!$directFirst) {
            expect(Reflection::tryCallable($pair))->toBeNull();
        }
        $direct = Reflection::callable($receiver);
        expect($direct->isProtected())->toBeTrue()
            ->and(Reflection::tryCallable($receiver))->toBe($direct)
            ->and(Reflection::tryCallable($receiver, cached: false)->isProtected())->toBeTrue()
            ->and(Reflection::tryCallable($pair))->toBeNull()
            ->and(Reflection::tryCallable($pair, cached: false))->toBeNull();
        $capture = \Componenta\Reflection\CallableInspector::tryCapture($pair);
        expect($capture())->toBe('magic')
            ->and(Reflection::tryCallable($capture))->toBeNull();
    }
});
