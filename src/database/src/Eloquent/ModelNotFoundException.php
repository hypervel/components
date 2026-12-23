<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Hypervel\Contracts\Routing\UrlRoutable;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\RecordsNotFoundException;
use Hypervel\Support\Arr;
use Stringable;
use UnitEnum;

use function array_map;
use function Hypervel\Support\enum_value;
use function implode;

/**
 * @template TModel of UrlRoutable
 */
class ModelNotFoundException extends RecordsNotFoundException
{
    /**
     * Name of the missing model or route binding.
     *
     * @var class-string<TModel>
     */
    protected string $model;

    /**
     * The affected model IDs.
     *
     * @var array<array-key, int|string>
     */
    protected array $ids = [];

    /**
     * Set the missing model or route binding and its identifiers.
     *
     * @param class-string<TModel> $model
     * @param null|array<array-key, int|string|Stringable|UnitEnum>|int|string|Stringable|UnitEnum $ids
     * @return $this
     */
    public function setModel(string $model, array|int|string|Stringable|UnitEnum|null $ids = []): static
    {
        $this->model = $model;
        $this->ids = array_map(static fn ($id) => match (true) {
            $id instanceof BinaryParameter => $id->jsonSerialize(),
            $id instanceof Stringable => (string) $id,
            default => enum_value($id),
        }, Arr::wrap($ids));

        $this->message = "No query results for model [{$model}]";

        if ($this->ids !== []) {
            $this->message .= ' ' . implode(', ', $this->ids);
        } else {
            $this->message .= '.';
        }

        return $this;
    }

    /**
     * Get the class of the missing model or route binding.
     *
     * @return class-string<TModel>
     */
    public function getModel(): string
    {
        return $this->model;
    }

    /**
     * Get the missing identifiers.
     *
     * @return array<array-key, int|string>
     */
    public function getIds(): array
    {
        return $this->ids;
    }
}
