<?php

declare(strict_types=1);

namespace Hypervel\Permission\Support;

use Hypervel\Database\Eloquent\Model;

/**
 * The cached roles or permissions of a catalog, hydrated as lookups ask for them.
 *
 * @internal
 */
final class PermissionCatalogModels
{
    /**
     * The model each hydrated model is cloned from, set once the indexes are built.
     */
    public ?Model $prototype = null;

    /**
     * The position of each model by primary key.
     *
     * @var array<array-key, int>
     */
    public array $byKey = [];

    /**
     * The position, or positions, of each model by guard and name.
     *
     * @var null|array<array-key, array<array-key, int|list<int>>>
     */
    public ?array $names = null;

    public bool $keyLookups = false;

    /**
     * The models hydrated so far, by position.
     *
     * @var array<int, Model>
     */
    public array $models = [];

    /**
     * Whether the hydrated models hold every position, in order.
     */
    public bool $complete = false;

    /**
     * Create the models of one side of a catalog.
     *
     * @param array<int, array<string, mixed>> $items
     */
    public function __construct(public readonly array $items)
    {
    }
}
