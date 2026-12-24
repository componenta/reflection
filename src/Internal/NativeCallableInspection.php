<?php

declare(strict_types=1);

// Load the public entry points before application autoloaders can change
// referenced arguments to the first static call. Implementations stay lazy.
require_once __DIR__ . '/../Reflection.php';
require_once __DIR__ . '/../CallableInspector.php';
require_once __DIR__ . '/../ReflectionType.php';
