<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceNode;

use function array_values;
use function is_array;
use function is_float;
use function ksort;
use function pack;
use function serialize;

class ExtensionMerger
{
    /**
     * Combine metadata only after the contributing schemas qualify for a shared artifact.
     *
     * @param array<string, SourceNode> ...$sources
     * @return array<string, SourceNode>
     */
    public function merge(array ...$sources): array
    {
        $merged = [];

        foreach ($sources as $extensions) {
            foreach ($extensions as $name => $extension) {
                if (! isset($merged[$name])) {
                    $merged[$name] = $extension;

                    continue;
                }

                $previous = $merged[$name];

                if ($previous->kind === SourceKind::Array && $extension->kind === SourceKind::Array) {
                    $values = [];

                    foreach ([$previous, $extension] as $array) {
                        foreach ($array->items() as $value) {
                            $values[$this->identity($value)] ??= $value;
                        }
                    }

                    ksort($values, SORT_STRING);
                    $merged[$name] = $previous->withChildren(array_values($values));
                } elseif (! $previous->equals($extension)) {
                    throw new GenerationException("Extension [{$name}] conflicts at [{$previous->location}] and [{$extension->location}]. Use separate schema names for these artifacts.");
                }
            }
        }

        ksort($merged, SORT_STRING);

        return $merged;
    }

    /**
     * Compare structured array members without making object-key order significant.
     */
    private function identity(SourceNode $node): string
    {
        if (! is_array($node->value)) {
            $value = $node->value;

            // Source equality treats positive and negative floating-point zero alike.
            if (is_float($value)) {
                $value = pack('E', $value === 0.0 ? 0.0 : $value);
            } elseif ($node->kind === SourceKind::Integer) {
                $value = (string) $value;
            }

            return serialize([$node->kind->name, $value]);
        }

        $children = [];

        foreach ($node->value as $key => $child) {
            $children[$key] = $this->identity($child);
        }

        if ($node->kind === SourceKind::Object) {
            ksort($children, SORT_STRING);
        }

        return serialize([$node->kind->name, $children]);
    }
}
