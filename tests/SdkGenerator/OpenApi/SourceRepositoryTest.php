<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\SpecPatch;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\SourceRepository;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\Tests\SdkGenerator\TestCase;

use function hash;

class SourceRepositoryTest extends TestCase
{
    /**
     * Create a source tree with both consumed and unused documents.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->files->put($this->tempDir . '/api.json', '{"openapi":"3.1.0"}');
        $this->files->put($this->tempDir . '/model.yaml', "type: object\nproperties: {}\n");
        $this->files->put($this->tempDir . '/unused.yaml', "invalid: [\xff");
    }

    public function testLoadsPatchedInputsAndOnlyConsumesOtherDocumentsOnDemand(): void
    {
        $source = OpenApiSource::file('api.json')->key('provider')
            ->patch(SpecPatch::add('/title', 'Model', 'Supply model title'), 'model.yaml')
            ->freeze($this->tempDir . '/sdk.php');
        $repository = new SourceRepository($source, new DocumentLoader($this->files, new YamlLoader));
        $entry = $repository->loadInputs();
        $model = $repository->load($this->tempDir . '/model.yaml');

        $this->assertSame('3.1.0', $entry->root->get('openapi')->value);
        $this->assertSame('Model', $model->root->get('title')->value);
        $this->assertSame(hash('xxh128', "type: object\nproperties: {}\n"), $model->hash);
        $this->assertSame($this->tempDir . '/model.yaml', $model->root->get('title')->location->file);
        $this->assertSame('provider', $model->root->get('title')->location->source);
        $this->assertCount(2, $repository->documents());
        $this->assertArrayNotHasKey($this->tempDir . '/unused.yaml', $repository->documents());

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('unused.yaml');

        $repository->load($this->tempDir . '/unused.yaml');
    }

    public function testCachesSuccessfulDecodingAndPatchesForOnlyOneRun(): void
    {
        $source = OpenApiSource::file('api.json')
            ->patch(SpecPatch::replace('/openapi', '3.1.0', '3.0.3', 'Correct feature line'))
            ->freeze($this->tempDir . '/sdk.php');
        $loader = new DocumentLoader($this->files, new YamlLoader);
        $repository = new SourceRepository($source, $loader);
        $entry = $repository->loadInputs();
        $this->files->put($this->tempDir . '/api.json', '{"openapi":"3.1.0","changed":true}');

        $this->assertSame($entry, $repository->load('api.json'));
        $this->assertSame($entry, $repository->loadInputs());
        $this->assertSame('3.0.3', $entry->root->get('openapi')->value);
        $this->assertSame(hash('xxh128', '{"openapi":"3.1.0"}'), $entry->hash);
        $this->assertNull($entry->root->get('changed'));

        $fresh = (new SourceRepository($source, $loader))->loadInputs();
        $this->assertNotSame($entry, $fresh);
        $this->assertTrue($fresh->root->get('changed')->value);
    }

    public function testReferencedFileFailuresRetainSourceContext(): void
    {
        $source = OpenApiSource::file('api.json')->key('provider')->freeze($this->tempDir . '/sdk.php');
        $repository = new SourceRepository($source, new DocumentLoader($this->files, new YamlLoader));

        try {
            $repository->load($this->tempDir . '/missing.yaml');
            $this->fail('A missing consumed file must fail.');
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame($this->tempDir . '/sdk.php', $exception->location->definition);
            $this->assertSame('provider', $exception->location->source);
            $this->assertSame($this->tempDir . '/missing.yaml', $exception->location->file);
            $this->assertSame([], $repository->documents());
        }
    }
}
