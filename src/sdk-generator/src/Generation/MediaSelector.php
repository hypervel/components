<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\MediaContent;
use Hypervel\SdkGenerator\OpenApi\Model\MediaSelection;

use function array_any;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function implode;
use function ksort;
use function sort;
use function str_ends_with;
use function usort;

class MediaSelector
{
    /**
     * Select a concrete representation without interpreting its schema.
     *
     * @param list<MediaContent> $content
     * @param list<MediaType> $preferences
     */
    public function select(array $content, array $preferences = []): ?MediaType
    {
        $concrete = [];

        foreach ($content as $candidate) {
            if (! $candidate->type->isRange()) {
                $concrete[] = $candidate->type;
            }
        }

        usort($concrete, fn (MediaType $left, MediaType $right): int => $this->priority($left) <=> $this->priority($right));

        if ($preferences === []) {
            return $concrete[0] ?? null;
        }

        foreach ($preferences as $preference) {
            if ($preference->isRange()) {
                foreach ($concrete as $candidate) {
                    if ($preference->matches($candidate)) {
                        return $candidate;
                    }
                }
            } else {
                foreach ($content as $candidate) {
                    if ($candidate->type->matches($preference)) {
                        return $preference;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Find the highest-ranked declarations matching one concrete choice.
     *
     * @param list<MediaContent> $content
     * @return list<MediaContent>
     */
    public function matching(array $content, MediaType $actual): array
    {
        $result = [];
        $priority = null;

        foreach ($content as $candidate) {
            if (! $candidate->type->matches($actual)) {
                continue;
            }

            $candidatePriority = $candidate->type->priority();

            if ($priority === null || $candidatePriority > $priority) {
                $priority = $candidatePriority;
                $result = [$candidate];
            } elseif ($candidatePriority === $priority) {
                $result[] = $candidate;
            }
        }

        return $result;
    }

    /**
     * Resolve one concrete choice without loading any candidate schema.
     *
     * @param list<MediaContent> $content
     * @return MediaSelection&object{content: MediaContent}
     */
    public function resolve(array $content, MediaType $type): MediaSelection
    {
        $matches = $this->matching($content, $type);

        if ($matches === []) {
            throw new InvalidDefinitionException("Media choice [{$type->value}] matches no declared representation; select a concrete covering media type.");
        }

        if (count($matches) !== 1) {
            $locations = array_map(static fn (MediaContent $candidate): string => (string) $candidate->rawSource->node->location, $matches);
            sort($locations, SORT_STRING);

            throw new InvalidDefinitionException('Media choice [' . $type->value . '] matches equally ranked declarations at [' . implode('], [', $locations) . ']; choose a disambiguating media preference or correct the source with a patch.');
        }

        return $this->selection($matches[0], $type, $content);
    }

    /**
     * Retain a raw stream's declared media bounds without choosing a codec.
     *
     * @param list<MediaContent> $content
     * @return MediaSelection&object{content: MediaContent}
     */
    public function raw(MediaContent $selected, array $content, ?MediaType $bound = null): MediaSelection
    {
        return $this->selection($selected, $bound ?? $selected->type, $content);
    }

    /**
     * Choose a stable declared range when a raw response needs no concrete codec.
     *
     * @param list<MediaContent> $content
     * @param list<MediaType> $preferences
     * @return null|(MediaSelection&object{content: MediaContent})
     */
    public function resolveRaw(array $content, array $preferences = []): ?MediaSelection
    {
        $ranges = array_values(array_filter($content, static fn (MediaContent $candidate): bool => $candidate->type->isRange()));
        usort($ranges, static fn (MediaContent $left, MediaContent $right): int => [-$left->type->priority()[0], count($left->type->parameters), $left->type->key()]
            <=> [-$right->type->priority()[0], count($right->type->parameters), $right->type->key()]);

        if ($preferences === []) {
            return $ranges === [] ? null : $this->raw($ranges[0], $content);
        }

        foreach ($preferences as $preference) {
            if (! $preference->isRange()) {
                continue;
            }

            $best = null;
            $bestRank = null;

            foreach ($ranges as $candidate) {
                $intersection = $candidate->type->intersection($preference);

                if ($intersection === null) {
                    continue;
                }

                $rank = [$candidate->type->covers($preference), ...$candidate->type->priority()];

                if ($bestRank !== null && $rank <= $bestRank) {
                    continue;
                }

                $selection = $this->raw($candidate, $content, $preference);

                if (! array_any($selection->excluded, static fn (MediaType $excluded): bool => $excluded->covers($intersection))) {
                    $best = $selection;
                    $bestRank = $rank;
                }
            }

            if ($best !== null) {
                return $best;
            }
        }

        return null;
    }

    /**
     * Keep only declarations that could outrank or tie the selected representation.
     *
     * @param list<MediaContent> $content
     * @return MediaSelection&object{content: MediaContent}
     */
    private function selection(MediaContent $selected, MediaType $type, array $content): MediaSelection
    {
        $excluded = [];
        $key = $selected->type->key();
        $priority = $selected->type->priority();

        foreach ($content as $candidate) {
            if ($candidate->type->key() !== $key
                && $candidate->type->priority() >= $priority
                && $candidate->type->overlaps($type)
                && $candidate->type->overlaps($selected->type)) {
                $excluded[$candidate->type->key()] = $candidate->type;
            }
        }

        ksort($excluded, SORT_STRING);

        // @phpstan-ignore return.type (the selection is created with its content)
        return new MediaSelection($selected, $type, array_values($excluded));
    }

    /**
     * Prefer supported codecs and stable, unparameterized spellings of each type.
     *
     * @return array{int, string, int, string, string}
     */
    private function priority(MediaType $type): array
    {
        $name = $type->type . '/' . $type->subtype;
        $codec = match (true) {
            $type->subtype === 'json', str_ends_with($type->subtype, '+json') => 0,
            $name === 'application/x-www-form-urlencoded' => 1,
            $type->type === 'multipart' => 2,
            $type->subtype === 'xml', str_ends_with($type->subtype, '+xml') => 3,
            $type->type === 'text' => 4,
            default => 5,
        };

        return [$codec, $name, count($type->parameters), $type->key(), $type->value];
    }
}
