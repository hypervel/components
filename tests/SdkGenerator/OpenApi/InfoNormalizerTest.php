<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Normalization\InfoNormalizer;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function is_array;

class InfoNormalizerTest extends TestCase
{
    public function testApiVersionAndUninterpretedMetadataRemainSeparateFromTheFeatureLine(): void
    {
        $entry = $this->entry(['title' => 'Example API', 'version' => '2026-09', 'x-owner' => ['platform']]);
        $info = (new InfoNormalizer)->normalize($entry);

        $this->assertSame('Example API', $info->title);
        $this->assertSame('2026-09', $info->version);
        $this->assertNull($info->description);
        $this->assertSame(['platform'], $info->rawSource->get('x-owner')->node->toNative());
    }

    #[DataProvider('invalidInfo')]
    public function testInvalidConsumedFieldsRetainTheirSourcePointers(mixed $info, string $pointer): void
    {
        try {
            (new InfoNormalizer)->normalize($this->entry($info));
            $this->fail('Expected invalid API metadata to fail.');
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame($pointer, $exception->location->pointer);
        }
    }

    /**
     * Cover the info object and required or optional consumed string fields.
     */
    public static function invalidInfo(): iterable
    {
        yield [null, '/info'];
        yield ['API', '/info'];
        yield [['version' => '1'], '/info/title'];
        yield [['title' => 'API', 'version' => 1], '/info/version'];
        yield [['title' => 'API', 'version' => '1', 'description' => null], '/info/description'];
    }

    /**
     * Supply an immutable source entry without filesystem setup.
     */
    private function entry(mixed $info): SourceTarget
    {
        $location = new SourcePointer('/sdk.php', 'service', '/api.json');
        $root = (object) ['openapi' => '3.1.2', 'info' => is_array($info) ? (object) $info : $info];

        return new SourceTarget(SourceNode::from($root, $location), new SourceAddress('/api.json', ''));
    }
}
