<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\EloquentShortFormWhereHelpersTest;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\HasManyThrough;
use Hypervel\Database\Eloquent\Relations\MorphMany;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class EloquentShortFormWhereHelpersTest extends DatabaseTestCase
{
    /**
     * Define the test schema and seed rows.
     */
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('email');
        });

        Schema::create('countries', function (Blueprint $table): void {
            $table->increments('id');
        });

        Schema::create('tokens', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->string('token');
        });

        Schema::create('teams', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
        });

        Schema::create('team_user', function (Blueprint $table): void {
            $table->unsignedInteger('team_id');
            $table->unsignedInteger('user_id');
            $table->string('invite_code');
        });

        Schema::create('posts', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('country_id');
            $table->string('title');
        });

        Schema::create('images', function (Blueprint $table): void {
            $table->increments('id');
            $table->morphs('imageable');
        });

        $country = Country::create();

        $admin = User::create(['email' => 'admin@example.com']);
        $admin->tokens()->create(['token' => 'secret-token']);
        $admin->teams()->attach(Team::create(['name' => 'private'])->id, ['invite_code' => 'secret-invite']);
        $admin->posts()->create(['country_id' => $country->id, 'title' => 'secret-post']);
        $admin->images()->create();

        User::create(['email' => 'user@example.com']);
    }

    #[DataProvider('operatorLikeValuesProvider')]
    public function testWhereRelationTreatsSecondArgumentAsValue(string $value): void
    {
        $this->assertSame(0, User::whereRelation('tokens', 'token', $value)->count());
        $this->assertSame(0, User::where('id', 0)->orWhereRelation('tokens', 'token', $value)->count());
        $this->assertSame(0, User::withWhereRelation('tokens', 'token', $value)->count());
        $this->assertSame(2, User::whereDoesntHaveRelation('tokens', 'token', $value)->count());
        $this->assertSame(2, User::where('id', 0)->orWhereDoesntHaveRelation('tokens', 'token', $value)->count());
    }

    #[DataProvider('operatorLikeValuesProvider')]
    public function testWhereMorphRelationTreatsSecondArgumentAsValue(string $value): void
    {
        $this->assertSame(0, Image::whereMorphRelation('imageable', [User::class], 'email', $value)->count());
        $this->assertSame(0, Image::where('id', 0)->orWhereMorphRelation('imageable', [User::class], 'email', $value)->count());
        $this->assertSame(1, Image::whereMorphDoesntHaveRelation('imageable', [User::class], 'email', $value)->count());
        $this->assertSame(1, Image::where('id', 0)->orWhereMorphDoesntHaveRelation('imageable', [User::class], 'email', $value)->count());
    }

    #[DataProvider('operatorLikeValuesProvider')]
    public function testWherePivotTreatsSecondArgumentAsValue(string $value): void
    {
        $admin = User::where('email', 'admin@example.com')->first();

        $this->assertSame(0, $admin->teams()->wherePivot('invite_code', $value)->count());
        $this->assertSame(0, $admin->teams()->where('teams.id', 0)->orWherePivot('invite_code', $value)->count());
        $this->assertNull($admin->teams()->firstWhere('name', $value));

        // The pivot conditions are also applied to pivot table queries...
        $this->assertSame(0, $admin->teams()->wherePivot('invite_code', $value)->detach());
        $this->assertSame(1, $admin->teams()->count());
    }

    #[DataProvider('operatorLikeValuesProvider')]
    public function testHasManyThroughFirstWhereTreatsSecondArgumentAsValue(string $value): void
    {
        $country = Country::first();

        $this->assertNull($country->users()->firstWhere('email', $value));
    }

    #[DataProvider('operatorLikeValuesProvider')]
    public function testWhereNotTreatsSecondArgumentAsValue(string $value): void
    {
        $this->assertSame(2, User::whereNot('email', $value)->count());
        $this->assertSame(2, User::where('id', 0)->orWhereNot('email', $value)->count());
    }

    /**
     * Provide operator-like string values for short-form where helpers.
     */
    public static function operatorLikeValuesProvider(): array
    {
        return [
            '<>' => ['<>'],
            '!=' => ['!='],
            '=' => ['='],
            '<=>' => ['<=>'],
            '>' => ['>'],
            'like' => ['like'],
        ];
    }

    public function testShortFormHelpersStillMatchTheGivenValue(): void
    {
        $admin = User::where('email', 'admin@example.com')->first();

        $this->assertTrue($admin->is(User::whereRelation('tokens', 'token', 'secret-token')->first()));
        $this->assertTrue($admin->is(User::where('id', 0)->orWhereRelation('tokens', 'token', 'secret-token')->first()));
        $this->assertSame('private', $admin->teams()->wherePivot('invite_code', 'secret-invite')->value('name'));
        $this->assertSame('private', $admin->teams()->firstWhere('name', 'private')->name);
        $this->assertSame('admin@example.com', Country::first()->users()->firstWhere('email', 'admin@example.com')->email);
        $this->assertSame(1, User::whereNot('email', 'admin@example.com')->count());
        $this->assertSame(1, Image::whereMorphRelation('imageable', [User::class], 'email', 'admin@example.com')->count());
    }

    public function testExplicitOperatorFormIsUnchanged(): void
    {
        $admin = User::where('email', 'admin@example.com')->first();

        $this->assertSame(1, User::whereRelation('tokens', 'token', '<>', 'other')->count());
        $this->assertSame(1, User::whereRelation('tokens', 'token', 'like', 'secret%')->count());
        $this->assertSame(1, $admin->teams()->wherePivot('invite_code', '!=', 'other')->count());
        $this->assertSame(1, User::whereNot('email', 'like', 'admin%')->count());
        $this->assertSame(1, Image::whereMorphRelation('imageable', [User::class], 'email', 'like', 'admin%')->count());
    }
}

class User extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    /**
     * Get the user's tokens.
     */
    public function tokens(): HasMany
    {
        return $this->hasMany(Token::class);
    }

    /**
     * Get the user's teams.
     */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class)->withPivot('invite_code');
    }

    /**
     * Get the user's posts.
     */
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    /**
     * Get the user's images.
     */
    public function images(): MorphMany
    {
        return $this->morphMany(Image::class, 'imageable');
    }
}

class Token extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];
}

class Team extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];
}

class Post extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];
}

class Country extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    /**
     * Get the country's users through posts.
     */
    public function users(): HasManyThrough
    {
        return $this->hasManyThrough(User::class, Post::class, 'country_id', 'id', 'id', 'user_id');
    }
}

class Image extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    /**
     * Get the parent imageable model.
     */
    public function imageable(): MorphTo
    {
        return $this->morphTo();
    }
}
