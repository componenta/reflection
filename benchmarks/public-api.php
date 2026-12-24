<?php

declare(strict_types=1);

namespace Componenta\Reflection\Benchmarks;

use Attribute;
use Componenta\Reflection\Reflection;
use Componenta\Reflection\ReflectionType;
use ReflectionParameter;

$root = $argv[1] ?? dirname(__DIR__);
$iterations = (int) ($argv[2] ?? 100000);
if ($iterations < 1000) {
    throw new \InvalidArgumentException('At least 1000 iterations are required.');
}
require $root . '/vendor/autoload.php';

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_PROPERTY)]
final readonly class Label
{
    public function __construct(public string $name) {}
}

#[Label('class')]
final class Subject
{
    #[Label('property')]
    public string $name = 'value';

    #[Label('method')]
    public static function run(int $value): int { return $value; }
    public function __invoke(int $value): int { return $value; }
}

$subject = new Subject();
$closure = static fn (int $value): int => $value;
$function = 'strlen';
$static = Subject::class . '::run';
$pair = [Subject::class, 'run'];
$callableType = new ReflectionParameter(static fn (callable $value) => $value, 0)->getType();

// Keep weakly cached reflectors alive for the warm-cache cases.
$closureHandle = Reflection::callable($closure);
$objectHandle = Reflection::object($subject);
$classHandle = Reflection::class(Subject::class);

$cases = [
    'callable.function' => static fn () => Reflection::callable($function),
    'reflect.function' => static fn () => Reflection::reflect($function),
    'callable.static_string' => static fn () => Reflection::callable($static),
    'reflect.static_string' => static fn () => Reflection::reflect($static),
    'callable.method_pair' => static fn () => Reflection::callable($pair),
    'callable.closure_warm' => static fn () => Reflection::callable($closure),
    'callable.invokable' => static fn () => Reflection::callable($subject),
    'callable.instance_pair' => static fn () => Reflection::callable([$subject, '__invoke']),
    'reflect.invokable' => static fn () => Reflection::reflect($subject),
    'reflect.method_pair' => static fn () => Reflection::reflect($pair),
    'reflect.closure_warm' => static fn () => Reflection::reflect($closure),
    'object.warm' => static fn () => Reflection::object($subject),
    'class.warm' => static fn () => Reflection::class(Subject::class),
    'type.match_callable' => static fn () => ReflectionType::match($callableType, $pair, strict: true),
    'type.coerce_callable' => static fn () => ReflectionType::coerce($callableType, $pair),
    'metadata.all' => static fn () => Reflection::getMetadata($classHandle),
    'metadata.named' => static fn () => Reflection::getMetadata($classHandle, Label::class),
    'metadata.first' => static fn () => Reflection::getFirstMetadata($classHandle, Label::class),
    'metadata.has' => static fn () => Reflection::hasMetadata($classHandle, Label::class),
    'metadata.deep' => static fn () => Reflection::getDeepMetadata($classHandle, Label::class),
    'callable.method_pair_cold_reset' => static function () use ($pair) {
        Reflection::clearReflectors();
        return Reflection::callable($pair);
    },
    'class.cold_reset' => static function () {
        Reflection::clearReflectors();
        return Reflection::class(Subject::class);
    },
    'clear.repeated' => static fn () => Reflection::clearReflectors(),
    'clear.mixed' => static function () use ($pair) {
        Reflection::clearReflectors();
        $class = Reflection::class(Subject::class);
        Reflection::callable('strlen');
        Reflection::callable($pair);
        return Reflection::hasDeepMetadata($class, Label::class) && Reflection::hasMetadata($class, Label::class);
    },
];

$results = [];
foreach ($cases as $name => $operation) {
    // Re-establish the held handles after any earlier cache-reset case.
    $closureHandle = Reflection::callable($closure);
    $objectHandle = Reflection::object($subject);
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
