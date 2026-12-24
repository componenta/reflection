<?php

declare(strict_types=1);

namespace Componenta\Reflection\Benchmarks;

use Closure;
use Componenta\Reflection\CallableInspector;
use Componenta\Reflection\Reflection;
use Componenta\Reflection\ReflectorSnapshot;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionProperty;

$root = $argv[1] ?? dirname(__DIR__);
$iterations = (int) ($argv[2] ?? 100000);
require $root . '/vendor/autoload.php';

class ParentTarget
{
    public string $property = 'value';
    public static function handle(int &$number): int { return ++$number; }
    public static function wide(int $a, int $b, int $c, int $d, int $e, int $f, int $g, int $h, int $i, int $j, int $k, int $l, int $m, int $n, int $o, int $p): int { return $a; }
}
final class Target extends ParentTarget
{
    public function __invoke(int $number): int { return $number; }
    public function __call(string $name, array $arguments): string { return $name; }
}
$owner = Target::class;
$name = 'handle';
$ordinary = [$owner, $name];
$reversed = [1 => $name, 0 => $owner];
$referenced = [&$owner, &$name];
$qualified = [Target::class, ParentTarget::class . '::handle'];
$target = new Target();
$closure = static fn (int $n): int => $n;
$magic = Closure::fromCallable([$target, 'missing']);
$missing = [\stdClass::class, 'missing'];
$class = new ReflectionClass(Target::class);
$classCopy = new ReflectionClass(Target::class);
$method = new ReflectionMethod(Target::class, 'handle');
$methodCopy = new ReflectionMethod(ParentTarget::class, 'handle');
$cachedMethod = Reflection::callable($ordinary);
$derivedMethod = new class(Target::class, 'handle') extends ReflectionMethod {};
foreach ([$cachedMethod, $derivedMethod] as $source) {
    $snapshot = ReflectorSnapshot::methodDeclaration($source);
    if ($snapshot === null || $snapshot === $source || !ReflectorSnapshot::sameDeclaration($snapshot, $method)) {
        throw new \RuntimeException('Expected an independent copy of the inherited method.');
    }
}
$property = new ReflectionProperty(Target::class, 'property');
$propertyCopy = new ReflectionProperty(ParentTarget::class, 'property');
$parameter = $method->getParameters()[0];
$parameterCopy = $methodCopy->getParameters()[0];
$wideParameters = new ReflectionMethod(Target::class, 'wide')->getParameters();
$closureReflection = new ReflectionFunction($closure);
$magicReflection = new ReflectionFunction($magic);
$closureMethod = new ReflectionMethod($closure, '__invoke');

$cases = [
    'inspect.ordered' => static fn () => CallableInspector::tryInspect($ordinary),
    'inspect.reversed' => static fn () => CallableInspector::tryInspect($reversed),
    'inspect.referenced' => static fn () => CallableInspector::tryInspect($referenced),
    'inspect.strict_ordered' => static fn () => CallableInspector::tryInspect($ordinary, allowDeprecatedForms: false),
    'inspect.strict_reversed' => static fn () => CallableInspector::tryInspect($reversed, allowDeprecatedForms: false),
    'inspect.strict_referenced' => static fn () => CallableInspector::tryInspect($referenced, allowDeprecatedForms: false),
    'inspect.strict_string' => static fn () => CallableInspector::tryInspect(Target::class . '::handle', allowDeprecatedForms: false),
    'inspect.strict_qualified' => static fn () => CallableInspector::tryInspect($qualified, allowDeprecatedForms: false),
    'inspect.closure' => static fn () => CallableInspector::tryInspect($closure),
    'inspect.missing' => static fn () => CallableInspector::tryInspect($missing),
    'predicate.ordered' => static fn () => CallableInspector::isCallable($ordinary),
    'predicate.strict_ordered' => static fn () => CallableInspector::isCallable($ordinary, allowDeprecatedForms: false),
    'predicate.closure' => static fn () => CallableInspector::isCallable($closure),
    'capture.ordered' => static fn () => CallableInspector::tryCapture($ordinary),
    'capture.reversed' => static fn () => CallableInspector::tryCapture($reversed),
    'capture.referenced' => static fn () => CallableInspector::tryCapture($referenced),
    'capture.strict_ordered' => static fn () => CallableInspector::tryCapture($ordinary, allowDeprecatedForms: false),
    'capture.strict_qualified' => static fn () => CallableInspector::tryCapture($qualified, allowDeprecatedForms: false),
    'capture.closure' => static fn () => CallableInspector::tryCapture($closure),
    'capture.missing' => static fn () => CallableInspector::tryCapture($missing),
    'reflect.fresh_method' => static fn () => Reflection::tryCallable($ordinary, cached: false),
    'reflect.fresh_closure' => static fn () => Reflection::tryCallable($closure, cached: false),
    'classify.ordinary' => static fn () => CallableInspector::isMagicClosure($closureReflection),
    'classify.magic' => static fn () => CallableInspector::isMagicClosure($magicReflection),
    'classify.closure_method' => static fn () => CallableInspector::isClosureDeclaration($closureMethod),
    'same.class' => static fn () => ReflectorSnapshot::sameDeclaration($class, $classCopy),
    'same.method' => static fn () => ReflectorSnapshot::sameDeclaration($method, $methodCopy),
    'same.cached_method' => static fn () => ReflectorSnapshot::sameDeclaration($cachedMethod, $cachedMethod),
    'same.derived_method' => static fn () => ReflectorSnapshot::sameDeclaration($derivedMethod, $derivedMethod),
    'same.property' => static fn () => ReflectorSnapshot::sameDeclaration($property, $propertyCopy),
    'same.parameter' => static fn () => ReflectorSnapshot::sameDeclaration($parameter, $parameterCopy),
    'snapshot.class' => static fn () => ReflectorSnapshot::classDeclaration($class),
    'snapshot.method' => static fn () => ReflectorSnapshot::methodDeclaration($method),
    'snapshot.cached_method' => static fn () => ReflectorSnapshot::methodDeclaration($cachedMethod),
    'snapshot.derived_method' => static fn () => ReflectorSnapshot::methodDeclaration($derivedMethod),
    'snapshot.property' => static fn () => ReflectorSnapshot::propertyDeclaration($property),
    'snapshot.parameter' => static fn () => ReflectorSnapshot::parameterDeclaration($parameter),
    'snapshot.wide_parameter' => static fn () => ReflectorSnapshot::parameterDeclaration($wideParameters[7]),
    'snapshot.wide_all' => static fn () => array_map(ReflectorSnapshot::parameterDeclaration(...), $wideParameters),
];

$results = [];
foreach ($cases as $name => $operation) {
    for ($i = 0; $i < 2000; ++$i) {
        $operation();
    }
    gc_collect_cycles();
    $started = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $operation();
    }
    $results[$name] = (hrtime(true) - $started) / $iterations;
}
echo json_encode($results, JSON_THROW_ON_ERROR) . PHP_EOL;
