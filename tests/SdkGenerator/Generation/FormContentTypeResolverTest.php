<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\FormContentTypeResolver;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class FormContentTypeResolverTest extends TestCase
{
    #[DataProvider('defaultTypes')]
    public function testDefaultsFollowSourceVersionAndArrayItems(mixed $schema, string $version, bool $inline, string $expected): void
    {
        [$resolver, $use] = $this->prepare($schema, $version, $inline);

        $this->assertSame($expected, $resolver->resolve($use)->value);
    }

    /**
     * Cover the field default tables without turning encoded strings into binary streams.
     */
    public static function defaultTypes(): iterable
    {
        yield [['type' => 'string'], '3.0.4', false, 'text/plain'];
        yield [['type' => 'string', 'format' => 'date-time'], '3.1.2', false, 'text/plain'];
        yield [['type' => 'string', 'format' => 'binary'], '3.0.4', false, 'application/octet-stream'];
        yield [['type' => 'string', 'format' => 'byte'], '3.0.4', false, 'application/octet-stream'];
        yield [['type' => 'string', 'format' => 'binary'], '3.1.2', false, 'text/plain'];
        yield [['type' => 'string', 'contentEncoding' => 'base64url'], '3.1.2', false, 'application/octet-stream'];
        yield [['type' => 'object', 'contentEncoding' => 'base64'], '3.1.2', false, 'application/json'];
        yield [['type' => ['string', 'integer', 'null']], '3.1.2', false, 'text/plain'];
        yield [['type' => ['boolean', 'null']], '3.1.2', false, 'text/plain'];
        yield [['type' => 'null'], '3.1.2', false, 'text/plain'];
        yield [['type' => 'object'], '3.0.4', false, 'application/json'];
        yield [['properties' => ['value' => ['$ref' => 'unread.json']], 'title' => false], '3.0.4', false, 'application/json'];
        yield [['items' => ['properties' => ['value' => ['$ref' => 'unread.json']]]], '3.1.2', false, 'application/json'];
        yield [['type' => 'array', 'items' => ['type' => 'object']], '3.0.4', false, 'application/json'];
        yield [['type' => ['array', 'null'], 'items' => ['type' => 'string', 'contentEncoding' => 'base64']], '3.1.2', false, 'application/octet-stream'];
        yield [['type' => 'file', 'name' => 'value', 'in' => 'formData'], '2.0', true, 'application/octet-stream'];
        yield [['type' => 'array', 'name' => 'value', 'in' => 'formData', 'items' => ['type' => 'integer']], '2.0', true, 'text/plain'];
        yield [(object) [], '3.1.2', false, 'application/octet-stream'];
        yield [null, '3.1.2', false, 'application/octet-stream'];
        yield [['type' => 'object', 'properties' => [], 'format' => []], '3.0.4', false, 'application/json'];
        yield [['type' => 'string', 'enum' => [], 'format' => []], '3.1.2', false, 'text/plain'];
        yield [['type' => 'integer', 'format' => []], '3.0.4', false, 'text/plain'];
        yield [['type' => 'array', 'format' => [], 'items' => ['type' => 'object', 'properties' => []]], '3.1.2', false, 'application/json'];
        yield [['type' => 'array', 'items' => true], '3.1.2', false, 'application/octet-stream'];
        yield [['type' => 'array', 'items' => false], '3.1.2', false, 'application/octet-stream'];
        yield [['type' => 'array', 'prefixItems' => [['type' => 'object']], 'items' => ['type' => 'string']], '3.1.2', false, 'text/plain'];
    }

    public function testConjunctionsAndReferencesRetainTheSourceDefault(): void
    {
        $this->files->put($this->tempDir . '/field.yaml', "type: string\nformat: binary\n");
        [$resolver, $use] = $this->prepare(['$ref' => 'field.yaml', 'format' => 'date'], '3.0.4');
        $this->assertSame('application/octet-stream', $resolver->resolve($use)->value);

        [$resolver, $use] = $this->prepare(['allOf' => [
            ['type' => 'array', 'items' => ['type' => 'string']],
            ['items' => ['contentEncoding' => 'base64']],
        ]]);
        $this->assertSame('application/octet-stream', $resolver->resolve($use)->value);
    }

    public function testLegacyReferenceSiblingsCannotSupplyOrInvalidateTheDefault(): void
    {
        $this->files->put($this->tempDir . '/field.yaml', "type: string\n");
        [$resolver, $use] = $this->prepare(['$ref' => 'field.yaml', 'format' => 'binary'], '3.0.4');
        $this->assertSame('text/plain', $resolver->resolve($use)->value);

        [$resolver, $use] = $this->prepare(['$ref' => 'field.yaml', 'format' => [], 'items' => 42], '3.0.4');
        $this->assertSame('text/plain', $resolver->resolve($use)->value);
    }

    public function testImpossibleRootReturnsNoMediaWhileImpossibleItemsStillRequireAnExplicitEncoding(): void
    {
        $impossible = ['allOf' => [['type' => 'string'], ['type' => 'null']]];
        [$resolver, $use] = $this->prepare($impossible);
        $this->assertNull($resolver->resolve($use));

        [$resolver, $use] = $this->prepare(false);
        $this->assertNull($resolver->resolve($use));

        [$resolver, $use] = $this->prepare(['type' => 'array', 'items' => $impossible]);
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('/components/schemas/Value/items');
        $resolver->resolve($use);
    }

    #[DataProvider('invalidConsumedFacts')]
    public function testOnlyConsumedMediaFactsAreValidatedAtTheirOwnPointer(array $schema, string $version, string $pointer): void
    {
        [$resolver, $use] = $this->prepare($schema, $version);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('/components/schemas/Value/' . $pointer);
        $resolver->resolve($use);
    }

    /**
     * Cover malformed facts only where the media default actually consumes them.
     */
    public static function invalidConsumedFacts(): iterable
    {
        yield [['type' => 'string', 'format' => []], '3.0.4', 'format'];
        yield [['type' => 'array', 'items' => 42], '3.1.2', 'items'];
        yield [['type' => 'array', 'items' => true], '3.0.4', 'items'];
        yield [['type' => 'array'], '3.0.4', 'items'];
    }

    #[DataProvider('ambiguousDefaults')]
    public function testAmbiguousAndImpossibleDefaultsHaveActionableErrors(mixed $schema, string $reason): void
    {
        [$resolver, $use] = $this->prepare($schema);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage($reason);
        $resolver->resolve($use);
    }

    /**
     * Cover conflicting media defaults, impossible fields and recursive item definitions.
     */
    public static function ambiguousDefaults(): iterable
    {
        yield [['type' => ['string', 'object']], 'declare its encoding contentType'];
        yield [['type' => ['array', 'string']], 'declare its encoding contentType'];
        yield [['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Value']], 'recursive array'];
        yield [['$schema' => 'https://example.test/custom', 'type' => 'object'], 'opaque dialect'];
        yield [['type' => 'array', 'items' => ['$schema' => 'https://example.test/custom']], 'opaque dialect'];
    }

    /**
     * Resolve defaults through the real source graph, including Swagger inline fields.
     */
    private function prepare(mixed $schema, string $version = '3.1.2', bool $inline = false): array
    {
        $document = [$version === '2.0' ? 'swagger' : 'openapi' => $version];
        $document[$inline ? 'parameters' : 'components'] = $inline
            ? ['value' => $schema]
            : ['schemas' => ['Value' => $schema]];
        [$references] = $this->loadReferences($document);
        $target = $inline
            ? $references->entry()->get('parameters')->get('value')
            : $references->entry()->get('components')->get('schemas')->get('Value');
        $resolver = new FormContentTypeResolver($references, new SchemaResolver($references, new SchemaNormalizer));

        return [$resolver, $schema === null ? null : new SchemaUse($target, SchemaDirection::Input, $inline)];
    }
}
