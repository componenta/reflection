<?php

declare(strict_types=1);

use Pest\Mutate\Cache\FileStore;
use Pest\Mutate\Mutation;
use Pest\Mutate\Mutators\Sets\DefaultSet;
use Pest\Mutate\Support\MutationGenerator;
use Pest\Mutate\Support\PhpParserFactory;
use Pest\Support\Container;
use PhpParser\PrettyPrinter\Standard;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Finder\SplFileInfo;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$output = $argv[1] ?? throw new InvalidArgumentException('Provide an empty output directory.');
if (!is_dir($output) || count(scandir($output) ?: []) !== 2) {
    throw new InvalidArgumentException('The output directory must exist and be empty.');
}

$plugin = dirname((new ReflectionClass(Mutation::class))->getFileName() ?: throw new RuntimeException('Missing mutation plugin source.'), 2);
$storage = $plugin . '/.temp/mutations';
if (!is_dir($storage) && !mkdir($storage, 0700, true)) {
    throw new RuntimeException('Cannot prepare Pest mutation storage.');
}
Container::getInstance()->add(CacheInterface::class, new FileStore($output . '/cache'));
$generator = new MutationGenerator();
$parser = PhpParserFactory::make();
$printer = new Standard();
$mutators = DefaultSet::mutators();
$manifest = ['controls' => [], 'mutants' => []];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
$files = [];
foreach ($iterator as $file) {
    if ($file->isFile() && $file->getExtension() === 'php') {
        $files[] = $file->getPathname();
    }
}
sort($files, SORT_STRING);
foreach ($files as $file) {
    $relative = substr($file, strlen($root) + 1);
    $source = file_get_contents($file);
    if ($source === false) {
        throw new RuntimeException('Cannot read ' . $relative);
    }
    $ast = $parser->parse($source);
    if ($ast === null) {
        throw new RuntimeException('Cannot parse ' . $relative);
    }
    // The generator reprints whole files. Verify an unmutated reprint as a control.
    $control = $output . '/control-' . hash('sha256', $relative) . '.php';
    if (file_put_contents($control, $printer->prettyPrintFile($ast)) === false) {
        throw new RuntimeException('Cannot save control source.');
    }
    $manifest['controls'][] = ['path' => $relative, 'source' => $control];

    foreach ($generator->generate(new SplFileInfo($file, dirname($relative), $relative), $mutators) as $mutation) {
        $target = $output . '/' . $mutation->id . '.php';
        if (file_put_contents($target, $mutation->modifiedSource()) === false) {
            throw new RuntimeException('Cannot save mutated source.');
        }
        $manifest['mutants'][$mutation->id] = [
            'id' => $mutation->id,
            'path' => $relative,
            'line' => $mutation->startLine,
            'operator' => $mutation->mutator,
            'source' => $target,
            'diff' => $mutation->diff,
        ];
    }
}
$manifest['mutants'] = array_values($manifest['mutants']);
if ($manifest['mutants'] === [] || file_put_contents($output . '/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)) === false) {
    throw new RuntimeException('No valid mutation manifest was generated.');
}
printf("Generated %d mutations in %d source files.\n", count($manifest['mutants']), count($files));
