<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models;

use Carbon\CarbonInterface;
use Hypervel\Database\Eloquent\Attributes\ObservedBy;
use Hypervel\Database\Eloquent\Attributes\UseFactory;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Observers\TenantAccessGrantObserver;
use Hypervel\Tenancy\Testing\Factories\TenantAccessGrantFactory;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $subject_type
 * @property int|string $subject_id
 * @property ?string $grant_type
 * @property bool $is_active
 * @property ?CarbonInterface $created_at
 * @property ?CarbonInterface $updated_at
 * @property-read Model $subject
 */
#[ObservedBy(TenantAccessGrantObserver::class)]
#[UseFactory(TenantAccessGrantFactory::class)]
class TenantAccessGrant extends Model
{
    /** @use HasFactory<TenantAccessGrantFactory> */
    use HasFactory;

    use HasUuids;
    use TenantScoped;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    // @phpstan-ignore hypervel.legacyModelProperty (#[Fillable] would merge with a replacement model's $fillable instead of letting it replace this list)
    protected array $fillable = [
        'tenant_id',
        'subject_type',
        'subject_id',
        'grant_type',
        'is_active',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'bool',
        ];
    }

    /**
     * Return the globally identified subject.
     *
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
