<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\SpecPatch;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class OpenApiSourceTest extends TestCase
{
    /**
     * Create component-local sources without valid provider contents.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->files->makeDirectory($this->tempDir . '/resources', recursive: true);
        $this->files->makeDirectory($this->tempDir . '/other');
        $this->files->put($this->tempDir . '/resources/openapi.yaml', "not valid YAML: [\xff");
        $this->files->put($this->tempDir . '/other/schema.json', 'not valid JSON');
    }

    public function testFreezesDefaultsWithoutDecodingAnyProviderFiles(): void
    {
        $source = OpenApiSource::file('resources/openapi.yaml')->freeze($this->tempDir . '/sdk.php');

        $this->assertSame('default', $source->entry->source);
        $this->assertSame($this->tempDir . '/resources/openapi.yaml', $source->entry->file);
        $this->assertSame($this->tempDir . '/resources', $source->root);
        $this->assertNull($source->namespace);
        $this->assertNull($source->revision);
        $this->assertSame([], $source->aliases);
        $this->assertSame([], $source->patches);
    }

    public function testFreezesNamedSourcesAliasesAndOrderedPatches(): void
    {
        $payload = (object) ['type' => 'string'];
        $builder = OpenApiSource::file($this->tempDir . '/resources/openapi.yaml')
            ->key('apps-v1')
            ->root('.')
            ->revision('provider-tag')
            ->namespace('Apps\V1')
            ->alias('HTTPS://EXAMPLE.COM/schema', 'other/schema.json')
            ->patch(SpecPatch::add('/schema', $payload, 'Supply missing schema'))
            ->patch(SpecPatch::replace('/schema/type', 'string', 'integer', 'Correct schema type'))
            ->patch(SpecPatch::remove('/obsolete', true, 'Remove obsolete field'), 'other/schema.json');
        $source = $builder->freeze($this->tempDir . '/sdk.php');
        $builder->key('changed')->namespace('Changed')->revision('changed');
        $payload->type = 'boolean';

        $this->assertSame('apps-v1', $source->entry->source);
        $this->assertSame('Apps\V1', $source->namespace);
        $this->assertSame('provider-tag', $source->revision);
        $this->assertSame($this->tempDir, $source->root);
        $this->assertSame(['https://example.com/schema' => $this->tempDir . '/other/schema.json'], $source->aliases);
        $this->assertCount(2, $source->patches[$source->entry->file]);
        $root = SourceNode::from((object) [], $source->entry);

        foreach ($source->patches[$source->entry->file] as $patch) {
            $root = $patch->apply($root);
        }

        $this->assertSame('integer', $root->get('schema')->get('type')->value);
        $this->assertSame('/schema/type', $root->get('schema')->get('type')->location->pointer);
        $this->assertCount(1, $source->patches[$this->tempDir . '/other/schema.json']);
    }

    #[DataProvider('invalidSources')]
    public function testRejectsInvalidConfigurationBeforeSourceLoading(OpenApiSource $source, string $message): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($message);

        $source->freeze($this->tempDir . '/sdk.php');
    }

    /**
     * Supply source configuration that cannot describe a committed local input.
     */
    public static function invalidSources(): array
    {
        return [
            'empty source key' => [OpenApiSource::file('resources/openapi.yaml')->key(' '), 'must not be empty'],
            'invalid namespace' => [OpenApiSource::file('resources/openapi.yaml')->namespace('Bad-Name'), 'Invalid source namespace'],
            'missing entry' => [OpenApiSource::file('missing.json'), 'not a regular file'],
            'incompatible root' => [OpenApiSource::file('resources/openapi.yaml')->root('other'), 'outside its source root'],
            'remote entry' => [OpenApiSource::file('https://example.com/api.yaml'), 'not a regular file'],
            'relative alias' => [OpenApiSource::file('resources/openapi.yaml')->alias('schema.json', 'other/schema.json'), 'absolute document URI'],
            'fragment alias' => [OpenApiSource::file('resources/openapi.yaml')->alias('https://example.com/api#item', 'other/schema.json'), 'without a fragment'],
            'conflicting alias' => [OpenApiSource::file('resources/openapi.yaml')->alias('https://example.com/schema', 'other/schema.json')->alias('HTTPS://EXAMPLE.COM/schema', 'resources/openapi.yaml'), 'different local files'],
            'missing patch file' => [OpenApiSource::file('resources/openapi.yaml')->patch(SpecPatch::remove('/bad', null, 'Correct field'), 'missing.json'), 'not a regular file'],
        ];
    }
}
