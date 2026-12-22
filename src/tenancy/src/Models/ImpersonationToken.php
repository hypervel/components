<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models;

use Carbon\CarbonInterface;
use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Attributes\UseFactory;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\MassPrunable;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Models\Concerns\ClaimsOneTimeToken;
use Hypervel\Tenancy\Testing\Factories\ImpersonationTokenFactory;

/**
 * @property string $id
 * @property string $token_hash
 * @property string $tenant_id
 * @property string $source_actor_type
 * @property int|string $source_actor_id
 * @property string $source_guard
 * @property string $source_host
 * @property string $target_host
 * @property string $target_guard
 * @property string $target_provider
 * @property int|string $user_id
 * @property ?string $return_path
 * @property CarbonInterface $expires_at
 * @property ?CarbonInterface $consumed_at
 * @property ?CarbonInterface $revoked_at
 * @property ?CarbonInterface $created_at
 * @property ?CarbonInterface $updated_at
 * @property-read Model $sourceActor
 */
#[UseFactory(ImpersonationTokenFactory::class)]
class ImpersonationToken extends Model
{
    use ClaimsOneTimeToken;

    /** @use HasFactory<ImpersonationTokenFactory> */
    use HasFactory;

    use HasUuids;
    use MassPrunable;

    protected array $fillable = [
        'token_hash',
        'tenant_id',
        'source_actor_type',
        'source_actor_id',
        'source_guard',
        'source_host',
        'target_host',
        'target_guard',
        'target_provider',
        'user_id',
        'return_path',
        'expires_at',
        'consumed_at',
        'revoked_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * Return the source actor.
     *
     * @return MorphTo<Model, $this>
     */
    public function sourceActor(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Get the prunable model query.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $retentionDays = Container::getInstance()
            ->make(Repository::class)
            ->integer('tenancy.impersonation.retention_days');
        $now = CarbonImmutable::now();

        return static::query()->where(function (Builder $query) use (
            $now,
            $retentionDays,
        ): void {
            $query->where(function (Builder $query) use ($now): void {
                $query->whereNull('consumed_at')
                    ->where('expires_at', '<=', $now);
            })
                ->orWhere(function (Builder $query) use (
                    $now,
                    $retentionDays,
                ): void {
                    $query->whereNotNull('consumed_at')
                        ->where(
                            'consumed_at',
                            '<=',
                            $now->subDays($retentionDays),
                        );
                });
        });
    }
}
