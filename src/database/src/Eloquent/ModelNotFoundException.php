<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Hypervel\Database\RecordsNotFoundException;
use Hypervel\Support\Arr;
use UnitEnum;

use function array_map;
use function Hypervel\Support\enum_value;
use function implode;

/**
 * @template TModel of Model
 */
class ModelNotFoundException extends RecordsNotFoundException
{
    /**
     * Name of the affected Eloquent model.
     *
     * @var class-string<TModel>
     */
    protected string $model;

    /**
     * The affected model IDs.
     *
     * @var array<int, int|string>
     */
    protected array $ids = [];

    /**
     * Set the affected Eloquent model and instance ids.
     *
     * @param class-string<TModel> $model
     * @param null|array<int, int|string|UnitEnum>|int|string|UnitEnum $ids
     * @return $this
     */
    public function setModel(string $model, array|int|string|UnitEnum|null $ids = []): static
    {
        $this->model = $model;
        $this->ids = array_map(enum_value(...), Arr::wrap($ids));

        $this->message = "No query results for model [{$model}]";

        if ($this->ids !== []) {
            $this->message .= ' ' . implode(', ', $this->ids);
        } else {
            $this->message .= '.';
        }

        return $this;
    }

    /**
     * Get the affected Eloquent model.
     *
     * @return class-string<TModel>
     */
    public function getModel(): string
    {
        return $this->model;
    }

    /**
     * Get the affected Eloquent model IDs.
     *
     * @return array<int, int|string>
     */
    public function getIds(): array
    {
        return $this->ids;
    }
}
