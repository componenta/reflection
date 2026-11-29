<?php

declare(strict_types=1);

namespace Componenta\Reflection\Benchmarks\Structural;

use Attribute;

#[Attribute(Attribute::TARGET_ALL | Attribute::IS_REPEATABLE)]
final class Flag
{
    public function __construct(public string $value) {}
}

#[Attribute(Attribute::TARGET_ALL)]
final class LateFlag {}
#[Attribute(Attribute::TARGET_ALL)]
final class MissingFlag {}

#[Flag('small')]
final class Small
{
    #[Flag('method')]
    public function run(): void {}
}

// The generated source contains only fixed benchmark declarations.
// Keep symbol table allocation outside measured regions.
$source = '';
for ($i = 0; $i < 96; ++$i) {
    $prefix = $i % 8 === 0 ? '#[Flag("member")] ' : '';
    $source .= $prefix . 'public function method' . $i . '(): void {} ';
    $source .= $prefix . 'public string $property' . $i . ' = ""; ';
    $source .= $prefix . 'public const VALUE_' . $i . ' = ' . $i . '; ';
}
eval('namespace ' . __NAMESPACE__ . '; #[Flag("class")] final class Large { ' . $source
    . '#[LateFlag] public const LAST = 1; }');

interface A {}
interface B {}
interface C {}
final class Both implements A, B {}
final class OnlyC implements C {}
