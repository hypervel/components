<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Fixtures\Models;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Scout\Attributes\SearchUsing;
use Hypervel\Scout\Searchable;

#[SearchUsing(['label', 'chirp.content'])]
class BookmarkWithSearchUsing extends Model
{
    use Searchable;

    protected ?string $table = 'bookmarks';

    protected array $guarded = [];

    /**
     * Get the chirp this bookmark belongs to.
     *
     * @return BelongsTo<ChirpWithSearchUsing, $this>
     */
    public function chirp(): BelongsTo
    {
        return $this->belongsTo(ChirpWithSearchUsing::class, 'chirp_id');
    }
}
