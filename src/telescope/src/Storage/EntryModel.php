<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Storage;

use Carbon\CarbonInterface;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Telescope\Database\Factories\EntryModelFactory;

use function array_map;
use function explode;

/**
 * Telescope supplies created_at for every entry even though its migration permits null.
 *
 * @property string $uuid
 * @property int|string $sequence
 * @property string $batch_id
 * @property string $type
 * @property null|string $family_hash
 * @property mixed $content
 * @property CarbonInterface $created_at
 */
class EntryModel extends Model
{
    /** @use HasFactory<EntryModelFactory> */
    use HasFactory;

    /**
     * The table associated with the model.
     */
    // @phpstan-ignore hypervel.legacyModelProperty (a subclass's own #[Table] would drop this table name)
    protected ?string $table = 'telescope_entries';

    /**
     * The name of the "updated at" column.
     */
    public const ?string UPDATED_AT = null;

    /**
     * The attributes that should be cast to native types.
     */
    protected array $casts = [
        'content' => 'json',
    ];

    /**
     * The primary key for the model.
     */
    // @phpstan-ignore hypervel.legacyModelProperty (#[Table] would override a subclass's $primaryKey = 'id')
    protected ?string $primaryKey = 'uuid';

    /**
     * The "type" of the auto-incrementing ID.
     */
    // @phpstan-ignore hypervel.legacyModelProperty (#[Table] would override a subclass's $keyType = 'int')
    protected string $keyType = 'string';

    /**
     * Prevent Eloquent from overriding uuid with `lastInsertId`.
     */
    // @phpstan-ignore hypervel.legacyModelProperty (#[WithoutIncrementing] would override a subclass's $incrementing = true)
    public bool $incrementing = false;

    /**
     * Scope the query for the given query options.
     *
     * @param Builder<static> $query
     * @return Builder<static>
     */
    // @phpstan-ignore hypervel.legacyModelScope (public API, kept as Telescope declares it)
    public function scopeWithTelescopeOptions(Builder $query, ?string $type, EntryQueryOptions $options): Builder
    {
        $this->whereType($query, $type)
            ->whereBatchId($query, $options)
            ->whereUuids($query, $options)
            ->whereTag($query, $options)
            ->whereFamilyHash($query, $options)
            ->whereBeforeSequence($query, $options)
            ->filter($query, $options);

        return $query;
    }

    /**
     * Scope the query for the given type.
     *
     * @param Builder<static> $query
     * @return $this
     */
    protected function whereType(Builder $query, ?string $type): static
    {
        $query->when($type, function ($query, $type) {
            return $query->where('type', $type);
        });

        return $this;
    }

    /**
     * Scope the query for the given batch ID.
     *
     * @param Builder<static> $query
     * @return $this
     */
    protected function whereBatchId(Builder $query, EntryQueryOptions $options): static
    {
        $query->when($options->batchId, function ($query, $batchId) {
            return $query->where('batch_id', $batchId);
        });

        return $this;
    }

    /**
     * Scope the query for the given entry UUIDs.
     *
     * @param Builder<static> $query
     * @return $this
     */
    protected function whereUuids(Builder $query, EntryQueryOptions $options): static
    {
        if ($options->uuids !== null) {
            $query->whereIn('uuid', $options->uuids);
        }

        return $this;
    }

    /**
     * Scope the query for the given tag.
     *
     * @param Builder<static> $query
     * @return $this
     */
    protected function whereTag(Builder $query, EntryQueryOptions $options): static
    {
        if ($options->tag !== null) {
            // Stored tags can contain commas, so generated links need literal matching.
            $tags = $options->exactTag
                ? [$options->tag]
                : array_map('trim', explode(',', $options->tag));

            $query->whereIn('uuid', function ($query) use ($tags) {
                $query->select('entry_uuid')->from('telescope_entries_tags')
                    ->whereIn('tag', $tags);
            });
        }

        return $this;
    }

    /**
     * Scope the query for the given family hash.
     *
     * @param Builder<static> $query
     * @return $this
     */
    protected function whereFamilyHash(Builder $query, EntryQueryOptions $options): static
    {
        $query->when($options->familyHash, function ($query, $hash) {
            return $query->where('family_hash', $hash);
        });

        return $this;
    }

    /**
     * Scope the query for the given pagination options.
     *
     * @param Builder<static> $query
     * @return $this
     */
    protected function whereBeforeSequence(Builder $query, EntryQueryOptions $options): static
    {
        if ($options->beforeSequence !== null) {
            $query->where('sequence', '<', $options->beforeSequence);
        }

        return $this;
    }

    /**
     * Scope the query for the given display options.
     *
     * @param Builder<static> $query
     * @return $this
     */
    protected function filter(Builder $query, EntryQueryOptions $options): static
    {
        if ($options->familyHash || $options->tag !== null || $options->batchId) {
            return $this;
        }

        $query->where('should_display_on_index', true);

        return $this;
    }

    /**
     * Get the current connection name for the model.
     */
    public function getConnectionName(): ?string
    {
        return config()->string('telescope.storage.database.connection');
    }

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory(): ?EntryModelFactory
    {
        return EntryModelFactory::new();
    }
}
