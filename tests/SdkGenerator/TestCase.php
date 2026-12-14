<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator;

use Hypervel\Filesystem\Filesystem;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\PackageLayout;
use Hypervel\SdkGenerator\Generation\ArtifactGenerator;
use Hypervel\SdkGenerator\Generation\ModelCompiler;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceRepository;
use Hypervel\SdkGenerator\OpenApi\SourceStructure;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\SdkGenerator\Output\OutputManager;
use Hypervel\SdkGenerator\Rendering\PackageValidator;
use Hypervel\SdkGenerator\Rendering\PhpRenderer;
use Hypervel\SdkGenerator\SdkGenerator;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase as BaseTestCase;
use PhpParser\ParserFactory;
use stdClass;

use function json_encode;
use function str_replace;

abstract class TestCase extends BaseTestCase
{
    protected string $tempDir;

    protected Filesystem $files;

    /**
     * Create an isolated source tree for each test class and worker.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem;
        $this->tempDir = ParallelTesting::tempDir(str_replace('\\', '-', static::class));
        $this->files->deleteDirectory($this->tempDir);
        $this->files->makeDirectory($this->tempDir, recursive: true);
    }

    /**
     * Remove all temporary provider files.
     */
    protected function tearDown(): void
    {
        $this->files->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    /**
     * Write exactly the supplied JSON document without repairing test input.
     */
    protected function writeDocument(string $file, array|stdClass $document): void
    {
        $this->files->put($this->tempDir . '/' . $file, json_encode($document, JSON_THROW_ON_ERROR));
    }

    /**
     * Load an entry document through the real loader and reference resolver.
     *
     * @return array{ReferenceResolver, SourceRepository}
     */
    protected function loadReferences(array|stdClass $document, ?OpenApiSource $source = null): array
    {
        $this->writeDocument('api.json', $document);
        $configuration = ($source ?? OpenApiSource::file('api.json')->key('service'))->freeze($this->tempDir . '/sdk.php');
        $repository = new SourceRepository($configuration, new DocumentLoader($this->files, new YamlLoader));

        return [new ReferenceResolver($repository, new SourceStructure), $repository];
    }

    /**
     * Create valid component metadata for definition tests that do not exercise layout validation.
     *
     * @param array<string, string> $requirements
     */
    protected function packageLayout(string $namespace = 'Test\Sdk', array $requirements = []): PackageLayout
    {
        $definition = $this->tempDir . '/sdk.php';
        $this->files->put($definition, '<?php');
        $this->writeDocument('composer.json', [
            'autoload' => ['psr-4' => [$namespace . '\\' => ['src/', 'generated/']]],
            'require' => $requirements + ['php' => '^8.4', 'hypervel/data' => '^0.4', 'hypervel/saloon' => '^0.4', 'hypervel/support' => '^0.4'],
        ]);

        return PackageLayout::fromDefinition($definition, $namespace, 'generated', $this->files);
    }

    /**
     * Build the standalone pipeline with an optional filesystem for I/O failure tests.
     */
    protected function sdkGenerator(?Filesystem $files = null): SdkGenerator
    {
        $files ??= $this->files;
        $parser = (new ParserFactory)->createForNewestSupportedVersion();

        return new SdkGenerator(
            $files,
            new ModelCompiler(new DocumentLoader($files, new YamlLoader)),
            new ArtifactGenerator,
            new PhpRenderer($parser),
            new PackageValidator($files, $parser),
            new OutputManager($files),
        );
    }
}
