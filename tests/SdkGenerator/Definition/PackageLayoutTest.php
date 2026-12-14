<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Definition\PackageLayout;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function json_encode;
use function symlink;

class PackageLayoutTest extends TestCase
{
    /**
     * Create a component with ordinary Composer ownership metadata.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->files->put($this->tempDir . '/sdk.php', '<?php');
        $this->metadata();
    }

    public function testLoadsAdjacentMetadataWithoutCreatingOutputOrComparingVersions(): void
    {
        $this->metadata(requirements: ['php' => '^8.4', 'hypervel/data' => '*', 'hypervel/saloon' => 'dev-custom', 'hypervel/support' => '^0.4']);
        $layout = $this->layout();

        $this->assertSame($this->tempDir . '/sdk.php', $layout->definition);
        $this->assertSame($this->tempDir, $layout->root);
        $this->assertSame('Example\Sdk', $layout->namespace);
        $this->assertSame($this->tempDir . '/src', $layout->handwritten);
        $this->assertSame($this->tempDir . '/generated', $layout->output);
        $this->assertSame('dev-custom', $layout->requirements['hypervel/saloon']);
        $this->assertDirectoryDoesNotExist($layout->output);
    }

    public function testNestedOutputOverrideMustMatchTheComposerMapping(): void
    {
        $this->metadata(mapping: ['src/', 'build/sdk/']);

        $this->assertSame($this->tempDir . '/build/sdk', $this->layout($this->tempDir . '/build/sdk')->output);
    }

    public function testConditionalImportsRequireDirectPackageDeclarations(): void
    {
        $layout = $this->layout();
        $layout->ensureRequirements('hypervel/saloon');

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('dependency [guzzlehttp/psr7] must be declared directly');

        $layout->ensureRequirements('guzzlehttp/psr7');
    }

    public function testConsumedSourcesCannotLiveInsideReplaceableOutput(): void
    {
        $layout = $this->layout();
        $layout->ensureInputOutsideOutput($this->tempDir . '/generated-other/api.json');

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('must be outside generated output');

        $layout->ensureInputOutsideOutput($this->tempDir . '/generated/api.json');
    }

    #[DataProvider('invalidOutputs')]
    public function testUnsafeOutputDirectoriesFailWithoutWriting(string $output): void
    {
        $this->expectException(InvalidDefinitionException::class);

        $this->layout($output);
    }

    /**
     * Provide output paths that overlap inputs or escape the component.
     */
    public static function invalidOutputs(): iterable
    {
        yield ['.'];
        yield ['src'];
        yield ['src/generated'];
        yield ['../outside'];
        yield ['/outside'];
        yield ['sdk.php'];
        yield ['composer.json/output'];
    }

    public function testOutputSymlinksAreRejected(): void
    {
        $this->files->makeDirectory($this->tempDir . '/actual');
        symlink($this->tempDir . '/actual', $this->tempDir . '/generated');

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('must not contain symlinks');

        $this->layout();
    }

    #[DataProvider('invalidMappings')]
    public function testComposerAutoloadMustUseTheTwoOwnedRoots(mixed $mapping): void
    {
        $this->metadata(mapping: $mapping);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('must map to [src/] followed by');

        $this->layout();
    }

    /**
     * Provide unsupported or reordered Composer mappings.
     */
    public static function invalidMappings(): iterable
    {
        yield ['generated/'];
        yield [['generated/', 'src/']];
        yield [['src/', 'other/']];
        yield [['src/', 'generated/', 'third/']];
        yield [[null, 'generated/']];
    }

    public function testMissingDirectBaseDependencyFails(): void
    {
        $this->metadata(requirements: ['php' => '^8.4']);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('dependency [hypervel/data]');

        $this->layout();
    }

    public function testMalformedComposerJsonIsReportedAtItsFile(): void
    {
        $this->files->put($this->tempDir . '/composer.json', '{');
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Invalid Composer metadata in [' . $this->tempDir . '/composer.json]');

        $this->layout();
    }

    public function testInvalidNamespaceFailsBeforeReadingComposerMetadata(): void
    {
        $this->files->delete($this->tempDir . '/composer.json');
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Invalid SDK namespace');

        PackageLayout::fromDefinition($this->tempDir . '/sdk.php', 'Bad-Namespace', 'generated', $this->files);
    }

    /**
     * Read the test component layout through its public loader.
     */
    private function layout(string $output = 'generated'): PackageLayout
    {
        return PackageLayout::fromDefinition($this->tempDir . '/sdk.php', 'Example\Sdk', $output, $this->files);
    }

    /**
     * Write adjacent metadata without creating handwritten or generated source trees.
     */
    private function metadata(mixed $mapping = ['src/', 'generated/'], ?array $requirements = null): void
    {
        $this->files->put($this->tempDir . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['Example\Sdk\\' => $mapping]],
            'require' => $requirements ?? [
                'php' => '^8.4', 'hypervel/data' => '^0.4', 'hypervel/saloon' => '^0.4', 'hypervel/support' => '^0.4',
            ],
        ], JSON_THROW_ON_ERROR));
    }
}
