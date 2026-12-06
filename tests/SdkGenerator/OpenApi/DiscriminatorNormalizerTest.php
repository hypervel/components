<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Normalization\DiscriminatorNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function is_array;

class DiscriminatorNormalizerTest extends TestCase
{
    public function testMappingsRetainLiteralNamesAndTheirReferenceLocations(): void
    {
        $schema = $this->schema(['propertyName' => 'kind.name', 'mapping' => ['dog/~' => 'Dog', '0' => './external.json#/$defs/Pet']]);
        $discriminator = (new DiscriminatorNormalizer)->normalize($schema, OpenApiVersion::OpenApi31);

        $this->assertSame('kind.name', $discriminator->property);
        $this->assertSame('Dog', $discriminator->mapping['dog/~']->node->value);
        $this->assertSame('./external.json#/$defs/Pet', $discriminator->mapping[0]->node->value);
        $this->assertSame('/Pet/discriminator/mapping/dog~1~0', $discriminator->mapping['dog/~']->address->pointer);
        $this->assertSame($schema->discriminator, $discriminator->rawSource);
    }

    public function testSwaggerPropertyNamesUseTheSameNormalizedRepresentation(): void
    {
        $discriminator = (new DiscriminatorNormalizer)->normalize($this->schema('kind', OpenApiVersion::Swagger20), OpenApiVersion::Swagger20);

        $this->assertSame('kind', $discriminator->property);
        $this->assertSame([], $discriminator->mapping);
    }

    public function testAbsentAndIgnoredLegacyDeclarationsDoNotCreateDispatchMetadata(): void
    {
        $source = $this->schema(null)->rawSource;
        $normalizer = new DiscriminatorNormalizer;
        $this->assertNull($normalizer->normalize(new Schema($source), OpenApiVersion::OpenApi31));
        $legacy = new SourceTarget(
            SourceNode::from((object) ['$ref' => '#/Base', 'discriminator' => false], $source->node->location),
            $source->address,
        );

        $this->assertNull($normalizer->normalize((new SchemaNormalizer)->normalize($legacy, OpenApiVersion::OpenApi30), OpenApiVersion::OpenApi30));
    }

    #[DataProvider('invalidDeclarations')]
    public function testInvalidDeclarationsFailAtTheConsumedField(mixed $value, OpenApiVersion $version, string $pointer): void
    {
        try {
            (new DiscriminatorNormalizer)->normalize($this->schema($value, $version), $version);
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame('/Pet/discriminator' . $pointer, $exception->location->pointer);

            return;
        }

        $this->fail('An invalid discriminator was accepted.');
    }

    /**
     * Cover malformed declarations and the unsupported 3.2 extension.
     */
    public static function invalidDeclarations(): iterable
    {
        yield 'Swagger object' => [['propertyName' => 'kind'], OpenApiVersion::Swagger20, ''];
        yield 'modern string' => ['kind', OpenApiVersion::OpenApi30, ''];
        yield 'missing property' => [[], OpenApiVersion::OpenApi31, '/propertyName'];
        yield 'non-string property' => [['propertyName' => false], OpenApiVersion::OpenApi31, '/propertyName'];
        yield 'mapping list' => [['propertyName' => 'kind', 'mapping' => ['Dog']], OpenApiVersion::OpenApi31, '/mapping'];
        yield 'mapping target' => [['propertyName' => 'kind', 'mapping' => ['dog' => false]], OpenApiVersion::OpenApi31, '/mapping/dog'];
        yield 'default mapping' => [['propertyName' => 'kind', 'defaultMapping' => 'Dog'], OpenApiVersion::OpenApi32, '/defaultMapping'];
    }

    /**
     * Normalize real local schema facts without resolving any mapping target.
     */
    private function schema(mixed $discriminator, OpenApiVersion $version = OpenApiVersion::OpenApi31): Schema
    {
        if (is_array($discriminator)) {
            $discriminator = (object) $discriminator;
        }

        $location = new SourcePointer('/sdk.php', 'service', '/api.json', '/Pet');
        $source = new SourceTarget(SourceNode::from((object) ['discriminator' => $discriminator], $location), new SourceAddress('/api.json', '/Pet'));

        return (new SchemaNormalizer)->normalize($source, $version);
    }
}
