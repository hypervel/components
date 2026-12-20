<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Fixtures\Models;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Scout\Attributes\SearchUsing;
use Hypervel\Scout\Searchable;

#[SearchUsing(['meta->title', 'chirp.content'])]
class NoteWithSearchUsing extends Model
{
    use Searchable;

    public bool $timestamps = false;

    protected ?string $table = 'notes';

    protected array $guarded = [];

    protected array $casts = ['meta' => 'array'];

    /**
     * Get the chirp this note belongs to.
     *
     * @return BelongsTo<ChirpWithSearchUsing, $this>
     */
    public function chirp(): BelongsTo
    {
        return $this->belongsTo(ChirpWithSearchUsing::class, 'chirp_id');
    }
}
