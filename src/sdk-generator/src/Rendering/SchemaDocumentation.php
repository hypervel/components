<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Rendering;

use Hypervel\SdkGenerator\OpenApi\Model\PresenceGroup;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function array_keys;
use function array_map;
use function array_pop;
use function array_unique;
use function implode;
use function json_encode;
use function preg_match;
use function sort;

readonly class SchemaDocumentation
{
    /**
     * Retain only the annotations emitted at one declaration or value occurrence.
     */
    public function __construct(
        public ?string $description = null,
        public bool $deprecated = false,
        public ?string $presence = null,
    ) {
    }

    /**
     * Read class documentation from the normalized schema that owns its name.
     */
    public static function declaration(SchemaNode $node, SourceTarget $primary): self
    {
        if (self::isInlineEnum($node, $primary)) {
            return new self;
        }

        foreach ($node->composition->branches as $branch) {
            if ($branch->rawSource->address->key() === $primary->address->key()) {
                return new self(Description::normalize($branch->description), $branch->deprecated, self::presence($node->composition->presenceGroups));
            }
        }

        return new self(presence: self::presence($node->composition->presenceGroups));
    }

    /**
     * Keep local annotations without repeating a referenced class's documentation.
     */
    public static function occurrence(SchemaNode $node, SourceTarget $primary, bool $hasDeclaration): self
    {
        $hasDeclaration = $hasDeclaration && ! self::isInlineEnum($node, $primary);
        $sources = [];
        $branches = [];

        foreach ($node->composition->branches as $branch) {
            $branches[$branch->rawSource->address->key()] = $branch;
        }

        $pending = [$node->composition->use->source, ...$node->composition->use->constraints];

        while ($source = array_pop($pending)) {
            $key = $source->address->key();

            if (isset($sources[$key])) {
                continue;
            }

            $sources[$key] = true;

            foreach (($branches[$key] ?? null)?->conjunctionMembers() ?? [] as $member) {
                $pending[] = $member;
            }
        }

        if ($hasDeclaration) {
            unset($sources[$primary->address->key()]);
        }

        $description = null;
        $inheritedDescription = null;
        $deprecated = false;

        foreach ($node->composition->branches as $branch) {
            if (isset($sources[$branch->rawSource->address->key()])) {
                $description ??= Description::normalize($branch->description);
                $deprecated = $deprecated || $branch->deprecated;
            } elseif (! $hasDeclaration) {
                $inheritedDescription ??= Description::normalize($branch->description);
                $deprecated = $deprecated || $branch->deprecated;
            }
        }

        return new self(
            $description ?? $inheritedDescription,
            $deprecated,
            $hasDeclaration ? null : self::presence($node->composition->presenceGroups),
        );
    }

    /**
     * Keep inline enum field annotations off a declaration shared by other fields.
     */
    private static function isInlineEnum(SchemaNode $node, SourceTarget $primary): bool
    {
        return $node->enum?->backingType !== null
            && ! preg_match('#^/(?:components/schemas|definitions)/[^/]+$#', $primary->address->pointer);
    }

    /**
     * Describe conditional presence without adding runtime validation or changing wire names.
     *
     * @param list<PresenceGroup> $groups
     */
    public static function presence(array $groups): ?string
    {
        $descriptions = [];

        foreach ($groups as $group) {
            $alternatives = [];

            foreach ($group->alternatives as $required) {
                $alternatives[] = json_encode(array_map(strval(...), array_keys($required)), JSON_THROW_ON_ERROR | JSON_HEX_TAG);
            }

            sort($alternatives, SORT_STRING);
            $quantifier = $group->kind === 'anyOf' ? 'at least one' : 'exactly one';
            $descriptions[] = 'The source requires ' . $quantifier . ' of these field groups: ' . implode(' or ', $alternatives) . '.';
        }

        sort($descriptions, SORT_STRING);

        return Description::normalize(implode(' ', array_unique($descriptions)));
    }
}
