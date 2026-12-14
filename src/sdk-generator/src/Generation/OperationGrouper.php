<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\GroupingConfiguration;
use Hypervel\SdkGenerator\Definition\ResourcePath;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;

use function array_key_exists;
use function array_map;
use function array_unique;
use function array_unshift;
use function array_values;
use function explode;
use function in_array;
use function ksort;
use function str_contains;

class OperationGrouper
{
    /**
     * Assign selected operations to ordered resource paths, with the primary first.
     *
     * @param list<OperationMetadata> $operations
     * @return array<string, non-empty-list<ResourcePath>>
     */
    public function group(array $operations, GroupingConfiguration $configuration): array
    {
        $this->validate($operations, $configuration);
        $groups = [];

        foreach ($operations as $operation) {
            $path = $configuration->resolver === null ? null : ($configuration->resolver)($operation);

            if ($path !== null) {
                $groups[$operation->key()] = [$path];

                continue;
            }

            $tags = $operation->tags;

            if (isset($configuration->primaryTags[$operation->id()])) {
                array_unshift($tags, $configuration->primaryTags[$operation->id()]);
            }

            if ($tags !== []) {
                $tags = $configuration->allTags ? array_values(array_unique($tags)) : [$tags[0]];
                $groups[$operation->key()] = array_map(ResourcePath::make(...), $tags);

                continue;
            }

            $resource = 'Root';

            foreach (explode('/', $operation->path) as $segment) {
                if ($segment !== '' && ! str_contains($segment, '{') && ! str_contains($segment, '}')) {
                    $resource = $segment;

                    break;
                }
            }

            $groups[$operation->key()] = [ResourcePath::make($resource)];
        }

        ksort($groups, SORT_STRING);

        return $groups;
    }

    /**
     * Check primary-tag overrides against every selected occurrence they address.
     *
     * @param list<OperationMetadata> $operations
     */
    private function validate(array $operations, GroupingConfiguration $configuration): void
    {
        $matched = [];
        $available = [];

        foreach ($operations as $operation) {
            $identifier = $operation->id();
            $available[] = $identifier;

            if (! array_key_exists($identifier, $configuration->primaryTags)) {
                continue;
            }

            $tag = $configuration->primaryTags[$identifier];

            if (! in_array($tag, $operation->tags, true)) {
                throw InvalidDefinitionException::withSuggestions(
                    "Primary tag [{$tag}] for [{$identifier}] in [{$configuration->definition}] is not declared at [{$operation->rawSource->node->location}].",
                    $tag,
                    $operation->tags,
                );
            }

            $matched[$identifier] = true;
        }

        foreach ($configuration->primaryTags as $identifier => $tag) {
            if (! isset($matched[$identifier])) {
                throw InvalidDefinitionException::withSuggestions(
                    "Primary-tag operation [{$identifier}] in [{$configuration->definition}] matches no selected operation.",
                    (string) $identifier,
                    $available,
                );
            }
        }
    }
}
