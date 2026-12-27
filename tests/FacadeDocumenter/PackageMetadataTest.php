<?php

declare(strict_types=1);

namespace Hypervel\Tests\FacadeDocumenter;

use Hypervel\Tests\TestCase;
use JsonException;

use function array_keys;
use function file_get_contents;
use function json_decode;
use function sort;

class PackageMetadataTest extends TestCase
{
    /**
     * Ensure Facade Documenter declares its direct runtime dependencies.
     *
     * @throws JsonException
     */
    public function testDirectRuntimeDependenciesAreDeclared(): void
    {
        $composer = json_decode(
            file_get_contents(__DIR__ . '/../../src/facade-documenter/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $dependencies = array_keys($composer['require']);
        $expectedDependencies = [
            'php',
            'composer-runtime-api',
            'ext-tokenizer',
            'phpstan/phpdoc-parser',
            'hypervel/filesystem',
            'hypervel/support',
        ];

        sort($dependencies);
        sort($expectedDependencies);

        $this->assertSame($expectedDependencies, $dependencies);
    }

    /**
     * Ensure the root production bin keeps its parser dependency at runtime.
     *
     * @throws JsonException
     */
    public function testRootProductionBinKeepsParserDependencyAtRuntime(): void
    {
        $composer = json_decode(
            file_get_contents(__DIR__ . '/../../composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertContains('src/facade-documenter/facade.php', $composer['bin']);
        $this->assertArrayHasKey('phpstan/phpdoc-parser', $composer['require']);
        $this->assertArrayNotHasKey('phpstan/phpdoc-parser', $composer['require-dev']);
    }
}
