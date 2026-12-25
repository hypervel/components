<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\EnumShape;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaComposition;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaTypes;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\Yaml\BigInteger;

use function array_all;
use function array_any;
use function array_filter;
use function array_intersect_key;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function ksort;
use function reset;
use function sort;
use function strtolower;

class EnumResolver
{
    /**
     * Resolve enum policies within the source's existing reference context.
     */
    public function __construct(
        private readonly TypeSelector $policies,
        private readonly ReferenceResolver $references,
    ) {
    }

    /**
     * Reduce retained scalar enums without restoring constraints replaced by type mappings.
     */
    public function resolve(SchemaComposition $composition): ?EnumShape
    {
        $sets = [];
        $defaultMode = EnumMode::Scalar;

        foreach ($composition->branches as $branch) {
            if ($branch->enum !== null) {
                $sets[] = $branch->enum;
                $defaultMode = $this->policies->defaultEnumMode();
            }

            if ($branch->constant !== null && ! in_array($branch->constant->kind, [SourceKind::Object, SourceKind::Array], true)) {
                $sets[] = [$branch->constant];
            }
        }

        $closed = $sets !== [];

        if (! $closed) {
            foreach ($composition->branches as $branch) {
                $extension = $branch->extensibleEnum;

                if ($extension === null) {
                    continue;
                }

                if ($extension->kind !== SourceKind::Array || $extension->value === []
                    || ! array_all($extension->items(), static fn (SourceNode $value): bool => $value->kind === SourceKind::String)) {
                    throw new InvalidOpenApiException('An x-extensible-enum must be a non-empty list of strings.', $extension->location);
                }

                if ($composition->types !== null && ! in_array('string', $composition->types, true)) {
                    throw new InvalidOpenApiException('An x-extensible-enum requires a string-compatible schema.', $extension->location);
                }

                $sets[] = $extension->items();
            }
        }

        if ($sets === []) {
            return null;
        }

        $values = null;

        foreach ($sets as $set) {
            $members = [];

            foreach ($set as $value) {
                if (! LiteralValue::accepts($composition->types, $value)) {
                    continue;
                }

                if (is_array($value->value)) {
                    throw new InvalidOpenApiException('Container-valued enums require an exact type mapping.', $value->location);
                }

                $members[LiteralValue::key($value->value)] ??= $value;
            }

            $values = $values === null ? $members : ($closed ? array_intersect_key($values, $members) : $values + $members);
        }

        $nullable = $composition->types === null ? isset($values['null']) : in_array('null', $composition->types, true);
        unset($values['null']);

        $mode = $this->mode($composition, $closed ? $defaultMode : EnumMode::Open);
        $types = [];

        foreach ($values as $value) {
            if ($value->value instanceof BigInteger && $mode !== EnumMode::Scalar) {
                throw new InvalidOpenApiException('Backed enums require only strings or representable integers; select EnumMode::Scalar or an exact type mapping.', $value->location);
            }

            $types[] = LiteralValue::isInteger($value->value) ? 'integer' : strtolower($value->kind->name);
        }

        $types = SchemaTypes::normalize($types);
        $backingType = match ($types) {
            ['string'] => 'string',
            ['integer'] => 'int',
            default => null,
        };

        if ($values !== [] && $backingType === null && $mode !== EnumMode::Scalar) {
            throw new InvalidOpenApiException('Backed enums require only strings or representable integers; select EnumMode::Scalar or an exact type mapping.', $composition->use->source->node->location);
        }

        if ($nullable) {
            $types[] = 'null';
        }

        sort($types, SORT_STRING);

        return new EnumShape($mode, $mode === EnumMode::Scalar ? null : $backingType, $types, array_values($values), $closed);
    }

    /**
     * Check null membership before an enum arm inherits its enclosing type.
     */
    public function allowsNull(SchemaComposition $composition, bool $membersAllowNull): bool
    {
        if ($composition->types !== null) {
            return in_array('null', $composition->types, true);
        }

        foreach ($composition->branches as $branch) {
            if (($branch->constant !== null && $branch->constant->kind !== SourceKind::Null)
                || ($branch->enum !== null && ! array_any($branch->enum, static fn (SourceNode $value): bool => $value->kind === SourceKind::Null))) {
                return false;
            }
        }

        return $membersAllowNull;
    }

    /**
     * Merge compatible finite enum arms using their original alternative multiplicity.
     *
     * @param 'anyOf'|'oneOf' $kind
     * @param list<null|EnumShape> $enums
     */
    public function union(string $kind, array $enums, ?EnumShape $enclosing, int $matchingNullArms): ?EnumShape
    {
        // An enclosing Open enum owns conversion; independently open arms retain their own classes.
        $mode = $enclosing?->closed && $enclosing->mode === EnumMode::Open ? EnumMode::Open : EnumMode::Native;
        $backing = null;
        $nullable = false;
        $values = [];
        $counts = [];

        foreach ($enums as $enum) {
            if ($enum === null || ! $enum->closed || $enum->mode !== $mode) {
                return null;
            }

            if ($enum->backingType !== null) {
                if ($backing !== null && $backing !== $enum->backingType) {
                    return null;
                }

                $backing = $enum->backingType;
            }

            $nullable = $nullable || in_array('null', $enum->types, true);
            $members = [];

            foreach ($enum->values as $value) {
                // @phpstan-ignore argument.type (resolve() rejects container values and, outside scalar mode, big integers)
                $key = LiteralValue::key($value->value);
                $members[$key] ??= $value;
            }

            foreach ($members as $key => $value) {
                $values[$key] ??= $value;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        if ($kind === 'oneOf') {
            $values = array_filter($values, static fn (string $key): bool => $counts[$key] === 1, ARRAY_FILTER_USE_KEY);
        }

        ksort($values, SORT_STRING);
        $types = $values === [] ? [] : [$backing === 'int' ? 'integer' : 'string'];

        // An enclosing nullable type can allow null even when the provider lists only non-null enum values.
        if ($nullable && ($kind !== 'oneOf' || $matchingNullArms <= 1)) {
            $types[] = 'null';
        }

        sort($types, SORT_STRING);

        return new EnumShape($mode, $values === [] ? null : $backing, $types, array_values($values));
    }

    /**
     * Prefer the referring root's mode while counting every retained branch policy.
     */
    private function mode(SchemaComposition $composition, EnumMode $default): EnumMode
    {
        $registry = $this->references->registry();
        $mode = $this->policies->enumMode($composition->use->source, $registry);
        $inherited = [];
        $branches = [];
        $modes = [];

        foreach ($composition->branches as $branch) {
            $key = $branch->rawSource->address->key();
            $branches[$key] = $branch;

            if (($candidate = $this->policies->enumMode($branch->rawSource, $registry)) !== null) {
                $modes[$key] = $candidate;
                $inherited[$candidate->name] = $candidate;
            }
        }

        $target = $composition->use->source;
        $seen = [];

        while ($mode === null && isset($branches[$key = $target->address->key()]) && ! isset($seen[$key])) {
            $seen[$key] = true;
            $mode = $modes[$key] ?? null;
            $reference = $branches[$key]->reference;

            if ($mode !== null || $reference === null) {
                break;
            }

            $target = $this->references->resolve($reference, ReferenceKind::Schema);
        }

        if ($mode === null && count($inherited) > 1) {
            throw new InvalidDefinitionException("Conflicting enum modes at [{$composition->use->source->node->location}]; configure enum() or enumAt() for the enclosing schema.");
        }

        return $mode ?? ($inherited === [] ? $default : reset($inherited));
    }
}
