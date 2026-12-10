<?php

declare(strict_types=1);

$root = __DIR__;

// The Symfony coding standard, minus the rules that undo the project's own style (CONTRIBUTING.md "Code style (PHP)").
$finder = new PhpCsFixer\Finder()
    ->in(__DIR__)
    ->exclude(['var', 'vendor', 'banks', 'tools'])
    ->notPath(['config/bundles.php', 'config/reference.php'])
    ->append(["{$root}/bin/console", "{$root}/tools/coverage-check.php"]);

$rules = [
    '@Symfony' => true,
    '@Symfony:risky' => true,
    '@PHP8x4Migration' => true,
    'declare_strict_types' => true,
    'strict_comparison' => true,
    'strict_param' => true,
    // Extra parentheses that make a condition clearer stay.
    'no_unneeded_control_parentheses' => false,
    // An argument list may span lines, a throw included.
    'single_line_throw' => false,
    // Global functions stay without a leading backslash.
    'native_function_invocation' => false,
    'native_constant_invocation' => false,
    // Docblocks keep their @param and @return tags.
    'no_superfluous_phpdoc_tags' => false,
    // No space after a cast: (int)$value.
    'cast_spaces' => ['space' => 'none'],
    // One space around a dot, and no column alignment in docblocks.
    'concat_space' => ['spacing' => 'one'],
    'phpdoc_align' => ['align' => 'left'],
    // Global classes are imported, like every other class.
    'global_namespace_import' => ['import_classes' => true, 'import_constants' => false, 'import_functions' => false],
];

return new PhpCsFixer\Config()
    ->setRiskyAllowed(true)
    ->setUnsupportedPhpVersionAllowed(true)
    ->setRules($rules)
    ->setFinder($finder)
    ->setCacheFile("{$root}/var/cache/php-cs-fixer.cache");
