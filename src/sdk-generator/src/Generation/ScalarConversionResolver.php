<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;
use Hypervel\SdkGenerator\OpenApi\SchemaTypes;
use Hypervel\Support\CarbonImmutable;

use function array_diff;
use function array_map;
use function array_values;
use function implode;
use function in_array;
use function ksort;
use function serialize;

class ScalarConversionResolver
{
    /**
     * Resolve scalar alternatives after enum names and effective value graphs are known.
     *
     * @param array<string, SchemaNode> $nodes
     * @param array<string, string> $enumClasses
     * @return list<ScalarConversion>
     */
    public function resolve(SchemaNode $root, array $nodes, array $enumClasses): array
    {
        $conversions = [];
        $native = [];
        $nativeSource = null;

        foreach ($root->leaves($nodes) as $key => $node) {
            $kinds = $node->types;

            if ($node->external === null && $kinds !== null) {
                $kinds = array_values(array_diff($kinds, ['object', 'array']));

                if ($kinds === []) {
                    continue;
                }
            }

            $format = null;

            if ($kinds !== null && in_array('null', $kinds, true)) {
                $native = SchemaTypes::union($native, ['null']);
                $nativeSource ??= $node;
                $kinds = array_values(array_diff($kinds, ['null']));

                if ($kinds === []) {
                    continue;
                }
            }

            if ($node->external !== null) {
                $kind = ScalarConversionKind::External;
                $mapping = $node->external;
                $method = $root->composition->use->direction === SchemaDirection::Input ? $mapping->serializer : $mapping->hydrator;
                $identity = serialize(['external', $mapping->class, $method->class, $method->name]);
                $type = new PhpType($mapping->class);
            } elseif ($node->enum?->backingType !== null) {
                $kind = ScalarConversionKind::Enum;
                $class = $enumClasses[$key];
                $identity = serialize(['enum', $class, $node->enum->mode->name]);
                $type = new PhpType($class);

                if ($node->enum->mode === EnumMode::Open) {
                    $type = PhpType::union($type, new PhpType($node->enum->backingType));
                }
            } elseif ($kinds !== null && ($format = $this->format($node, $kinds)) !== null) {
                $kind = ScalarConversionKind::Date;
                $otherKinds = array_values(array_diff($kinds, ['string']));

                if ($otherKinds !== []) {
                    $native = SchemaTypes::union($native, $otherKinds);
                    $nativeSource ??= $node;
                }

                $kinds = ['string'];
                $identity = 'date:' . $format;
                $type = new PhpType(CarbonImmutable::class);
            } else {
                $native = SchemaTypes::union($native, $kinds);
                $nativeSource ??= $node;

                continue;
            }

            if (isset($conversions[$identity])) {
                $kinds = SchemaTypes::union($conversions[$identity]->kinds, $kinds);
                $node = $conversions[$identity]->node;
            }

            $conversions[$identity] = new ScalarConversion($node, $kind, $kinds, $type, $format);
        }

        if ($nativeSource !== null) {
            $nativeTypes = array_map(static fn (string $kind): string => match ($kind) {
                'boolean' => 'bool',
                'integer' => 'int',
                'number' => 'float',
                default => $kind,
            }, $native ?? ['mixed']);
            $conversions['native'] = new ScalarConversion($nativeSource, ScalarConversionKind::Native, $native, new PhpType(implode('|', $nativeTypes)));
        }

        ksort($conversions, SORT_STRING);

        if ($root->composition->use->direction === SchemaDirection::Output) {
            $owners = [];

            foreach ($conversions as $conversion) {
                $kinds = $conversion->kinds ?? ['null', 'boolean', 'integer', 'number', 'string', 'object', 'array'];

                if (in_array('number', $kinds, true) && ! in_array('integer', $kinds, true)) {
                    $kinds[] = 'integer';
                }

                foreach ($kinds as $kind) {
                    if (isset($owners[$kind])) {
                        $left = $owners[$kind]->composition->use->source->node->location;
                        $right = $conversion->node->composition->use->source->node->location;
                        $location = $root->composition->use->source->node->location;

                        throw new GenerationException("Different response converters overlap on [{$kind}] at [{$left}] and [{$right}] in union [{$location}]. Configure an exact type mapping on the enclosing schema.");
                    }

                    $owners[$kind] = $conversion->node;
                }
            }
        }

        return array_values($conversions);
    }

    /**
     * Resolve supported date conversion without treating other format annotations as casts.
     *
     * @param list<string> $kinds
     * @return null|'date'|'date-time'
     */
    private function format(SchemaNode $node, array $kinds): ?string
    {
        if ($node->external !== null || $node->enum !== null || ! in_array('string', $kinds, true)) {
            return null;
        }

        $format = null;

        foreach ($node->composition->branches as $branch) {
            if (! in_array($branch->format, ['date', 'date-time'], true)) {
                continue;
            }

            if ($format !== null && $format !== $branch->format) {
                throw new GenerationException("Conflicting date formats at [{$node->composition->use->source->node->location}]. Configure an exact type mapping on the enclosing schema.");
            }

            $format = $branch->format;
        }

        return $format;
    }
}
