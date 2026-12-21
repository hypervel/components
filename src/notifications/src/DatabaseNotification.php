<?php

declare(strict_types=1);

namespace Hypervel\Notifications;

use Carbon\CarbonInterface;
use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\HasCollection;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection as BaseCollection;
use InvalidArgumentException;

use function array_key_exists;
use function func_get_args;
use function is_a;

/**
 * @property null|CarbonInterface $read_at
 */
class DatabaseNotification extends Model
{
    /** @use HasCollection<DatabaseNotificationCollection<array-key, static & self>> */
    use HasCollection;

    public const string MODEL_BINDING = 'notifications.database_model';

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
     * Get the configured database notification model class.
     *
     * @return class-string<DatabaseNotification>
     */
    public static function model(): string
    {
        $container = Container::getInstance();

        if (! $container->bound(self::MODEL_BINDING)) {
            return self::class;
        }

        /** @var class-string<DatabaseNotification> $model */
        $model = $container->make(self::MODEL_BINDING);

        return $model;
    }

    /**
     * Specify the database notification model class to use.
     *
     * The model class name persists on the application container for the worker
     * lifetime and affects every notification relation and base-model query.
     *
     * @param class-string<DatabaseNotification> $model
     */
    #[BootOnly]
    public static function useModel(string $model): void
    {
        if (! is_a($model, self::class, true)) {
            throw new InvalidArgumentException(
                'The database notification model must extend ' . self::class . '.',
            );
        }

        Container::getInstance()->instance(self::MODEL_BINDING, $model);
    }

    /**
     * Destroy the models for the given IDs.
     *
     * @param array<int, mixed>|BaseCollection<array-key, mixed>|Collection<array-key, *>|int|string $ids
     */
    public static function destroy(Collection|BaseCollection|array|int|string $ids): int
    {
        if (static::class === self::class && ($modelClass = self::model()) !== self::class) {
            return $modelClass::destroy(...func_get_args());
        }

        return parent::destroy(...func_get_args());
    }

    /**
     * Get a new query builder for the model's table.
     *
     * @return Builder<static>
     */
    public function newQuery(): Builder
    {
        if (static::class === self::class && ($modelClass = self::model()) !== self::class) {
            $model = new $modelClass;

            if ($this->connection !== null) {
                $model->setConnection($this->connection);
            }

            if ($this->table !== 'notifications') {
                $model->setTable($this->table);
            }

            /** @var Builder<static> $query */
            $query = $model->newQuery();

            return $query;
        }

        return parent::newQuery();
    }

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
