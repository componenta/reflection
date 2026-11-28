<?php

declare(strict_types=1);

namespace Componenta\Reflection\Checks\Php85;

use Attribute;
use Closure;
use Componenta\Reflection\CallableInspector;
use Componenta\Reflection\Reflection;
use Componenta\Reflection\ReflectorSnapshot;
use ReflectionFunction;
use RuntimeException;

require dirname(__DIR__) . '/vendor/autoload.php';

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_CONSTANT)]
final class CallbackMetadata
{
    public static int $constructions = 0;

    public function __construct(public readonly Closure $callback)
    {
        ++self::$constructions;
    }
}

final class CallbackTarget
{
    public static int $calls = 0;

    public static function invoke(int &$value): int
    {
        ++self::$calls;
        return ++$value;
    }
}

#[CallbackMetadata(CallbackTarget::invoke(...))]
final class AnnotatedSubject
{
    #[CallbackMetadata(CallbackTarget::invoke(...))]
    public static function handle(): void {}
}

#[CallbackMetadata(CallbackTarget::invoke(...))]
const CALLBACK_CONSTANT = 1;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$class = Reflection::class(AnnotatedSubject::class);
$method = Reflection::callable([AnnotatedSubject::class, 'handle']);
$constant = new \ReflectionConstant(__NAMESPACE__ . '\\CALLBACK_CONSTANT');

foreach ([$class, $method, $constant] as $reflector) {
    $constructions = CallbackMetadata::$constructions;
    $calls = CallbackTarget::$calls;
    check(Reflection::hasMetadata($reflector, CallbackMetadata::class), 'Callback attribute missing.');
    check(CallbackMetadata::$constructions === $constructions, 'Existence lookup instantiated metadata.');

    $first = Reflection::getFirstMetadata($reflector, CallbackMetadata::class);
    $second = Reflection::getMetadata($reflector, CallbackMetadata::class)[0] ?? null;
    check($first instanceof CallbackMetadata && $second instanceof CallbackMetadata, 'Callback metadata not materialized.');
    check($first !== $second, 'Mutable attribute instance was reused.');
    check(CallbackMetadata::$constructions === $constructions + 2, 'Unexpected metadata constructor count.');
    check(CallbackTarget::$calls === $calls, 'Metadata discovery executed a callback.');

    $callback = $first->callback;
    check(CallableInspector::tryCapture($callback) === $callback, 'Closure capture changed the selected callable.');
    check(CallableInspector::isCallable($callback), 'Metadata closure not callable.');
    $native = new ReflectionFunction($callback);
    $cached = Reflection::callable($callback);
    $fresh = Reflection::tryCallable($callback, cached: false);
    check($fresh !== null && $fresh::class === ReflectionFunction::class && $fresh !== $cached, 'Fresh native reflector not isolated.');
    check($cached->getName() === $native->getName(), 'Callable name changed.');
    check($fresh->getClosureCalledClass()?->getName() === $native->getClosureCalledClass()?->getName(), 'Called scope changed.');
    $parameter = $fresh->getParameters()[0];
    $copy = ReflectorSnapshot::parameterDeclaration($parameter);
    check($copy !== $parameter && $copy->getName() === 'value' && $copy->isPassedByReference(), 'Callable parameter metadata changed.');

    $value = 4;
    check($callback($value) === 5 && $value === 5, 'Callback invocation changed reference semantics.');
    check(CallbackTarget::$calls === $calls + 1, 'Callback invoked unexpectedly.');
}

$before = CallbackMetadata::$constructions;
$deep = Reflection::getDeepMetadata($class, CallbackMetadata::class);
check(array_keys($deep) === [AnnotatedSubject::class, AnnotatedSubject::class . '::handle()'], 'Deep callback metadata paths changed.');
check(CallbackMetadata::$constructions === $before + 2, 'Deep lookup did not create independent attributes.');
Reflection::clearReflectors();
check(Reflection::hasMetadata($class, CallbackMetadata::class), 'Previously returned reflector invalidated by cache clear.');

echo "PHP 8.5 first-class callable attribute checks passed.\n";
