<?php

declare(strict_types=1);

namespace Componenta\Reflection\Benchmarks;

use Closure;
use Componenta\DI\CallableResolver;
use Componenta\DI\Internal\CallableReflector;
use Componenta\DI\Internal\ReflectionSnapshot;
use Componenta\Reflection\CallableInspector;
use Componenta\Reflection\Reflection;
use Componenta\Reflection\ReflectorSnapshot;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionProperty;

use function Componenta\DI\Internal\is_closure_reflector;
use function Componenta\DI\Internal\is_magic_closure_trampoline;
use function Componenta\DI\Internal\is_public_callable;
use function Componenta\DI\Internal\try_capture_qualified_callable;

require dirname(__DIR__) . '/vendor/autoload.php';

$di = $argv[1] ?? throw new \InvalidArgumentException('Path to the DI baseline checkout is required.');
$rounds = (int) ($argv[2] ?? 7);
$iterations = (int) ($argv[3] ?? 100000);
if ($rounds < 3 || $rounds % 2 === 0 || $iterations < 1000) {
    throw new \InvalidArgumentException('Use an odd number of at least 3 rounds and at least 1000 iterations.');
}

// Load only the native primitive implementations under comparison. Do not
// bootstrap a container or add a production dependency on DI.
foreach (['Internal/functions.php', 'Internal/CallableReflector.php',
    'Internal/ReflectionSnapshot.php', 'CallableResolverInterface.php',
    'CallableResolver.php'] as $file) {
    require $di . '/src/' . $file;
}

class Base
{
    public string $property = 'value';
    public string $hook { get => 'hook'; }
    public static function run(int &$value, string $label = 'label'): int { return $value; }
    public function instance(int $value): int { return $value; }
    public function __call(string $name, array $args): mixed { return null; }
}

final class Subject extends Base
{
    public function __invoke(int $value): int { return $value; }
}

final class DerivedParameter extends \ReflectionParameter {}
final class DerivedClass extends ReflectionClass {}

$subject = new Subject();
$closure = static fn (int $value): int => $value;
$magic = Closure::fromCallable([$subject, 'missing']);
$ordinaryReflection = new ReflectionFunction($closure);
$magicReflection = new ReflectionFunction($magic);
$closureMethod = new ReflectionMethod($closure, '__invoke');
$class = new ReflectionClass(Base::class);
$derivedClass = new DerivedClass(Base::class);
$lookup = new ReflectionClass(Subject::class);
$method = new ReflectionMethod(Subject::class, 'run');
$property = new ReflectionProperty(Base::class, 'property');
$hook = new ReflectionProperty(Base::class, 'hook')->getHook(\PropertyHookType::Get);
$parameter = $method->getParameters()[0];
$derivedParameter = new DerivedParameter([Base::class, 'run'], 0);
$parameterCopy = ReflectionSnapshot::parameter($parameter);
$methodCopy = ReflectionSnapshot::target($method, forPublication: true);
$propertyCopy = ReflectionSnapshot::target($property, forPublication: true);
$classCopy = ReflectionSnapshot::forConstruction($class);
$function = 'strlen';
$static = Base::class . '::run';
$pair = [Base::class, 'run'];
$reversed = [1 => 'run', 0 => Base::class];
$instance = [$subject, 'instance'];
$ownerSlot = Base::class;
$methodSlot = 'run';
$referenced = [&$ownerSlot, &$methodSlot];
$qualified = [Subject::class, Base::class . '::run'];
$missing = [Base::class, 'not_a_method'];

// Invoke the actual internal DI snapshot algorithm, not a reimplementation.
// The first-class closure is obtained once, outside the timed loops.
$detach = new ReflectionMethod(CallableResolver::class, 'snapshotCallable')->getClosure();
$inspectDi = static function (mixed $candidate) use ($detach): mixed {
    if ($candidate instanceof Closure) {
        return $candidate;
    }
    if (is_array($candidate)) {
        $candidate = $detach($candidate);
    }
    return is_public_callable($candidate, deferAbstractDispatch: true) ? $candidate : null;
};
$reflectDi = static function (mixed $candidate) use ($inspectDi): mixed {
    $candidate = $inspectDi($candidate);
    if ($candidate === null) {
        return null;
    }
    $reflector = CallableReflector::reflect($candidate);
    return $reflector !== null && !is_magic_closure_trampoline($reflector) ? $reflector : null;
};

// Deprecated qualified routes remain supported by both implementations.
set_error_handler(static fn (int $level, string $message): bool =>
    $level === E_DEPRECATED && str_starts_with($message, 'Callables of the form '));

$cases = [
    'inspect.function' => [static fn () => $inspectDi($function), static fn () => CallableInspector::tryInspect($function)],
    'inspect.method_pair' => [static fn () => $inspectDi($pair), static fn () => CallableInspector::tryInspect($pair)],
    'inspect.reversed_pair' => [static fn () => $inspectDi($reversed), static fn () => CallableInspector::tryInspect($reversed)],
    'inspect.referenced_pair' => [static fn () => $inspectDi($referenced), static fn () => CallableInspector::tryInspect($referenced)],
    'inspect.closure' => [static fn () => $inspectDi($closure), static fn () => CallableInspector::tryInspect($closure)],
    'inspect.invokable' => [static fn () => $inspectDi($subject), static fn () => CallableInspector::tryInspect($subject)],
    'inspect.missing' => [static fn () => $inspectDi($missing), static fn () => CallableInspector::tryInspect($missing)],
    'is_callable.method_pair_raw_di' => [static fn () => is_public_callable($pair, true), static fn () => CallableInspector::isCallable($pair)],
    'is_callable.method_pair_detached' => [static fn () => $inspectDi($pair) !== null, static fn () => CallableInspector::isCallable($pair)],
    'snapshot.referenced_slots' => [static fn () => $detach($referenced), static fn () => CallableInspector::snapshot($referenced)],
    'capture.qualified_raw_di' => [static fn () => try_capture_qualified_callable($qualified, true), static fn () => CallableInspector::tryCapture($qualified)],
    'capture.qualified_detached' => [static fn () => try_capture_qualified_callable($detach($qualified), true), static fn () => CallableInspector::tryCapture($qualified)],
    'capture.ordinary_detached' => [static fn () => Closure::fromCallable($detach($pair)), static fn () => CallableInspector::tryCapture($pair)],
    'capture.referenced_detached' => [static fn () => Closure::fromCallable($detach($referenced)), static fn () => CallableInspector::tryCapture($referenced)],
    'capture.closure' => [static fn () => $closure, static fn () => CallableInspector::tryCapture($closure)],
    'inspect.method_pair_strict' => [static fn () => $inspectDi($pair), static fn () => CallableInspector::tryInspect($pair, allowDeprecatedForms: false)],
    'inspect.reversed_pair_strict' => [static fn () => $inspectDi($reversed), static fn () => CallableInspector::tryInspect($reversed, allowDeprecatedForms: false)],
    'reflect.fresh.function' => [static fn () => $reflectDi($function), static fn () => Reflection::tryCallable($function, cached: false)],
    'reflect.fresh.static_string' => [static fn () => $reflectDi($static), static fn () => Reflection::tryCallable($static, cached: false)],
    'reflect.fresh.method_pair' => [static fn () => $reflectDi($pair), static fn () => Reflection::tryCallable($pair, cached: false)],
    'reflect.fresh.instance' => [static fn () => $reflectDi($instance), static fn () => Reflection::tryCallable($instance, cached: false)],
    'reflect.fresh.closure' => [static fn () => $reflectDi($closure), static fn () => Reflection::tryCallable($closure, cached: false)],
    'reflect.fresh.invokable' => [static fn () => $reflectDi($subject), static fn () => Reflection::tryCallable($subject, cached: false)],
    'reflect.fresh.magic_closure' => [static fn () => $reflectDi($magic), static fn () => Reflection::tryCallable($magic, cached: false)],
    'reflect.fresh.magic_method' => [static fn () => $reflectDi([$subject, 'missing']), static fn () => Reflection::tryCallable([$subject, 'missing'], cached: false)],
    'classify.magic_ordinary' => [static fn () => is_magic_closure_trampoline($ordinaryReflection), static fn () => CallableInspector::isMagicClosure($ordinaryReflection)],
    'classify.magic_capture' => [static fn () => is_magic_closure_trampoline($magicReflection), static fn () => CallableInspector::isMagicClosure($magicReflection)],
    'classify.closure_method' => [static fn () => is_closure_reflector($closureMethod), static fn () => CallableInspector::isClosureDeclaration($closureMethod)],
    'snapshot.class' => [static fn () => ReflectionSnapshot::forConstruction($class), static fn () => ReflectorSnapshot::classDeclaration($class)],
    'snapshot.class_derived' => [static fn () => ReflectionSnapshot::forConstruction($derivedClass), static fn () => ReflectorSnapshot::classDeclaration($derivedClass)],
    'snapshot.method' => [static fn () => ReflectionSnapshot::target($method, forPublication: true), static fn () => ReflectorSnapshot::methodDeclaration($method)],
    'snapshot.method_lookup' => [static fn () => ReflectionSnapshot::target($method, $lookup, forPublication: true), static fn () => ReflectorSnapshot::methodDeclaration($method, $lookup)],
    'snapshot.property' => [static fn () => ReflectionSnapshot::target($property, forPublication: true), static fn () => ReflectorSnapshot::propertyDeclaration($property)],
    'snapshot.hook' => [static fn () => ReflectionSnapshot::target($hook, forPublication: true), static fn () => ReflectorSnapshot::methodDeclaration($hook)],
    'snapshot.parameter' => [static fn () => ReflectionSnapshot::parameter($parameter, true), static fn () => ReflectorSnapshot::parameterDeclaration($parameter)],
    'snapshot.parameter_derived' => [static fn () => ReflectionSnapshot::parameter($derivedParameter, true), static fn () => ReflectorSnapshot::parameterDeclaration($derivedParameter)],
    'same.class' => [static fn () => ReflectionSnapshot::sameDeclaration($class, $classCopy), static fn () => ReflectorSnapshot::sameDeclaration($class, $classCopy)],
    'same.method' => [static fn () => ReflectionSnapshot::sameDeclaration($method, $methodCopy), static fn () => ReflectorSnapshot::sameDeclaration($method, $methodCopy)],
    'same.property' => [static fn () => ReflectionSnapshot::sameDeclaration($property, $propertyCopy), static fn () => ReflectorSnapshot::sameDeclaration($property, $propertyCopy)],
    'same.parameter' => [static fn () => ReflectionSnapshot::sameDeclaration($parameter, $parameterCopy), static fn () => ReflectorSnapshot::sameDeclaration($parameter, $parameterCopy)],
];

function signature(mixed $result): mixed
{
    if ($result instanceof Closure) {
        $result = new ReflectionFunction($result);
    }
    if ($result instanceof \ReflectionFunctionAbstract) {
        return [$result->getName(), $result->getClosureCalledClass()?->getName(), $result->getNumberOfParameters()];
    }
    if ($result instanceof \Reflector) {
        return (string) $result;
    }
    return $result;
}

function measure(Closure $operation, int $iterations): float
{
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $operation();
    }
    return (hrtime(true) - $start) / $iterations;
}

function median(array $values): float
{
    sort($values, SORT_NUMERIC);
    return $values[intdiv(count($values), 2)];
}

printf("PHP %s; %d rounds; %d iterations per case; median ns/op\n", PHP_VERSION, $rounds, $iterations);
printf("%-38s %12s %12s %12s\n", 'Case', 'DI baseline', 'Reflection', 'Change');
foreach ($cases as $case => [$old, $new]) {
    if (signature($old()) !== signature($new())) {
        throw new \RuntimeException('Non-equivalent benchmark results: ' . $case);
    }
    measure($old, 2000);
    measure($new, 2000);
    $samples = [[], []];
    for ($round = 0; $round < $rounds; ++$round) {
        foreach ($round % 2 === 0 ? [0 => $old, 1 => $new] : [1 => $new, 0 => $old] as $index => $op) {
            $samples[$index][] = measure($op, $iterations);
        }
    }
    $before = median($samples[0]);
    $after = median($samples[1]);
    printf("%-38s %12.1f %12.1f %+11.1f%%\n", $case, $before, $after, ($after / $before - 1) * 100);
}
restore_error_handler();
