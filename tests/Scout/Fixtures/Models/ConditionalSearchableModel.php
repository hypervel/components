<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Fixtures\Models;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Searchable;

use function str_contains;

/**
 * Test model that uses shouldBeSearchable() for conditional indexing.
 */
class ConditionalSearchableModel extends Model
{
    use Searchable;

    protected ?string $table = 'searchable_models';

    protected array $guarded = [];

    /**
     * Only index models where title doesn't contain "hidden".
     */
    public function shouldBeSearchable(): bool
    {
        return ! str_contains($this->title ?? '', 'hidden');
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
