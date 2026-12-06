<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\Saloon\Http\Response as SaloonResponse;
use Hypervel\SdkGenerator\Definition\ResponseConfiguration;
use Hypervel\SdkGenerator\Definition\ResponseMapping;
use Hypervel\SdkGenerator\Definition\ResponseMode;
use Hypervel\SdkGenerator\Definition\Transport;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\TransportSelector;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledResponse;
use Hypervel\SdkGenerator\OpenApi\Model\MediaContent;
use Hypervel\SdkGenerator\OpenApi\Model\MediaSelection;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\PathItem;
use Hypervel\SdkGenerator\OpenApi\Model\Response;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseDecoder;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseSet;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseStatus;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseValue;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_reverse;

class TransportSelectorTest extends TestCase
{
    public function testSourceAndVariantOverridesDoNotDependOnRuleOrder(): void
    {
        $rules = [
            ['operation' => 'getValue', 'source' => null, 'value' => Transport::Ordinary],
            ['operation' => 'getValue', 'source' => 'one', 'value' => Transport::StreamingResponse],
        ];

        foreach ([$rules, array_reverse($rules)] as $ordered) {
            $selector = new TransportSelector('/sdk.php', $ordered);
            $this->assertSame(Transport::StreamingResponse, $selector->select($this->operation('one')));
            $this->assertSame(Transport::Ordinary, $selector->select($this->operation('two')));
            $this->assertSame(Transport::Ordinary, $selector->select($this->operation('one'), Transport::Ordinary));
            $selector->validate();
        }
    }

    public function testUnmatchedSourceRuleRemainsStale(): void
    {
        $selector = new TransportSelector('/sdk.php', [
            ['operation' => 'getValue', 'source' => 'one', 'value' => Transport::Ordinary],
        ]);
        $this->assertNull($selector->select($this->operation('two')));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('for source [one]');
        $selector->validate();
    }

    public function testOnlyAnExplicitRequiredUpgradeIsRejected(): void
    {
        $operation = $this->operation('service', ['x-kubernetes-action' => 'connect']);
        $selector = new TransportSelector('/sdk.php', []);
        $this->assertNull($selector->select($operation));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('requires an upgraded connection');
        $selector->select($operation, Transport::UpgradedConnection);
    }

    #[DataProvider('responseTransports')]
    public function testResponseInferencePreservesTheOrdinaryUndescribedFallback(ResponseDecoder $decoder, bool $declared, Transport $expected): void
    {
        $operation = $this->operation();
        $selector = new TransportSelector('/sdk.php', []);
        $response = $this->response($operation->rawSource, $decoder, $declared);

        $this->assertSame($expected, $selector->resolve($operation, null, null, $response));
        $this->assertSame(Transport::Ordinary, $selector->resolve($operation, Transport::Ordinary, null, $response));
    }

    /**
     * Distinguish declared raw bodies from an undescribed response's stream access.
     */
    public static function responseTransports(): iterable
    {
        yield [ResponseDecoder::Json, true, Transport::Ordinary];
        yield [ResponseDecoder::Stream, true, Transport::StreamingResponse];
        yield [ResponseDecoder::Stream, false, Transport::Ordinary];
        yield [ResponseDecoder::None, true, Transport::Ordinary];
    }

    public function testEffectiveStreamingPoliciesCannotBeOverriddenWithOrdinaryTransport(): void
    {
        $operation = $this->operation();
        $selector = new TransportSelector('/sdk.php', []);

        foreach ([ResponseMapping::make()->stream(), ResponseMapping::make()->jsonLines()] as $mapping) {
            $configuration = $mapping->freeze($this->packageLayout());
            $responses = $this->response($operation->rawSource, ResponseDecoder::Stream, false);
            $this->assertSame(Transport::StreamingResponse, $selector->resolve($operation, null, $configuration, $responses));

            try {
                $selector->resolve($operation, Transport::Ordinary, $configuration, $responses);
                $this->fail('An effective streaming policy cannot use ordinary transport.');
            } catch (InvalidDefinitionException $exception) {
                $this->assertStringContainsString('ordinary transport with a streaming response mapping', $exception->getMessage());
            }
        }
    }

    public function testExplicitStreamingAdjustsOnlyAutomaticDecodingAndRetainsOtherPolicyFields(): void
    {
        $operation = $this->operation();
        $selector = new TransportSelector('/sdk.php', []);

        foreach (ResponseMode::cases() as $mode) {
            $mapping = new ResponseConfiguration(['200'], [MediaType::parse('application/json')], mode: $mode, responseClass: SaloonResponse::class);
            $streaming = $selector->responsePolicy($operation, Transport::StreamingResponse, $mapping);

            $this->assertSame($mode === ResponseMode::Automatic ? ResponseMode::Stream : $mode, $streaming->mode);
            $this->assertSame($mapping->statuses, $streaming->statuses);
            $this->assertSame($mapping->media, $streaming->media);
            $this->assertSame($mapping->responseClass, $streaming->responseClass);
            $this->assertSame($mode, $mapping->mode);
            $this->assertSame($mapping, $selector->responsePolicy($operation, null, $mapping));
        }

        $this->assertSame(ResponseMode::Stream, $selector->responsePolicy($operation, Transport::StreamingResponse, null)->mode);
        $this->assertNull($selector->responsePolicy($operation, Transport::Ordinary, null));
    }

    public function testStreamingRejectsAnAutomaticDecodedTypeBeforeCompilingTheResponse(): void
    {
        $selector = new TransportSelector('/sdk.php', []);
        $mapping = ResponseMapping::make()->type('string')->freeze($this->packageLayout());

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Automatic decoded path or type');
        $selector->responsePolicy($this->operation(), Transport::StreamingResponse, $mapping);
    }

    /**
     * Describe a selected operation without a provider-specific transport heuristic.
     */
    private function operation(string $source = 'service', array $extensions = []): OperationMetadata
    {
        $location = new SourcePointer('/sdk.php', $source, '/api.json', '/paths/~1value/get');
        $node = SourceNode::from((object) $extensions, $location);
        $target = new SourceTarget($node, new SourceAddress('/api.json', $location->pointer));

        return new OperationMetadata($source, '/value', 'GET', 'getValue', [], false, $node->value, $target, $target, new PathItem($target, []));
    }

    /**
     * Supply the compiled response facts used for transport inference.
     */
    private function response(SourceTarget $source, ResponseDecoder $decoder, bool $declared): ResponseSet
    {
        $media = $decoder === ResponseDecoder::None ? null : new MediaContent(
            MediaType::parse($decoder === ResponseDecoder::Json ? 'application/json' : 'application/octet-stream'),
            null,
            null,
            $source,
        );
        $response = $declared ? new Response('200', 'Value', [], $media === null ? [] : [$media], $source, $source) : null;

        return new ResponseSet($declared ? [200] : [], [new CompiledResponse(
            $declared ? ResponseStatus::from('200', [200]) : null,
            $response,
            $declared && $media !== null ? [new MediaSelection($media, $media->type, [])] : [],
            new ResponseValue($decoder),
        )]);
    }
}
