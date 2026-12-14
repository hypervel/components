<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\ResponseConfiguration;
use Hypervel\SdkGenerator\Definition\ResponseMode;
use Hypervel\SdkGenerator\Definition\Transport;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\Concerns\SelectsQualifiedRules;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledResponse;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseDecoder;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseSet;

use function array_any;
use function in_array;

class TransportSelector
{
    use SelectsQualifiedRules;

    /**
     * Track explicit transport policies for one generation run.
     *
     * @param list<array{operation: string, source: ?string, value: Transport}> $rules
     */
    public function __construct(private readonly string $definition, private readonly array $rules)
    {
    }

    /**
     * Select effective policy and reject an unsupported upgrade before body compilation.
     */
    public function select(OperationMetadata $operation, ?Transport $variant = null): ?Transport
    {
        $identifier = $operation->id();
        $selected = $this->selectRule('transport', $this->rules, $identifier, $operation->source);

        $transport = $variant ?? $selected['value'] ?? null;

        if ($transport === Transport::UpgradedConnection) {
            throw new InvalidDefinitionException("Operation [{$identifier}] at [{$operation->rawSource->node->location}] requires an upgraded connection unsupported by Hypervel Saloon; exclude it and use a handwritten transport.");
        }

        return $transport;
    }

    /**
     * Default explicit streaming to raw consumption before reading response schemas.
     */
    public function responsePolicy(OperationMetadata $operation, ?Transport $transport, ?ResponseConfiguration $mapping): ?ResponseConfiguration
    {
        if ($transport !== Transport::StreamingResponse || ($mapping->mode ?? ResponseMode::Automatic) !== ResponseMode::Automatic) {
            return $mapping;
        }

        if (($mapping->path ?? []) !== [] || $mapping?->type !== null) {
            throw new InvalidDefinitionException("Streaming operation [{$operation->id()}] at [{$operation->rawSource->node->location}] has an Automatic decoded path or type; select an explicit stream() or jsonLines() response mapping.");
        }

        return ($mapping ?? new ResponseConfiguration)->withMode(ResponseMode::Stream);
    }

    /**
     * Infer streaming after response compilation while honoring explicit policy.
     */
    public function resolve(OperationMetadata $operation, ?Transport $transport, ?ResponseConfiguration $mapping, ResponseSet $responses): Transport
    {
        $streaming = in_array($mapping?->mode, [ResponseMode::Stream, ResponseMode::JsonLines], true);

        if ($streaming && $transport === Transport::Ordinary) {
            throw new InvalidDefinitionException("Operation [{$operation->id()}] in [{$this->definition}] cannot use ordinary transport with a streaming response mapping.");
        }

        if ($transport !== null) {
            return $transport;
        }

        $streaming = $streaming || array_any($responses->branches, static fn (CompiledResponse $response): bool => $response->source !== null && in_array($response->value->decoder, [ResponseDecoder::Stream, ResponseDecoder::JsonLines], true));

        return $streaming ? Transport::StreamingResponse : Transport::Ordinary;
    }

    /**
     * Reject transport rules that match no selected operation.
     */
    public function validate(): void
    {
        foreach ($this->rules as $index => $rule) {
            if (isset($this->matched['transport'][$index])) {
                continue;
            }

            $qualification = $rule['source'] === null ? '' : " for source [{$rule['source']}]";

            throw InvalidDefinitionException::withSuggestions(
                "Transport rule [{$rule['operation']}]{$qualification} in [{$this->definition}] matches no selected operation.",
                $rule['operation'],
                $this->availableNames('transport'),
            );
        }
    }
}
