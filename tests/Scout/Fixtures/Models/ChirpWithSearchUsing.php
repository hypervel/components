<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Fixtures\Models;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Scout\Attributes\SearchUsing;
use Hypervel\Scout\Searchable;

#[SearchUsing(['content', 'bookmarks.label'])]
class ChirpWithSearchUsing extends Model
{
    use Searchable;

    protected ?string $table = 'chirps';

    protected array $guarded = [];

    /**
     * Get the bookmarks associated with this chirp.
     *
     * @return HasMany<BookmarkWithSearchUsing, $this>
     */
    public function bookmarks(): HasMany
    {
        return $this->hasMany(BookmarkWithSearchUsing::class, 'chirp_id');
    }
}
