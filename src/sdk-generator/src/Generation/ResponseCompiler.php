<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\ResponseConfiguration;
use Hypervel\SdkGenerator\Definition\ResponseMode;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledResponse;
use Hypervel\SdkGenerator\OpenApi\Model\MediaSelection;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\Response;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseDecoder;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseSet;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseStatus;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseValue;
use Hypervel\SdkGenerator\OpenApi\Normalization\MediaNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ResponseNormalizer;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;

use function array_any;
use function array_keys;
use function array_map;
use function in_array;

class ResponseCompiler
{
    /**
     * Combine source selection and wire conversion for one configured source.
     */
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly ResponseNormalizer $responses,
        private readonly ResponseSelector $selector,
        private readonly MediaSelector $media,
        private readonly MediaNormalizer $mediaNormalizer,
        private readonly ResponseValueCompiler $values,
    ) {
    }

    /**
     * Compile selected responses without consuming excluded bodies or inventing declarations.
     */
    public function compile(OperationMetadata $operation, ?ResponseConfiguration $mapping): ResponseSet
    {
        $declarations = $this->responses->declarations($operation, $this->references);
        $selected = $this->selector->statuses($operation, $declarations, $mapping);
        $statuses = array_keys($declarations);

        if ($selected === []) {
            return $this->undescribed($operation, $statuses, $mapping);
        }

        $responses = [];

        foreach ($selected as $status => $source) {
            $responses[] = $this->responses->normalize((string) $status, $source, $operation, $this->references);
        }

        if ($this->needsDecodedValue($mapping) && ! array_any($responses, static fn (Response $response): bool => $response->content !== [])) {
            throw new InvalidDefinitionException("Response mapping for [{$operation->id()}] at [{$operation->rawSource->node->location}] requires a body, but every selected response is no-content.");
        }

        $branches = [];

        foreach ($responses as $response) {
            $status = ResponseStatus::from($response->status, $statuses);

            if ($response->content === [] || $mapping?->mode === ResponseMode::NoContent) {
                $branches[] = new CompiledResponse($status, $response, [], new ResponseValue(ResponseDecoder::None));
                continue;
            }

            $preferences = $mapping->media ?? [];

            if ($mapping?->mode === ResponseMode::Stream && $preferences === []) {
                $selections = [];

                foreach ($response->content as $content) {
                    $this->mediaNormalizer->validate($content, $this->references->version($response->declaration));
                    $selection = $this->media->raw($content, $response->content);
                    $selections[] = $mapping->servedAs === [] ? $selection : $selection->withServedAs(...$mapping->servedAs);
                }

                $branches[] = new CompiledResponse($status, $response, $selections, new ResponseValue(ResponseDecoder::Stream), $status->bodylessStatuses());
                continue;
            }

            $media = null;
            $choices = $mapping?->mode === ResponseMode::Stream
                ? array_map(static fn ($preference): array => [$preference], $preferences)
                : [$preferences];

            foreach ($choices as $choice) {
                $type = $this->media->select($response->content, $choice);
                $media = $type === null ? $this->media->resolveRaw($response->content, $choice) : $this->media->resolve($response->content, $type);

                if ($media !== null) {
                    break;
                }
            }

            if ($media === null) {
                throw new InvalidDefinitionException("Response media for [{$operation->id()}] at [{$response->rawSource->node->location}] matches no declared representation; select a covering ResponseMapping::media() choice.");
            }

            $content = $media->content;

            if ($mapping !== null && $mapping->servedAs !== []) {
                $media = $media->withServedAs(...$mapping->servedAs);
            }

            $this->mediaNormalizer->validate($content, $this->references->version($response->declaration));
            $value = $this->values->compile($content->schema, $media->type, $content->rawSource->node->location, $mapping);
            $branches[] = new CompiledResponse($status, $response, [$media], $value, $status->bodylessStatuses());
        }

        return new ResponseSet($statuses, $branches);
    }

    /**
     * Represent an undescribed successful body separately from source status declarations.
     *
     * @param list<int|string> $statuses
     */
    private function undescribed(OperationMetadata $operation, array $statuses, ?ResponseConfiguration $mapping): ResponseSet
    {
        $location = $operation->rawSource->node->location;
        $mode = $mapping->mode ?? ResponseMode::Automatic;

        if ($operation->method === 'HEAD' || $mode === ResponseMode::NoContent) {
            if ($this->needsDecodedValue($mapping)) {
                throw new InvalidDefinitionException("Response mapping for [{$operation->id()}] at [{$location}] requires a body, but HEAD responses are no-content.");
            }

            return new ResponseSet($statuses, [new CompiledResponse(null, null, [], new ResponseValue(ResponseDecoder::None))]);
        }

        $type = $mapping->media[0] ?? null;
        $media = $type === null ? [] : [new MediaSelection(null, $type, [], $mapping->servedAs ?? [])];

        if ($mode === ResponseMode::Stream) {
            return new ResponseSet($statuses, [new CompiledResponse(null, null, $media, new ResponseValue(ResponseDecoder::Stream))]);
        }

        if ($type === null && $this->needsDecodedValue($mapping)) {
            throw new InvalidDefinitionException("Undescribed responses for [{$operation->id()}] at [{$location}] require a concrete ResponseMapping::media() choice before decoding.");
        }

        if ($type === null) {
            return new ResponseSet(
                $statuses,
                [new CompiledResponse(null, null, [], new ResponseValue(ResponseDecoder::Stream))],
                ["Operation [{$operation->id()}] at [{$location}] describes no success or default response; returning the untouched response stream."],
            );
        }

        $value = $this->values->compile(null, $type, $location, $mapping);

        if ($mapping?->type === null && in_array($value->decoder, [ResponseDecoder::Json, ResponseDecoder::JsonLines], true)) {
            throw new InvalidDefinitionException("Undescribed JSON responses for [{$operation->id()}] at [{$location}] require ResponseMapping::type(); use mixed for intentionally untyped values.");
        }

        return new ResponseSet($statuses, [new CompiledResponse(
            null,
            null,
            $media,
            $value,
            $value->decoder === ResponseDecoder::Stream ? [] : [204, 205],
        )]);
    }

    /**
     * Identify policies that cannot apply to a wholly bodyless response selection.
     */
    private function needsDecodedValue(?ResponseConfiguration $mapping): bool
    {
        return $mapping !== null && ($mapping->type !== null || $mapping->path !== [] || $mapping->mode === ResponseMode::JsonLines);
    }
}
