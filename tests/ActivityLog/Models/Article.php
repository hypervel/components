<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $name
 * @property-read null|User $user
 */
class Article extends Model
{
    protected ?string $table = 'articles';

    protected array $guarded = [];

    /**
     * Get the article owner.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the owner name attribute.
     */
    public function getOwnerNameAttribute(): ?string
    {
        return $this->user?->name;
    }
}
