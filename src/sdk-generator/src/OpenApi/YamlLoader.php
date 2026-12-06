<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Exceptions\ConversionException;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\ConversionContext;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\Scalar as YamlScalar;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Options\ConversionOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\MergeTag;
use Hypervel\Yaml\Yaml;

use function is_finite;
use function is_float;
use function is_string;

class YamlLoader
{
    private readonly ParseOptions $options;

    private readonly ConversionOptions $conversion;

    /**
     * Reuse immutable parsing settings without retaining individual documents.
     */
    public function __construct()
    {
        $this->options = new ParseOptions(schema: Schema::core()->withMergeKeys()->withKnownTags(false));
        $this->conversion = new ConversionOptions(associative: false);
    }

    /**
     * Load YAML through the native parser and apply OpenAPI source policies.
     */
    public function load(string $contents, SourcePointer $location): SourceNode
    {
        try {
            $document = Yaml::parseDocument($contents, $this->options);
        } catch (ParseException $exception) {
            throw new InvalidOpenApiException(
                $exception->diagnostic->message,
                $location,
                $exception->diagnostic->position?->line,
                $exception->diagnostic->position?->column,
                $exception,
            );
        }

        $diagnostic = $document->errors[0] ?? $document->warnings[0] ?? null;

        if ($diagnostic !== null) {
            throw new InvalidOpenApiException(
                $diagnostic->message,
                $location,
                $diagnostic->position?->line,
                $diagnostic->position?->column,
            );
        }

        if ($document->directives->version !== Version::Yaml12) {
            throw new InvalidOpenApiException('OpenAPI source files must use YAML 1.2.', $location);
        }

        try {
            $context = new ConversionContext($document, $this->conversion);
            $this->validate($document->value, $context, $location);

            return SourceNode::from($context->convert(), $location);
        } catch (ConversionException $exception) {
            $position = $exception->range === null ? null : $document->positionAt($exception->range[0]);

            throw new InvalidOpenApiException($exception->getMessage(), $location, $position?->line, $position?->column, $exception);
        } catch (DepthLimitException $exception) {
            throw new InvalidOpenApiException($exception->getMessage(), $location, previous: $exception);
        }
    }

    /**
     * Check each representation occurrence without expanding collection aliases.
     */
    private function validate(Node $node, ConversionContext $context, SourcePointer $location, bool $atKey = false): void
    {
        $resolved = $context->resolve($node);

        if ($resolved instanceof YamlScalar && $resolved->definition instanceof MergeTag) {
            if (! $atKey) {
                $this->reject('A merge key cannot be used as an OpenAPI value.', $node, $context->document, $location);
            }

            return;
        }

        if ($resolved instanceof YamlScalar && is_float($resolved->value) && ! is_finite($resolved->value)) {
            $this->reject('Non-finite numbers cannot be represented in OpenAPI.', $node, $context->document, $location);
        }

        if ($atKey) {
            if (! $resolved instanceof YamlScalar || $resolved->value === null) {
                $this->reject('OpenAPI object keys must be strings. Quote the intended key.', $node, $context->document, $location);
            }

            if (! is_string($resolved->value) && $resolved->source !== (string) $context->nativeKey($resolved)) {
                $this->reject('Quote the YAML key to preserve its spelling.', $node, $context->document, $location);
            }
        }

        if ($node instanceof Alias) {
            return;
        }

        if ($node instanceof Mapping) {
            foreach ($node->pairs() as $pair) {
                $this->validate($pair->key, $context, $location, true);
                /** @var YamlScalar $key */
                $key = $context->resolve($pair->key);
                $this->validate($pair->value, $context, $location->child($context->nativeKey($key)));
            }
        } elseif ($node instanceof Sequence) {
            foreach ($node as $index => $child) {
                $this->validate($child, $context, $location->child($index));
            }
        }
    }

    /**
     * Report a policy failure at the original occurrence rather than an alias target.
     */
    private function reject(string $message, Node $node, Document $document, SourcePointer $location): never
    {
        $position = $node->range === null ? null : $document->positionAt($node->range[0]);

        throw new InvalidOpenApiException($message, $location, $position?->line, $position?->column);
    }
}
