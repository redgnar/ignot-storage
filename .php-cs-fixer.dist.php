<?php

declare(strict_types=1);

$finder = new PhpCsFixer\Finder()
    ->in([__DIR__ . '/config', __DIR__ . '/migrations', __DIR__ . '/public', __DIR__ . '/src', __DIR__ . '/tests'])
    ->in([__DIR__ . '/examples/contract-register/config', __DIR__ . '/examples/contract-register/src', __DIR__ . '/examples/contract-register/tests'])
    ->notName('reference.php')
    ->append([__FILE__, __DIR__ . '/bin/console', __DIR__ . '/examples/contract-register/bin/console']);

return new PhpCsFixer\Config()
    ->setRiskyAllowed(true)
    ->setCacheFile('.cache/php-cs-fixer.cache')
    ->setRules([
        '@PER-CS' => true,
        '@PHP8x5Migration' => true,
        'declare_strict_types' => true,
        'strict_param' => true,
        'strict_comparison' => true,
        'ordered_imports' => ['imports_order' => ['class', 'function', 'const'], 'sort_algorithm' => 'alpha'],
        'no_unused_imports' => true,
        'global_namespace_import' => ['import_classes' => false, 'import_functions' => false, 'import_constants' => false],
        'native_function_invocation' => ['include' => ['@compiler_optimized']],
        'php_unit_method_casing' => ['case' => 'camel_case'],
    ])
    ->setFinder($finder);
