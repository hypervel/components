<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Fixtures\Models;

use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Searchable;

use function str_starts_with;

/**
 * Test model that filters models in makeSearchableUsing().
 */
class FilteringSearchableModel extends Model
{
    use Searchable;

    protected ?string $table = 'searchable_models';

    protected array $guarded = [];

    /**
     * Only index models where title doesn't start with "Draft:".
     *
     * @param Collection<int, static> $models
     * @return Collection<int, static>
     */
    public function makeSearchableUsing(Collection $models): Collection
    {
        return $models->filter(function (self $model): bool {
            return ! str_starts_with($model->title ?? '', 'Draft:');
        })->values();
    }

    /**
     * Get the indexable data array for the model.
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'body' => $this->body,
        ];
    }
}
