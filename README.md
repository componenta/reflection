# Componenta Reflection

Reflection utilities for PHP 8.4+.

## Installation

```bash
composer require componenta/reflection:^3.1.2
```

## Reflection

```php
use Componenta\Reflection\Reflection;

$class = Reflection::class(App\Service\UserService::class);
$object = Reflection::object($service);
$closure = Reflection::callable(static fn (): string => 'ok');
$method = Reflection::callable([App\Service\UserService::class, 'handle']);
```

`Reflection::class()` supports classes, interfaces, traits and enums and returns `null` when the symbol does not exist.

`Reflection::callable()` supports functions, closures, concrete methods and invokable objects. Relative string owners (`self`, `parent`, `static`) are not resolved against the library's scope; pass an explicitly captured closure instead. It rejects callables resolved only through `__call()` or `__callStatic()` when PHP exposes no concrete signature, including the internal closures returned by `Closure::fromCallable()` for such methods.

Qualified ancestor callables return a `ReflectionFunction` for the native capture, retaining PHP's selected declaration and called class.

`Reflection::reflect()` accepts mixed input and returns the corresponding native reflector or `null` when the value cannot be reflected reliably.

Both methods select the owner and method of a callable array before validation can autoload application code. An abstract static dispatch route has no concrete reflector, so `reflect()` returns `null`.

## Attributes

```php
$class = Reflection::class(App\Command\CreatePostCommand::class);

$attributes = Reflection::getMetadata($class, PermissionPolicy::class);
$first = Reflection::getFirstMetadata($class, PermissionPolicy::class);
$has = Reflection::hasMetadata($class, PermissionPolicy::class);
```

`getMetadata()` and `getFirstMetadata()` cache definitions for reflectors supplied by this library. Each read creates fresh attribute instances. For a caller-supplied reflector, metadata follows its current declaration. `hasMetadata()` checks the declaration directly without instantiating attributes or caching misses.

Supported reflectors include functions, methods, classes, parameters, properties, class constants and global constants. Global constant attributes are available on PHP 8.5+.

### Deep lookup

```php
$attributes = Reflection::getDeepMetadata($class, SomeAttribute::class);
```

Deep lookup includes the class, methods, properties, property hooks and class constants. Paths are unambiguous:

```text
App\Command\CreatePostCommand
App\Command\CreatePostCommand::handle()
App\Command\CreatePostCommand::$title
App\Command\CreatePostCommand::$title::get()
App\Command\CreatePostCommand::STATUS
```

Use `getFirstDeepMetadata()` for the first matching attribute and `hasDeepMetadata()` for an existence check without instantiating attributes.

`getDeepMetadata()` collects the matching declarations before running attribute constructors.

## Reflection types

```php
use Componenta\Reflection\ReflectionType;

$type = (new ReflectionParameter($callable, 'value'))->getType();

ReflectionType::match($type, $value);
ReflectionType::contains($type, SomeInterface::class);
ReflectionType::getTypeNames($type);
```

`ReflectionType` supports named, union, intersection and DNF types.

`getTypeNames(null)` returns `[]`. Nullable named types are normalized semantically, so `?int` produces `['int', 'null']`.

When native Reflection exposes `self`, `parent` or `static`, pass the declaring or effective class as `scope`:

```php
ReflectionType::match($type, $value, scope: $declaringClass);
ReflectionType::getTypeNames($type, scope: $declaringClass);
```

For relative types declared in a trait, use the consuming class as the scope. The keywords are case-insensitive, including spellings such as `Self` and `PARENT`.

`ReflectionType::toString()` returns PHP's native string representation of the reflected type.

### Coercion

```php
if (ReflectionType::canCoerce($type, $value)) {
    $value = ReflectionType::coerce($type, $value);
}
```

Coercion is limited to reflected PHP types. Union coercion succeeds only when the value already matches a branch or exactly one branch is coercible. Ambiguous conversions are rejected. Union checks accept a matching ordinary member before trying callable resolution.

For callable arrays, `match()`, `canCoerce()` and `coerce()` select the owner and method before autoloading the scope or calling overridden type readers. The `callable` branch returns the validated pair. A matching `array` branch preserves the original references.

Integer coercion truncates finite values toward zero after checking the platform integer range. Decimal and scientific strings are checked and converted without rounding through a float.

Arrays can be produced from arrays, iterables and `Componenta\Arrayable\Arrayable` values. Scalars are not wrapped into one-element arrays.
`canCoerce()` checks iterable eligibility before iteration begins. `coerce()` uses PHP's array key rules and reports invalid keys with `InvalidArgumentException`.

## Cache management

```php
Reflection::clearReflectors();
```

Class, function and method reflectors are cached strongly. Object and closure reflectors are cached weakly and reused while a caller holds the reflector. The cache itself adds no strong reference to the reflector or its subject.
Cached handles are subclasses of the native reflector types. Calling `__construct()` again on a cached handle throws `LogicException`.

Deep metadata for library-owned class reflectors indexes only attribute definitions; short queries retain early exit until a full index is requested or the bounded negative-query cache is full. Borrowed and object reflectors are read on demand. Clearing the caches also discards the deep metadata index. Attribute instances are never cached by this index.

## Development

```bash
composer check
```

Tests use Pest 4. Static analysis runs with PHPStan at maximum level. CI covers PHP 8.4 and PHP 8.5.

## Native callable inspection

Composer loads the public entry points `CallableInspector`, `Reflection` and `ReflectionType`. The callable and type implementations load directly from the package on first use, so application autoloaders cannot replace a referenced method before inspection. Looking up an existing object, a loaded class, a function, a closure or a concrete method uses the package's own reflector files directly. Unknown class names still use application autoloaders. Metadata caches are created on demand and released by `Reflection::clearReflectors()`.

The first deep lookup on a cached class and the exception for a captured magic call also load their supporting code directly. Instantiating an attribute may still autoload its class and run its constructor. Type name queries without a scope can read the declaration before the conversion rules are loaded.

`CallableInspector::tryInspect(mixed $value, bool $deferAbstractDispatch = true, bool $allowDeprecatedForms = true): mixed` returns the selected callable or `null` (`callable|null` in PHPDoc). The native return type deliberately avoids a second PHP callable validation. It detaches top-level reference slots before autoload, preserves array order and checks outside library class scope. `isCallable(mixed $value, bool $allowDeprecatedForms = true): bool` is the boolean form. `snapshot(array $value): array` detaches top-level slots without probing or autoloading. `tryCapture(mixed $value, bool $deferAbstractDispatch = true, bool $allowDeprecatedForms = true): ?Closure` captures without executing the callable; native qualified forms retain PHP diagnostics by default. Such pairs can pass the native probe but fail direct invocation; use capture for them. Pass `allowDeprecatedForms: false` to reject qualified pairs and relative owners before probing or capturing. Set `deferAbstractDispatch` to `false` to propagate native abstract-dispatch errors. Autoloader failures propagate.

`isMagicClosure(ReflectionFunctionAbstract $reflection): bool` detects captured magic dispatch. `isClosureDeclaration(ReflectionFunctionAbstract $reflection): bool` includes instance-specific `Closure::__invoke` metadata. Both classifiers read native declarations rather than trusting overridden getters on reflector subclasses.

`Reflection::tryCallable(mixed $value, bool $cached = true): ?ReflectionFunctionAbstract` returns `null` for invalid routes and routes with no concrete signature. Pass `cached: false` for a fresh native reflector; this does not populate the callable caches. No API resolves service identifiers or invokes application callables.

## Independent native declaration reflectors

`ReflectorSnapshot` reconstructs native declarations from caller-owned reflectors. `classDeclaration(ReflectionClass $source): ReflectionClass` copies the class declaration, not the reflected object's instance data. `methodDeclaration(ReflectionMethod $source, ?ReflectionClass $lookupClass = null): ?ReflectionMethod` reconstructs a method or property hook; an optional lookup class is used only if it resolves to the same declaration. Without that class the reflector is reconstructed from its declaring class, which can change the result of late static binding on invocation. `propertyDeclaration(ReflectionProperty $source): ?ReflectionProperty` returns null for dynamic properties. `parameterDeclaration(ReflectionParameter $source): ReflectionParameter` rebuilds a parameter from its native function and position. `sameDeclaration($first, $second): bool` compares native declaration identity (class, method, property or parameter), not object identity, mutable reflector state or lookup scope. A false result can mean identity cannot be established. Method reflectors carrying a captured closure (including `Closure::__invoke` and method reflectors returned for parameters of scoped anonymous closures or first-class method callables) cannot recover the original closure; method reconstruction returns `null` and declaration identity cannot be established. Parameter reconstruction retains the native declaring function, including its bound receiver and called scope. Subclass overrides of native getters are not used. These operations do not cache caller-owned objects or perform attribute-plan validation.
