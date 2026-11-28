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
