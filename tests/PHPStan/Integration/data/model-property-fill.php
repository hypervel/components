<?php

namespace ModelPropertyFill;

use App\User;
use Countable;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Database\Eloquent\Model;

function fillUser(User $user): void
{
    $user->fill(['foo' => 'bar']);
    $user->forceFill(['foo' => 'bar'])->save();

    $user->fill(['email' => 'taylor@example.com', 'name' => 'Taylor']);
    $user->forceFill(['email' => 'taylor@example.com'])->save();
    $user->fill([]);
}

/** @param array<string, mixed> $attributes */
function fillUserWithValidatedInput(User $user, array $attributes): void
{
    $user->fill($attributes);
    $user->forceFill($attributes);
}

class FillOnModel extends Model
{
    public function foo(): void
    {
        $this->fill(['foo' => 'bar']);
        $this->forceFill(['foo' => 'bar']);
    }
}

class ModelWithCast extends Model
{
}

function numericKeys(User $user): void
{
    $user->fill(['name']);
    User::create(['2024' => 1]);
    ModelWithCast::create(['2024' => 1]);
    ModelWithCast::create(['9999' => 1]);
    $user->fill($user->getAttributes());
}

function fillIntersections(Authenticatable&Model $abstract, Countable&User $concrete): void
{
    $abstract->forceFill(['foo' => 'bar']);
    $concrete->forceFill(['foo' => 'bar']);
}

/** @param array<int<0, max>, mixed> $attributes */
function rangeKeys(User $user, array $attributes): void
{
    $user->fill($attributes);
}
