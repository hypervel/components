<?php

declare(strict_types=1);

namespace Hypervel\Sanctum;

use DateTimeInterface;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelWriteCanceledException;
use Hypervel\Sanctum\Contracts\HasAbilities;
use Hypervel\Support\Str;
use UnitEnum;

use function array_map;
use function hash;
use function Hypervel\Support\enum_value;
use function sprintf;

/**
 * @template TToken of HasAbilities = PersonalAccessToken
 */
trait HasApiTokens
{
    /**
     * The access token the user is using for the current request.
     *
     * @var null|TToken
     */
    protected ?HasAbilities $accessToken = null;

    /**
     * Bootstrap the API token concern.
     */
    public static function bootHasApiTokens(): void
    {
        $invalidateTokenableCache = static function (Model $tokenable): void {
            if (! Sanctum::cacheEnabled(config())) {
                return;
            }

            $tokenModel = Sanctum::personalAccessTokenModel();
            $tokenModel::clearTokenableCache($tokenable);
        };

        static::saved($invalidateTokenableCache);
        static::counterUpdated($invalidateTokenableCache);
        static::deleted($invalidateTokenableCache);
    }

    /**
     * Get the access tokens that belong to model.
     *
     * @return PersonalAccessTokenRelation<$this>
     */
    public function tokens(): PersonalAccessTokenRelation
    {
        return $this->newTokenRelation();
    }

    /**
     * Instantiate the personal access token relationship.
     *
     * @return PersonalAccessTokenRelation<$this>
     */
    protected function newTokenRelation(): PersonalAccessTokenRelation
    {
        $tokenModel = Sanctum::personalAccessTokenModel();

        // Token authentication resolves through the configured model, so relation
        // writes must use that model's connection rather than inherit the owner's.
        $instance = new $tokenModel;
        [$type, $id] = $this->getMorphs('tokenable', null, null);

        // This relation owns Sanctum's cache-aware delete contract without
        // replacing the model-wide newMorphMany() extension point.
        return new PersonalAccessTokenRelation(
            $instance->newQuery(),
            $this,
            $instance->qualifyColumn($type),
            $instance->qualifyColumn($id),
            $this->getKeyName(),
        );
    }

    /**
     * Determine if the current API token has a given ability.
     */
    public function tokenCan(UnitEnum|string $ability): bool
    {
        return $this->accessToken && $this->accessToken->can($ability);
    }

    /**
     * Determine if the current API token does not have a given ability.
     */
    public function tokenCant(UnitEnum|string $ability): bool
    {
        return ! $this->tokenCan($ability);
    }

    /**
     * Create a new personal access token for the user.
     *
     * @param array<string|UnitEnum> $abilities
     */
    public function createToken(string $name, array $abilities = ['*'], ?DateTimeInterface $expiresAt = null): NewAccessToken
    {
        $abilities = array_map(enum_value(...), $abilities);

        $plainTextToken = $this->generateTokenString();

        /** @var PersonalAccessToken $token */
        $token = $this->tokens()->create([
            'name' => $name,
            'token' => hash('sha256', $plainTextToken),
            'abilities' => $abilities,
            'expires_at' => $expiresAt,
        ]);

        if (! $token->exists) {
            throw new ModelWriteCanceledException($token, 'token creation');
        }

        return new NewAccessToken($token, $token->getKey() . '|' . $plainTextToken);
    }

    /**
     * Generate the token string.
     */
    public function generateTokenString(): string
    {
        return sprintf(
            '%s%s%s',
            config()->string('sanctum.token_prefix'),
            $tokenEntropy = Str::random(40),
            hash('crc32b', $tokenEntropy)
        );
    }

    /**
     * Get the access token currently associated with the user.
     *
     * @return null|TToken
     */
    public function currentAccessToken(): ?HasAbilities
    {
        return $this->accessToken;
    }

    /**
     * Set the current access token for the user.
     *
     * @param null|TToken $accessToken
     * @return $this
     */
    public function withAccessToken(?HasAbilities $accessToken): static
    {
        $this->accessToken = $accessToken;

        return $this;
    }
}
