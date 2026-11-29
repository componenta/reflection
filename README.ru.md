# Componenta Reflection

Утилиты Reflection для PHP 8.4+.

## Установка

```bash
composer require componenta/reflection:^3.0
```

Для проверки новых механизмов унифицированной рефлексии до выхода стабильного релиза используйте ветку разработки:

```bash
composer require componenta/reflection:dev-refactor/unified-reflection
```

## Reflection

```php
use Componenta\Reflection\Reflection;

$class = Reflection::class(App\Service\UserService::class);
$object = Reflection::object($service);
$closure = Reflection::callable(static fn (): string => 'ok');
$method = Reflection::callable([App\Service\UserService::class, 'handle']);
```

`Reflection::class()` поддерживает классы, интерфейсы, трейты и enum и возвращает `null`, если символ не существует.

`Reflection::callable()` поддерживает функции, замыкания, конкретные методы и invokable-объекты. Относительные строковые имена владельцев (`self`, `parent`, `static`) не разрешаются в области видимости библиотеки; передайте явно захваченное замыкание. Метод отклоняет callable, доступные только через `__call()` или `__callStatic()`, если PHP не предоставляет конкретную сигнатуру. Это касается и внутренних замыканий, которые возвращает `Closure::fromCallable()` для таких методов.

Для квалифицированного вызова метода предка `Reflection::callable()` возвращает `ReflectionFunction` нативного замыкания. Отражатель сохраняет декларацию и класс вызова, которые выбрал PHP.

`Reflection::reflect()` принимает mixed и возвращает соответствующий native reflector либо `null`, если значение нельзя надёжно отразить.

В callable-массиве оба метода фиксируют владельца и имя метода до проверки, которая может запустить автозагрузку. Для абстрактной статической диспетчеризации `reflect()` возвращает `null`.

## Атрибуты

```php
$class = Reflection::class(App\Command\CreatePostCommand::class);

$attributes = Reflection::getMetadata($class, PermissionPolicy::class);
$first = Reflection::getFirstMetadata($class, PermissionPolicy::class);
$has = Reflection::hasMetadata($class, PermissionPolicy::class);
```

Кешируются определения атрибутов, а их экземпляры создаются заново при каждом чтении. `hasMetadata()` не создаёт экземпляры атрибутов.

Поддерживаются функции, методы, классы, параметры, свойства, константы классов и глобальные константы. Атрибуты глобальных констант доступны на PHP 8.5+.

### Глубокий поиск

```php
$attributes = Reflection::getDeepMetadata($class, SomeAttribute::class);
```

Глубокий поиск включает класс, методы, свойства, property hooks и константы класса. Пути однозначны:

```text
App\Command\CreatePostCommand
App\Command\CreatePostCommand::handle()
App\Command\CreatePostCommand::$title
App\Command\CreatePostCommand::$title::get()
App\Command\CreatePostCommand::STATUS
```

`getFirstDeepMetadata()` возвращает первый найденный атрибут, а `hasDeepMetadata()` проверяет наличие атрибута без создания его экземпляра.

`getDeepMetadata()` собирает подходящие объявления до вызова конструкторов атрибутов.

## Reflection типов

```php
use Componenta\Reflection\ReflectionType;

$type = (new ReflectionParameter($callable, 'value'))->getType();

ReflectionType::match($type, $value);
ReflectionType::contains($type, SomeInterface::class);
ReflectionType::getTypeNames($type);
```

`ReflectionType` поддерживает named, union, intersection и DNF-типы.

`getTypeNames(null)` возвращает `[]`. Nullable named-типы нормализуются семантически: `?int` даёт `['int', 'null']`.

Если native Reflection возвращает `self`, `parent` или `static`, передайте declaring/effective class через `scope`:

```php
ReflectionType::match($type, $value, scope: $declaringClass);
ReflectionType::getTypeNames($type, scope: $declaringClass);
```

Для relative types, объявленных в trait, в качестве `scope` используется consuming class.

`ReflectionType::toString()` возвращает native строковое представление типа PHP.

### Coercion

```php
if (ReflectionType::canCoerce($type, $value)) {
    $value = ReflectionType::coerce($type, $value);
}
```

Coercion ограничен отражёнными PHP-типами. Union преобразуется, если значение уже соответствует одной ветке или преобразуема ровно одна ветка. Неоднозначные преобразования отклоняются. При проверке union соответствие обычной ветке устанавливается до разрешения callable.

При проверке массива на `callable` библиотека сохраняет владельца и метод перед разрешением вызова. Если преобразование проходит через ветку `callable`, `coerce()` возвращает проверенную пару.

При преобразовании в `int` библиотека проверяет диапазон платформы и усекает дробную часть к нулю. Десятичные строки и строки с экспонентой обрабатываются без промежуточного округления через `float`.

Array можно получить из array, iterable и `Componenta\Arrayable\Arrayable`. Scalars не оборачиваются в одноэлементный array.
`canCoerce()` проверяет применимость преобразования до начала обхода итератора. `coerce()` применяет правила PHP для ключей массивов и сообщает о недопустимых ключах через `InvalidArgumentException`.

## Управление кешем

```php
Reflection::clearReflectors();
```

Отражатели классов, функций и методов кешируются сильными ссылками. Отражатель объекта или замыкания переиспользуется, пока его держит вызывающий код. Кеш хранит только слабые ссылки на отражатель и его цель.
Кешируемые отражатели наследуют нативные типы. Повторный вызов `__construct()` у такого отражателя выбрасывает `LogicException`. Метаданные переданного извне отражателя читаются из его текущего объявления.

Списки членов нативных объединений и пересечений типов переиспользуются через слабый кеш структуры. Для кешируемых отражателей классов глубокий поиск индексирует только определения атрибутов; короткие запросы сохраняют раннее завершение до построения полного индекса. Переданные извне отражатели и отражатели объектов читаются непосредственно. Очистка кешей удаляет также кеши структуры. Экземпляры атрибутов и результаты проверки вызываемости в этих кешах не хранятся.

## Разработка

```bash
composer check
```

Тесты используют Pest 4. Статический анализ выполняется PHPStan на максимальном уровне. CI проверяет PHP 8.4 и PHP 8.5.

## Проверка вызываемых значений

`CallableInspector::tryInspect(mixed $value, bool $deferAbstractDispatch = true, bool $allowDeprecatedForms = true): mixed` возвращает проверенное вызываемое значение либо `null` (`callable|null` в PHPDoc). Нативный возвращаемый тип выбран для исключения повторной проверки вызываемости средствами PHP. Ссылочные элементы массива отделяются до автозагрузки, сохраняется порядок ключей; проверка выполняется вне области видимости классов библиотеки. `isCallable(mixed $value, bool $allowDeprecatedForms = true): bool` возвращает только результат проверки. `snapshot(array $value): array` отделяет верхнеуровневые ссылки без проверки вызываемости и автозагрузки. `tryCapture(mixed $value, bool $deferAbstractDispatch = true, bool $allowDeprecatedForms = true): ?Closure` создаёт замыкание без вызова; квалифицированные формы по умолчанию сохраняют диагностические сообщения PHP. Такие пары могут пройти проверку, но не поддерживать прямой вызов; для них необходимо захватывать замыкание. При `allowDeprecatedForms: false` квалифицированные пары и относительные имена владельцев отклоняются до проверки или захвата. При `deferAbstractDispatch: false` ошибки абстрактного статического вызова передаются вызывающему коду. Исключения автозагрузчиков не подавляются.

`isMagicClosure(ReflectionFunctionAbstract $reflection): bool` распознаёт захваченный магический вызов. `isClosureDeclaration(ReflectionFunctionAbstract $reflection): bool` учитывает метаданные конкретного экземпляра `Closure::__invoke`. Оба классификатора используют нативные объявления, а не переопределённые методы чтения наследников рефлекторов.

`Reflection::tryCallable(mixed $value, bool $cached = true): ?ReflectionFunctionAbstract` возвращает `null`, если значение недопустимо или не имеет конкретной сигнатуры. При `cached: false` создаётся независимый нативный рефлектор без заполнения кешей вызываемых значений. Библиотека не разрешает идентификаторы сервисов и не исполняет вызываемые значения.

## Независимые рефлекторы объявлений

`ReflectorSnapshot` восстанавливает нативные объявления из переданных рефлекторов. `classDeclaration(ReflectionClass $source): ReflectionClass` копирует объявление класса, а не состояние объекта. `methodDeclaration(ReflectionMethod $source, ?ReflectionClass $lookupClass = null): ?ReflectionMethod` восстанавливает метод или перехватчик свойства; указанный класс поиска применяется только при совпадении объявления. Без этого аргумента рефлектор восстанавливается по объявляющему классу, что при вызове может изменить результат позднего статического связывания. `propertyDeclaration(ReflectionProperty $source): ?ReflectionProperty` возвращает `null` для динамических свойств. `parameterDeclaration(ReflectionParameter $source): ReflectionParameter` восстанавливает параметр по его нативной функции и позиции. `sameDeclaration($first, $second): bool` сравнивает нативные объявления классов, методов, свойств или параметров, а не идентичность объектов, изменяемое состояние рефлекторов или область поиска. Отрицательный результат также означает невозможность подтвердить идентичность. Из рефлектора метода, содержащего захваченное замыкание (включая `Closure::__invoke` и рефлекторы методов, полученные из параметров замыканий с областью класса или захваченных методов), нельзя восстановить исходное замыкание: восстановление метода возвращает `null`, а идентичность объявлений не подтверждается. При восстановлении параметра сохраняется нативная объявляющая функция, в том числе привязанный экземпляр и область вызова. Переопределённые методы чтения наследников рефлекторов не используются. Операции не кешируют переданные объекты и не проверяют планы атрибутов.
