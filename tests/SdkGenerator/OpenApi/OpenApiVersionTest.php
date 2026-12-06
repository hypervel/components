<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class OpenApiVersionTest extends TestCase
{
    #[DataProvider('supportedVersions')]
    public function testUsesTheFeatureLineRatherThanTheProviderVersion(array $document, OpenApiVersion $version, bool $identifiers): void
    {
        $document['info'] = ['version' => '2030-12-31'];
        $root = SourceNode::from($document, new SourcePointer('/sdk/sdk.php', 'default', '/sdk/api.json'));

        $this->assertSame($version, OpenApiVersion::fromDocument($root));
        $this->assertSame($identifiers, $version->hasSchemaIdentifiers());
    }

    /**
     * Supply each supported feature line, including a later patch version.
     */
    public static function supportedVersions(): array
    {
        return [
            [['swagger' => '2.0'], OpenApiVersion::Swagger20, false],
            [['openapi' => '3.0.4'], OpenApiVersion::OpenApi30, false],
            [['openapi' => '3.1.99'], OpenApiVersion::OpenApi31, true],
            [['openapi' => '3.2.1'], OpenApiVersion::OpenApi32, true],
        ];
    }

    #[DataProvider('invalidVersions')]
    public function testRejectsUnsupportedOrAmbiguousDeclarations(array $document, string $pointer): void
    {
        $root = SourceNode::from($document, new SourcePointer('/sdk/sdk.php', 'default', '/sdk/api.json'));

        try {
            OpenApiVersion::fromDocument($root);
            $this->fail('The invalid document version must be rejected.');
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame($pointer, $exception->location->pointer);
        }
    }

    /**
     * Supply malformed versions and an unsupported generation-affecting root field.
     */
    public static function invalidVersions(): array
    {
        return [
            [[], ''],
            [['swagger' => '2.0', 'openapi' => '3.0.0'], ''],
            [['swagger' => 2.0], '/swagger'],
            [['swagger' => '1.2'], '/swagger'],
            [['openapi' => null], '/openapi'],
            [['openapi' => '3.1'], '/openapi'],
            [['openapi' => '3.1.0-beta'], '/openapi'],
            [['openapi' => '3.3.0'], '/openapi'],
            [['openapi' => '3.2.0', '$self' => 'api.json'], '/$self'],
        ];
    }
}
