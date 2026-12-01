<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\ActivityLog\Models\Concerns\CausesActivity;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\HasOne;

class User extends Model implements Authenticatable
{
    use CausesActivity;

    protected ?string $table = 'users';

    protected array $guarded = [];

    protected array $fillable = ['id', 'name'];

    /**
     * Get the name of the unique identifier for the user.
     */
    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    /**
     * Get the unique identifier for the user.
     */
    public function getAuthIdentifier(): mixed
    {
        return $this->getAttribute($this->getAuthIdentifierName());
    }

    /**
     * Get the name of the password attribute for the user.
     */
    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    /**
     * Get the password for the user.
     */
    public function getAuthPassword(): ?string
    {
        return $this->getAttribute($this->getAuthPasswordName());
    }

    /**
     * Get the token value for the "remember me" session.
     */
    public function getRememberToken(): ?string
    {
        return 'token';
    }

    /**
     * Set the token value for the "remember me" session.
     */
    public function setRememberToken(?string $value): void
    {
    }

    /**
     * Get the column name for the "remember me" token.
     */
    public function getRememberTokenName(): string
    {
        return 'tokenName';
    }

    /**
     * Get the user's articles.
     *
     * @return HasMany<Article, $this>
     */
    public function articles(): HasMany
    {
        return $this->hasMany(Article::class);
    }

    /**
     * Get the user's latest article.
     *
     * @return HasOne<Article, $this>
     */
    public function latestArticle(): HasOne
    {
        return $this->hasOne(Article::class)->latest()->limit(1);
    }
}
