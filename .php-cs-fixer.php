<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Runner\Parallel\ParallelConfig;

$maxProcesses = function_exists('swoole_cpu_num') ? swoole_cpu_num() : 4;

return (new Config)
    ->setParallelConfig(new ParallelConfig($maxProcesses))
    ->setRiskyAllowed(true)
    ->setRules([
        '@PSR2' => true,
        '@Symfony' => true,
        '@DoctrineAnnotation' => true,
        '@PhpCsFixer' => true,
        'php_unit_internal_class' => false,
        'php_unit_test_class_requires_covers' => false,
        'phpdoc_no_alias_tag' => false,
        'array_syntax' => [
            'syntax' => 'short',
        ],
        'list_syntax' => [
            'syntax' => 'short',
        ],
        'concat_space' => [
            'spacing' => 'one',
        ],
        'global_namespace_import' => [
            'import_classes' => true,
            'import_constants' => true,
            // Imported native functions resolve at compile time like qualified calls, while call
            // sites stay identical to upstream code. See bin/native-functions/README.md.
            'import_functions' => true,
        ],
        'blank_line_before_statement' => [
            'statements' => [
                'declare',
            ],
        ],
        'general_phpdoc_annotation_remove' => [
            'annotations' => [
                'author',
            ],
        ],
        'ordered_imports' => [
            'imports_order' => [
                'class', 'function', 'const',
            ],
            'sort_algorithm' => 'alpha',
        ],
        'single_line_comment_style' => [
            'comment_types' => [],
        ],
        'yoda_style' => [
            'always_move_variable' => false,
            'equal' => false,
            'identical' => false,
        ],
        'phpdoc_align' => [
            'align' => 'left',
        ],
        'multiline_whitespace_before_semicolons' => [
            'strategy' => 'no_multi_line',
        ],
        'constant_case' => [
            'case' => 'lower',
        ],
        'class_attributes_separation' => true,
        'combine_consecutive_unsets' => true,
        'declare_strict_types' => true,
        'linebreak_after_opening_tag' => true,
        'lowercase_static_reference' => true,
        'no_useless_else' => true,
        'no_unused_imports' => true,
        'not_operator_with_successor_space' => true,
        'not_operator_with_space' => false,
        'ordered_class_elements' => [
            'order' => [
                'use_trait',
            ],
        ],
        'phpdoc_to_comment' => [
            'ignored_tags' => ['var'],
        ],
        // This rewrite removes assignments captured by reference in nested closures.
        'return_assignment' => false,
        'php_unit_method_casing' => [
            'case' => 'camel_case',
        ],
        'php_unit_strict' => false,
        'phpdoc_separation' => false,
        'single_quote' => true,
        'standardize_not_equals' => true,
        'multiline_comment_opening_closing' => true,
        'fully_qualified_strict_types' => false,
        // Explicit nullable declarations avoid PHP 8.4 deprecations.
        'nullable_type_declaration_for_default_null_value' => true,
        'new_with_parentheses' => [
            'named_class' => false,
            'anonymous_class' => false,
        ],
        'single_line_empty_body' => false,
        'ordered_types' => [
            'null_adjustment' => 'always_last',
            'sort_algorithm' => 'none',
        ],
        // Qualifies the listed native functions in namespaced files, which global_namespace_import
        // then turns into `use function` imports. Calls without a namespace already resolve at
        // compile time. The pinned list keeps the rewrite independent of local extensions; see
        // bin/native-functions/README.md.
        'native_function_invocation' => [
            'include' => require __DIR__ . '/bin/native-functions/functions.php',
            'exclude' => require __DIR__ . '/bin/native-functions/excluded.php',
            'scope' => 'namespaced',
            'strict' => false,
        ],
    ])
    ->setFinder(
        PhpCsFixer\Finder::create()
            ->exclude('_archive')
            ->exclude('_tmp')
            ->exclude('node_modules')
            ->exclude('overrides')
            // Skeletons are checked with their own formatter configuration in CI.
            ->exclude('skeletons')
            ->exclude('dogfood/ai/workbench/storage')
            ->exclude('dogfood/modules/bootstrap/cache')
            ->exclude('dogfood/modules/storage')
            ->exclude('src/testbench/workbench/bootstrap/cache')
            ->exclude('src/testbench/workbench/runtime')
            ->exclude('src/testbench/workbench/storage')
            ->exclude('vendor')
            ->notPath('#^bin/(?!sync-skeleton-config/|native-functions/)#')
            // These deliberately omit strict_types so PHP applies its native weak scalar conversion.
            ->notPath('src/container/src/NativeInvoker.php')
            ->notPath('src/data/src/Support/Creation/NativeScalar.php')
            // The SDK fixture is compared byte-for-byte with fresh generator output.
            ->exclude('types/SdkGenerator/AnalysedSdk/generated')
            ->notPath('tests/Data/Fixtures/PhpDocTypeContext.php')
            ->notPath('tests/Foundation/Fixtures/fake-compiled-view.php')
            // The unqualified strlen() call must resolve to the fixture's namespaced strlen().
            ->notPath('tests/PHPStan/Fixtures/Macros/namespaced-macros.php')
            // These fixtures declare namespaced native functions for the native function scanner's tests.
            ->notPath('tests/Foundation/Console/Fixtures/NativeFunctions/')
            // Analyzer data and the fixture application mirror upstream Larastan fixtures, whose syntax and line numbers are deliberate.
            ->notPath('#^tests/PHPStan/((.+/)?data|application)/#')
            ->name('hypervel-sdk')
            ->name('hypervel')
            ->name('hypervel-test-profile')
            ->in(__DIR__)
    )
    ->setUsingCache(false);
