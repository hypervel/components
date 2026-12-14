<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst\Concerns;

use Closure;
use Hypervel\Yaml\Cst\Collection;
use Hypervel\Yaml\Cst\CollectionItem;
use Hypervel\Yaml\Cst\Document;
use Hypervel\Yaml\Cst\FlowCollection;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Enums\VisitAction;
use InvalidArgumentException;

use function array_pop;
use function array_splice;
use function count;
use function is_int;

trait InteractsWithItems
{
    /**
     * Visit each item in depth-first order, allowing edits and traversal controls.
     *
     * @param Closure(CollectionItem|Document, list<array{'key'|'value', int}>): (null|Closure|int|VisitAction) $visitor
     */
    public function visit(Closure $visitor): static
    {
        $path = [];
        $this->visitItem($visitor, $this, $path);

        return $this;
    }

    /**
     * Find an item relative to this document or item.
     *
     * @param list<array{'key'|'value', int}> $path
     */
    public function itemAtPath(array $path): Document|CollectionItem|null
    {
        $item = $this;

        foreach ($path as [$field, $index]) {
            $token = match ($field) {
                'key' => $item instanceof CollectionItem ? $item->key : null,
                'value' => $item->value,
            };

            if (! $token instanceof Collection) {
                return null;
            }

            $item = $token->items[$index] ?? null;

            if ($item === null) {
                return null;
            }
        }

        return $item;
    }

    /**
     * Find the collection owning the item at a root-relative path.
     *
     * @param list<array{'key'|'value', int}> $path
     */
    public function parentCollection(array $path): Collection
    {
        $last = array_pop($path);

        if ($last === null) {
            throw new InvalidArgumentException('The root has no parent collection.');
        }

        $parent = $this->itemAtPath($path);
        $field = $last[0];

        $collection = match ($field) {
            'key' => $parent instanceof CollectionItem ? $parent->key : null,
            'value' => $parent?->value,
        };

        if (! $collection instanceof Collection) {
            throw new InvalidArgumentException('The parent collection was not found.');
        }

        return $collection;
    }

    /**
     * Visit an item and apply each callback stage before advancing its children.
     *
     * @param Closure(CollectionItem|Document, list<array{'key'|'value', int}>): (null|Closure|int|VisitAction) $visitor
     * @param list<array{'key'|'value', int}> $path
     */
    private function visitItem(Closure $visitor, Document|CollectionItem $item, array &$path): Closure|VisitAction|int|null
    {
        $control = $visitor($item, $path);

        if ($control instanceof VisitAction) {
            return $control;
        }

        foreach (['key', 'value'] as $field) {
            $token = $field === 'key'
                ? ($item instanceof CollectionItem ? $item->key : null)
                : $item->value;

            if ($token instanceof Collection) {
                for ($index = 0; $index < count($token->items); ++$index) {
                    $path[] = [$field, $index];
                    $next = $this->visitItem($visitor, $token->items[$index], $path);
                    array_pop($path);

                    if (is_int($next)) {
                        $index = $next - 1;
                    } elseif ($next === VisitAction::Stop) {
                        return $next;
                    } elseif ($next === VisitAction::Remove) {
                        array_splice($token->items, $index, 1);

                        if ($index === 0 && $token instanceof FlowCollection && isset($token->items[0])) {
                            foreach ($token->items[0]->start as $offset => $property) {
                                if ($property->type === TokenType::Comma) {
                                    array_splice($token->items[0]->start, $offset, 1);
                                    break;
                                }
                            }
                        }

                        --$index;
                    }
                }
            }

            if ($field === 'key' && $token !== null && $control instanceof Closure) {
                $control = $control($item, $path);

                if ($control instanceof VisitAction) {
                    return $control;
                }
            }
        }

        return $control instanceof Closure ? $control($item, $path) : $control;
    }
}
