<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\MediaContent;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\Support\Str;

use function array_keys;
use function array_map;
use function str_contains;
use function strcmp;

class RequestMediaSelector
{
    /** @var array<array-key, true> */
    private array $matched = [];

    /** @var array<array-key, true> */
    private array $available = [];

    /**
     * Track request-media policies within one generation run.
     *
     * @param array<array-key, non-empty-list<MediaType>> $rules
     */
    public function __construct(
        private readonly string $definition,
        private readonly array $rules,
        private readonly MediaSelector $media,
    ) {
    }

    /**
     * Prefer an exact operation rule over applicable operation-ID patterns.
     *
     * @param list<MediaContent> $content
     */
    public function select(OperationMetadata $operation, array $content): ?MediaType
    {
        $identifier = $operation->id();
        $this->available[$identifier] = true;
        $exact = null;
        $patterns = [];

        foreach ($this->rules as $selector => $preferences) {
            $selector = (string) $selector;

            if (! Str::is($selector, $identifier)) {
                continue;
            }

            $isExact = ! str_contains($selector, '*');
            $selected = $this->media->select($content, $preferences);

            if ($selected === null) {
                if ($isExact) {
                    throw new InvalidDefinitionException("Request media for [{$identifier}] in [{$this->definition}] has no applicable body or covering media candidate at [{$operation->rawSource->node->location}].");
                }

                continue;
            }

            $this->matched[$selector] = true;

            if ($isExact) {
                $exact = $selected;
            } else {
                $patterns[$selector] = $selected;
            }
        }

        if ($exact !== null) {
            return $exact;
        }

        $selected = null;
        $selectedBy = null;

        foreach ($patterns as $selector => $candidate) {
            if ($selected !== null && $selected->key() !== $candidate->key()) {
                throw new InvalidDefinitionException("Request-media patterns [{$selectedBy}] and [{$selector}] in [{$this->definition}] select different media for [{$identifier}] at [{$operation->rawSource->node->location}]. Add an exact operation override.");
            }

            if ($selected === null || strcmp($candidate->value, $selected->value) < 0) {
                $selected = $candidate;
                $selectedBy = $selector;
            }
        }

        return $selected;
    }

    /**
     * Reject policies that have no eligible selected operation and body.
     */
    public function validate(): void
    {
        foreach ($this->rules as $selector => $preferences) {
            if (isset($this->matched[$selector])) {
                continue;
            }

            throw InvalidDefinitionException::withSuggestions(
                "Request-media selector [{$selector}] in [{$this->definition}] matches no eligible operation body.",
                (string) $selector,
                array_map(strval(...), array_keys($this->available)),
            );
        }
    }
}
