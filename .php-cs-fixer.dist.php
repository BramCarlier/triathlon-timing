<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

return (new Config())
    // Allow the explicit PHPUnit rule for self::assert* calls.
    ->setRiskyAllowed(true)
    ->setRules([
        '@auto' => true,
        '@PhpCsFixer' => true,
        '@Symfony' => true,
        'php_unit_test_case_static_method_calls' => ['call_type' => 'self'],
    ])
    ->setFinder(
        (new Finder())
            ->in(__DIR__)
            ->exclude(['bootstrap/cache', 'node_modules', 'storage', 'vendor']),
    );
