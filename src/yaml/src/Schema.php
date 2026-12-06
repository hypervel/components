<?php

declare(strict_types=1);

namespace Hypervel\Yaml;

use Closure;
use Hypervel\Yaml\Schema\Tags\BinaryTag;
use Hypervel\Yaml\Schema\Tags\BooleanTag;
use Hypervel\Yaml\Schema\Tags\CollectionTag;
use Hypervel\Yaml\Schema\Tags\FloatTag;
use Hypervel\Yaml\Schema\Tags\IntegerTag;
use Hypervel\Yaml\Schema\Tags\Json\BooleanTag as JsonBooleanTag;
use Hypervel\Yaml\Schema\Tags\Json\FloatTag as JsonFloatTag;
use Hypervel\Yaml\Schema\Tags\Json\IntegerTag as JsonIntegerTag;
use Hypervel\Yaml\Schema\Tags\Json\NullTag as JsonNullTag;
use Hypervel\Yaml\Schema\Tags\MappingTag;
use Hypervel\Yaml\Schema\Tags\MergeTag;
use Hypervel\Yaml\Schema\Tags\NullTag;
use Hypervel\Yaml\Schema\Tags\OrderedMapTag;
use Hypervel\Yaml\Schema\Tags\PairsTag;
use Hypervel\Yaml\Schema\Tags\ScalarTag;
use Hypervel\Yaml\Schema\Tags\SequenceTag;
use Hypervel\Yaml\Schema\Tags\SetTag;
use Hypervel\Yaml\Schema\Tags\StringTag;
use Hypervel\Yaml\Schema\Tags\TimestampTag;
use Hypervel\Yaml\Schema\Tags\Yaml11\BooleanTag as Yaml11BooleanTag;
use Hypervel\Yaml\Schema\Tags\Yaml11\FloatTag as Yaml11FloatTag;
use Hypervel\Yaml\Schema\Tags\Yaml11\IntegerTag as Yaml11IntegerTag;
use InvalidArgumentException;

use function array_merge;
use function array_values;
use function spl_object_id;
use function sprintf;
use function str_starts_with;
use function substr;

class Schema
{
    /** @var list<CollectionTag|ScalarTag> */
    public readonly array $tags;

    /** @var array<string, list<CollectionTag|ScalarTag>> */
    private readonly array $byName;

    /** @var array<int, ScalarTag> */
    private readonly array $valueTags;

    /** @var array<int, ScalarTag> */
    private readonly array $keyTags;

    /** @var list<CollectionTag|ScalarTag> */
    private readonly array $creationTags;

    private readonly ScalarTag $stringTag;

    /**
     * Prepare ordered tag lookups once for a shared schema.
     *
     * @param list<CollectionTag|ScalarTag> $tags
     */
    protected function __construct(
        array $tags,
        public readonly ?self $compatibility = null,
        public readonly bool $mergeKeys = false,
        public readonly bool $knownTags = false,
        public readonly bool $strictScalars = false,
    ) {
        $byName = $valueTags = $keyTags = $creationTags = [];
        $stringTag = null;
        $hasMerge = false;

        foreach ($tags as $tag) {
            if (! $tag instanceof ScalarTag && ! $tag instanceof CollectionTag) {
                throw new InvalidArgumentException('Schema tags must be scalar or collection tag definitions.');
            }

            $hasMerge = $hasMerge || $tag->name() === 'tag:yaml.org,2002:merge';
        }

        if ($mergeKeys && ! $hasMerge) {
            $tags[] = new MergeTag;
        }

        foreach ($tags as $tag) {
            $byName[$tag->name()][] = $tag;

            if ($tag instanceof ScalarTag) {
                if ($tag->name() === 'tag:yaml.org,2002:str') {
                    $stringTag ??= $tag;
                }

                if ($tag->name() !== 'tag:yaml.org,2002:merge' || $mergeKeys) {
                    if ($tag->isImplicit()) {
                        $valueTags[spl_object_id($tag)] = $tag;
                    }

                    if ($tag->isImplicit(atKey: true)) {
                        $keyTags[spl_object_id($tag)] = $tag;
                    }
                }
            }

            if (! $tag instanceof ScalarTag || $tag->format() === null) {
                $creationTags[] = $tag;
            }
        }

        if ($knownTags) {
            foreach ([new BinaryTag, new TimestampTag, new MergeTag, new SetTag, new OrderedMapTag, new PairsTag] as $tag) {
                if (! isset($byName[$tag->name()])) {
                    $byName[$tag->name()] = [$tag];
                    $creationTags[] = $tag;
                }
            }
        }

        $this->tags = array_values($tags);
        $this->byName = $byName;
        $this->valueTags = $valueTags;
        $this->keyTags = $keyTags;
        $this->creationTags = $creationTags;
        $this->stringTag = $stringTag ?? new StringTag;
    }

    /**
     * Create the default YAML 1.2 core schema.
     */
    public static function core(): static
    {
        return new static([
            new MappingTag, new SequenceTag, new StringTag, new NullTag, new BooleanTag,
            new IntegerTag('OCT'), new IntegerTag, new IntegerTag('HEX'),
            new FloatTag('EXP'), new FloatTag,
        ], knownTags: true);
    }

    /**
     * Require plain scalars to follow YAML's JSON schema without restricting YAML syntax.
     */
    public static function json(): static
    {
        return new static([
            new MappingTag, new SequenceTag, new StringTag, new JsonNullTag,
            new JsonBooleanTag, new JsonIntegerTag, new JsonFloatTag,
        ], strictScalars: true);
    }

    /**
     * Leave untagged scalar values as strings.
     */
    public static function failsafe(): static
    {
        return new static([new MappingTag, new SequenceTag, new StringTag]);
    }

    /**
     * Create the YAML 1.1 schema with its additional scalar and collection types.
     */
    public static function yaml11(): static
    {
        return new static([
            new MappingTag, new SequenceTag, new StringTag, new NullTag, new Yaml11BooleanTag,
            new Yaml11IntegerTag('BIN'), new Yaml11IntegerTag('OCT'), new Yaml11IntegerTag,
            new Yaml11IntegerTag('HEX'), new Yaml11FloatTag('EXP'), new Yaml11FloatTag,
            new BinaryTag, new MergeTag, new OrderedMapTag, new PairsTag, new SetTag,
            new Yaml11IntegerTag('TIME'), new Yaml11FloatTag('TIME'), new TimestampTag,
        ], mergeKeys: true);
    }

    /**
     * Create a schema from an explicitly ordered set of tag definitions.
     *
     * @param list<CollectionTag|ScalarTag> $tags
     */
    public static function custom(array $tags): static
    {
        return new static($tags);
    }

    /**
     * Extend the tag list, or replace and reorder it through a callback.
     *
     * @param Closure(list<CollectionTag|ScalarTag>): list<CollectionTag|ScalarTag>|list<CollectionTag|ScalarTag> $tags
     */
    public function withTags(array|Closure $tags): static
    {
        return new static(
            $tags instanceof Closure ? $tags($this->tags) : array_merge($this->tags, $tags),
            $this->compatibility,
            $this->mergeKeys,
            $this->knownTags,
            $this->strictScalars,
        );
    }

    /**
     * Select a second schema for ambiguity warnings and compatible string emission.
     */
    public function withCompatibility(?self $schema): static
    {
        return new static($this->tags, $schema, $this->mergeKeys, $this->knownTags, $this->strictScalars);
    }

    /**
     * Enable or disable implicit merge-key recognition without mutating shared tags.
     */
    public function withMergeKeys(bool $enabled = true): static
    {
        return new static($this->tags, $this->compatibility, $enabled, $this->knownTags, $this->strictScalars);
    }

    /**
     * Enable or disable explicit resolution of additional standard YAML tags.
     */
    public function withKnownTags(bool $enabled = true): static
    {
        return new static($this->tags, $this->compatibility, $this->mergeKeys, $enabled, $this->strictScalars);
    }

    /**
     * Return the fallback definition for decoded string scalars.
     */
    public function string(): ScalarTag
    {
        return $this->stringTag;
    }

    /**
     * Find an implicit scalar definition in schema order.
     */
    public function matchScalar(string $value, bool $atKey = false): ?ScalarTag
    {
        foreach ($atKey ? $this->keyTags : $this->valueTags as $tag) {
            if ($tag->matches($value)) {
                return $tag;
            }
        }

        return null;
    }

    /**
     * Determine whether this schema resolves a definition without an explicit tag.
     */
    public function isImplicit(ScalarTag $tag, bool $atKey = false): bool
    {
        return $tag === $this->stringTag
            || isset(($atKey ? $this->keyTags : $this->valueTags)[spl_object_id($tag)]);
    }

    /**
     * Find a definition that identifies a native value without selecting a presentation variant.
     */
    public function identify(mixed $value): ScalarTag|CollectionTag|null
    {
        foreach ($this->creationTags as $tag) {
            if ($tag->identifies($value)) {
                return $tag;
            }
        }

        return null;
    }

    /**
     * Return all definitions for an explicit decoded tag name or standard shorthand.
     *
     * @return list<CollectionTag|ScalarTag>
     */
    public function definitions(string $name): array
    {
        if ($name === '!' || $name === '!!str' || $name === 'tag:yaml.org,2002:str') {
            return [$this->stringTag];
        }

        if (str_starts_with($name, '!!')) {
            $name = 'tag:yaml.org,2002:' . substr($name, 2);
        }

        return $this->byName[$name] ?? [];
    }

    /**
     * Select a collection definition for low-level node construction.
     */
    public function collection(string $name): CollectionTag
    {
        foreach ($this->definitions($name) as $tag) {
            if ($tag instanceof CollectionTag) {
                return $tag;
            }
        }

        throw new InvalidArgumentException(sprintf('Collection tag "%s" is not available in this schema.', $name));
    }

    /**
     * Select an exact scalar tag and presentation for programmatic use.
     */
    public function scalar(string $name, ?string $format = null): ScalarTag
    {
        foreach ($this->definitions($name) as $tag) {
            if ($tag instanceof ScalarTag && $tag->format() === $format) {
                return $tag;
            }
        }

        throw new InvalidArgumentException(sprintf('Scalar tag "%s" with format "%s" is not available in this schema.', $name, $format ?? 'default'));
    }
}
