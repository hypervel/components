<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sanctum\Fixtures;

use Hypervel\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Sanctum\HasApiTokens;

class User extends Model implements AuthenticatableContract
{
    use Authenticatable;
    use HasApiTokens;
    use HasFactory;

    protected ?string $table = 'sanctum_test_users';

    protected array $fillable = ['name', 'email', 'password'];

    protected array $hidden = ['password'];

    /**
     * Disable remember tokens for this table.
     */
    public function getRememberTokenName(): string
    {
        return '';
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }
}

class UserFactory extends Factory
{
    protected ?string $model = User::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->name(),
            'email' => $this->faker->unique()->safeEmail(),
            'password' => bcrypt('password'),
        ];
    }
}
