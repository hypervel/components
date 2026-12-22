<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models;

use Carbon\CarbonInterface;
use Hypervel\Database\Eloquent\Attributes\UseFactory;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\MassPrunable;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Models\Concerns\ClaimsOneTimeToken;
use Hypervel\Tenancy\Testing\Factories\SessionHandoffTokenFactory;

/**
 * @property string $id
 * @property string $token_hash
 * @property string $tenant_id
 * @property string $source_host
 * @property string $target_host
 * @property string $guard
 * @property string $provider
 * @property int|string $user_id
 * @property ?string $return_path
 * @property CarbonInterface $expires_at
 * @property ?CarbonInterface $consumed_at
 * @property ?CarbonInterface $revoked_at
 * @property ?CarbonInterface $created_at
 * @property ?CarbonInterface $updated_at
 */
#[UseFactory(SessionHandoffTokenFactory::class)]
class SessionHandoffToken extends Model
{
    use ClaimsOneTimeToken;

    /** @use HasFactory<SessionHandoffTokenFactory> */
    use HasFactory;

    use HasUuids;
    use MassPrunable;

    protected array $fillable = [
        'token_hash',
        'tenant_id',
        'source_host',
        'target_host',
        'guard',
        'provider',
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
     * Get the prunable model query.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where(function (Builder $query): void {
            $query->whereNotNull('consumed_at')
                ->orWhere('expires_at', '<=', CarbonImmutable::now());
        });
    }
}
