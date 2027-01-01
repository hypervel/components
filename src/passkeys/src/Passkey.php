<?php

declare(strict_types=1);

namespace Hypervel\Passkeys;

use Carbon\CarbonInterface;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\Support\Aaguids;
use Override;

use function is_string;

/**
 * @mixin Builder<Passkey>
 *
 * @property int $id
 * @property string $user_type
 * @property int|string $user_id
 * @property string $name
 * @property string $credential_id
 * @property array<string, mixed> $credential
 * @property ?CarbonInterface $last_used_at
 * @property ?CarbonInterface $created_at
 * @property ?CarbonInterface $updated_at
 * @property-read null|PasskeyUser $user
 * @property-read null|string $authenticator
 * @property-read null|string $authenticator_icon_light
 * @property-read null|string $authenticator_icon_dark
 */
class Passkey extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected array $fillable = [
        'name',
        'credential_id',
        'credential',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected array $appends = [
        'authenticator',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'credential' => 'json',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * Get the user that owns the passkey.
     *
     * @return MorphTo<Model, $this>
     */
    public function user(): MorphTo
    {
        $type = $this->getAttributeFromArray('user_type');
        if ($type === null || $type === '') {
            return $this->morphEagerTo('user', 'user_type', 'user_id', null);
        }

        // Owners resolve their own database even when passkeys have a dedicated connection.
        $class = static::getActualClassNameForMorph($type);
        $owner = new $class;

        return $this->newMorphTo($owner->newQuery(), $this, 'user_id', $owner->getKeyName(), 'user_type', 'user')
            ->withInferredOwnerKey();
    }

    #[Override]
    protected function newMorphTo(Builder $query, Model $parent, string $foreignKey, ?string $ownerKey, string $type, string $relation): MorphTo
    {
        return $relation === 'user'
            ? new PasskeyOwner($query, $parent, $foreignKey, $ownerKey, $type, $relation)
            : parent::newMorphTo($query, $parent, $foreignKey, $ownerKey, $type, $relation);
    }

    /**
     * Get the authenticator name based on the AAGUID.
     *
     * @return Attribute<null|string, never>
     */
    protected function authenticator(): Attribute
    {
        return Attribute::get(fn (): ?string => Aaguids::labelFor($this->resolvedAaguid() ?? ''));
    }

    /**
     * Get the light-mode authenticator icon (data URI) based on the AAGUID.
     *
     * Not included in serialization by default. Opt in per instance via
     * `$passkey->append('authenticator_icon_light')`, or globally by adding it to `$appends`
     * on a custom model.
     *
     * @return Attribute<null|string, never>
     */
    protected function authenticatorIconLight(): Attribute
    {
        return Attribute::get(fn (): ?string => Aaguids::iconFor($this->resolvedAaguid() ?? '', 'light'));
    }

    /**
     * Get the dark-mode authenticator icon (data URI) based on the AAGUID.
     *
     * Not included in serialization by default. Opt in per instance via
     * `$passkey->append('authenticator_icon_dark')`, or globally by adding it to `$appends`
     * on a custom model.
     *
     * @return Attribute<null|string, never>
     */
    protected function authenticatorIconDark(): Attribute
    {
        return Attribute::get(fn (): ?string => Aaguids::iconFor($this->resolvedAaguid() ?? '', 'dark'));
    }

    /**
     * Get the AAGUID stored on the credential, ignoring the unknown sentinel.
     */
    protected function resolvedAaguid(): ?string
    {
        $aaguid = $this->credential['aaguid'] ?? null;

        if (! is_string($aaguid) || $aaguid === Aaguids::unknown()) {
            return null;
        }

        return $aaguid;
    }
}
