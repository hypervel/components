<?php

declare(strict_types=1);

namespace Hypervel\Notifications;

use Carbon\CarbonInterface;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\HasCollection;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphTo;

use function array_key_exists;

/**
 * @property null|CarbonInterface $read_at
 */
class DatabaseNotification extends Model
{
    /** @use HasCollection<DatabaseNotificationCollection> */
    use HasCollection;

    /**
     * The type of collection that should be used for the model.
     */
    protected static string $collectionClass = DatabaseNotificationCollection::class;

    /**
     * The "type" of the primary key ID.
     */
    // @phpstan-ignore hypervel.legacyModelProperty (#[Table] would override a subclass's $keyType = 'int')
    protected string $keyType = 'string';

    /**
     * Indicates if the IDs are auto-incrementing.
     */
    // @phpstan-ignore hypervel.legacyModelProperty (#[WithoutIncrementing] would override a subclass's $incrementing = true)
    public bool $incrementing = false;

    /**
     * The table associated with the model.
     */
    // @phpstan-ignore hypervel.legacyModelProperty (a subclass's own #[Table] would drop this table name)
    protected ?string $table = 'notifications';

    /**
     * The guarded attributes on the model.
     *
     * @var array<string>
     */
    // @phpstan-ignore hypervel.legacyModelProperty (#[Unguarded] would replace a $guarded = ['*'] a subclass constructor sets before parent::__construct())
    protected array $guarded = [];

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = [
        'data' => 'array',
        'read_at' => 'datetime',
    ];

    /**
     * Get the notifiable entity that the notification belongs to.
     *
     * @return MorphTo<Model, $this>
     */
    public function notifiable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Mark the notification as read.
     */
    public function markAsRead(): void
    {
        if ($this->readAt() === null) {
            $this->forceFill(['read_at' => $this->freshTimestamp()])->save();
        }
    }

    /**
     * Mark the notification as unread.
     */
    public function markAsUnread(): void
    {
        if ($this->readAt() !== null) {
            $this->forceFill(['read_at' => null])->save();
        }
    }

    /**
     * Determine if a notification has been read.
     */
    public function read(): bool
    {
        return $this->readAt() !== null;
    }

    /**
     * Determine if a notification has not been read.
     */
    public function unread(): bool
    {
        return $this->readAt() === null;
    }

    /**
     * Get the notification's read state.
     */
    private function readAt(): ?CarbonInterface
    {
        if ($this->exists
            && ! $this->wasRecentlyCreated
            && ! array_key_exists('read_at', $this->getAttributes())) {
            throw new MissingAttributeException($this, 'read_at');
        }

        return $this->getAttribute('read_at');
    }

    /**
     * Scope a query to only include read notifications.
     *
     * @param Builder<static> $query
     * @return Builder<static>
     */
    // @phpstan-ignore hypervel.noPublicModelScopeMethod (public API, kept as Laravel declares it)
    public function scopeRead(Builder $query): Builder
    {
        $query->whereNotNull('read_at');

        return $query;
    }

    /**
     * Scope a query to only include unread notifications.
     *
     * @param Builder<static> $query
     * @return Builder<static>
     */
    // @phpstan-ignore hypervel.noPublicModelScopeMethod (public API, kept as Laravel declares it)
    public function scopeUnread(Builder $query): Builder
    {
        $query->whereNull('read_at');

        return $query;
    }
}
