<?php

declare(strict_types=1);

namespace Hypervel\Socialite\Two;

use Hypervel\Socialite\AbstractUser;
use SensitiveParameter;

use function array_merge;

class User extends AbstractUser
{
    /**
     * The user's access token.
     */
    public ?string $token = null;

    /**
     * The refresh token that can be exchanged for a new access token.
     */
    public ?string $refreshToken = null;

    /**
     * The number of seconds the access token is valid for.
     */
    public ?int $expiresIn = null;

    /**
     * The scopes the user authorized. The approved scopes may be a subset of the requested scopes.
     *
     * @var array<int, string>
     */
    public array $approvedScopes = [];

    /**
     * The complete access token response.
     *
     * @var array<array-key, mixed>
     */
    public array $accessTokenResponseBody = [];

    /**
     * Create a fake OAuth 2 user instance.
     *
     * @param array<string, mixed> $attributes
     */
    public static function fake(#[SensitiveParameter] array $attributes = []): static
    {
        $attributes = array_merge([
            'id' => '123456789',
            'nickname' => 'testuser',
            'name' => 'Test User',
            'email' => 'test@example.com',
            'avatar' => 'https://example.com/avatar.jpg',
            'token' => 'fake-token',
            'refreshToken' => 'fake-refresh-token',
            'expiresIn' => 3600,
            'approvedScopes' => [],
            'accessTokenResponseBody' => [],
        ], $attributes);

        return (new static)->setRaw($attributes)->map($attributes)
            ->setToken($attributes['token'])
            ->setRefreshToken($attributes['refreshToken'])
            ->setExpiresIn($attributes['expiresIn'])
            ->setApprovedScopes($attributes['approvedScopes'])
            ->setAccessTokenResponseBody($attributes['accessTokenResponseBody']);
    }

    /**
     * Set the token on the user.
     *
     * @return $this
     */
    public function setToken(#[SensitiveParameter] ?string $token): static
    {
        $this->token = $token;

        return $this;
    }

    /**
     * Set the refresh token required to obtain a new access token.
     *
     * @return $this
     */
    public function setRefreshToken(#[SensitiveParameter] ?string $refreshToken): static
    {
        $this->refreshToken = $refreshToken;

        return $this;
    }

    /**
     * Set the number of seconds the access token is valid for.
     *
     * @return $this
     */
    public function setExpiresIn(?int $expiresIn): static
    {
        $this->expiresIn = $expiresIn;

        return $this;
    }

    /**
     * Set the scopes that were approved by the user during authentication.
     *
     * @param array<int, string> $approvedScopes
     * @return $this
     */
    public function setApprovedScopes(array $approvedScopes): static
    {
        $this->approvedScopes = $approvedScopes;

        return $this;
    }

    /**
     * Set the complete access token response on the user.
     *
     * @param array<array-key, mixed> $accessTokenResponseBody
     * @return $this
     */
    public function setAccessTokenResponseBody(#[SensitiveParameter] array $accessTokenResponseBody): static
    {
        $this->accessTokenResponseBody = $accessTokenResponseBody;

        return $this;
    }
}
