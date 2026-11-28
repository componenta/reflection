<?php

declare(strict_types=1);

namespace Componenta\Reflection\Internal;

/** @internal A valid callable without a concrete reflection declaration. */
final class UnreflectableCallable extends \InvalidArgumentException {}
