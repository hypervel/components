<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\Relations\EagerKeyReadsTest;

use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\HasManyThrough;
use Hypervel\Database\Eloquent\Relations\HasOne;
use Hypervel\Database\Eloquent\Relations\HasOneThrough;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use WeakReference;

class EagerKeyReadsTest extends TestCase
{
    use InteractsWithInMemoryConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->useInMemoryConnection();

        $connection->statement('create table "countries" ("id" integer primary key)');
        $connection->statement('create table "teams" ("id" integer primary key, "code" text unique)');
        $connection->statement('create table "users" ("id" integer primary key, "country_id" integer, "team_id" integer)');
        $connection->statement('create table "posts" ("id" integer primary key, "user_id" integer)');
        $connection->statement('create table "roles" ("id" integer primary key)');
        $connection->statement('create table "role_user" ("user_id" integer, "role_id" integer)');

        $connection->statement('insert into "countries" ("id") values (1), (2)');
        $connection->statement('insert into "teams" ("id") values (1), (2)');
        $connection->statement('insert into "users" ("id", "country_id", "team_id") values (1, 2, 1), (2, 1, 1), (3, 1, 2), (4, 2, null)');
        $connection->statement('insert into "posts" ("id", "user_id") values (1, 1), (2, 1), (3, 2), (4, 3)');
        $connection->statement('insert into "roles" ("id") values (1), (2)');
        $connection->statement('insert into "role_user" ("user_id", "role_id") values (1, 1), (1, 2), (3, 2)');
    }

    /**
     * @param class-string<CountingModel> $parent
     * @param array<int, null|int|list<int>> $expected the related keys of each parent, by the parent's key
     */
    #[TestWith([User::class, 'team', 'team_id', [1 => 1, 2 => 1, 3 => 2, 4 => null]])]
    #[TestWith([User::class, 'posts', 'id', [1 => [1, 2], 2 => [3], 3 => [4], 4 => []]])]
    #[TestWith([User::class, 'firstPost', 'id', [1 => 1, 2 => 3, 3 => 4, 4 => null]])]
    #[TestWith([User::class, 'roles', 'id', [1 => [1, 2], 2 => [], 3 => [2], 4 => []]])]
    #[TestWith([Country::class, 'posts', 'id', [1 => [3, 4], 2 => [1, 2]]])]
    #[TestWith([Country::class, 'firstPost', 'id', [1 => 3, 2 => 1]])]
    public function testAnEagerLoadReadsEachParentKeyOnce(string $parent, string $relation, string $key, array $expected): void
    {
        $parents = $parent::with($relation)->orderBy('id')->get();

        foreach ($expected as $id => $related) {
            $model = $parents->firstWhere(fn (CountingModel $model): bool => $model->getAttributes()['id'] === $id);

            $this->assertSame(1, $model->reads[$key], "Parent {$id}");
            $this->assertSame($related, $this->relatedKeys($model->getRelation($relation)), "Parent {$id}");
        }
    }

    public function testCustomBelongsToKeysAndDefaultsAreUsedDuringEagerLoading(): void
    {
        $users = User::query()->whereKey([1, 4])->orderBy('id')->get()->keyBy(fn (User $user) => 'user-' . $user->id)->all();
        $relation = Relation::noConstraints(fn () => new class(Team::query(), new User, 'team_id', 'id', 'team') extends BelongsTo {
            /**
             * Redirect assigned users to the second team.
             */
            protected function getForeignKeyFrom(Model $model): ?int
            {
                return $model->team_id === null ? null : 2;
            }

            /**
             * Provide a default even without withDefault().
             */
            protected function getDefaultFor(Model $parent): Model
            {
                return (new Team)->setRawAttributes(['id' => 0]);
            }
        });

        $relation->addEagerConstraints($users);
        $matched = $relation->match($relation->initRelation($users, 'team'), $relation->getEager(), 'team');

        $this->assertSame(2, $matched['user-1']->team->id);
        $this->assertSame(0, $matched['user-4']->team->id);
    }

    public function testCustomInverseHooksRunWithoutAnExplicitChaperone(): void
    {
        $user = User::find(1);
        $relation = new class(Post::query(), $user, 'posts.user_id', 'id') extends HasMany {
            /**
             * Link each post to its author.
             */
            protected function applyInverseRelationToModel(Model $model, ?Model $parent = null): Model
            {
                return $model->setRelation('author', $parent);
            }
        };

        $relation->match([$user], $relation->get(), 'posts');

        $this->assertSame($user, $user->posts->first()->author);
    }

    public function testMatchingOtherModelsReadsTheirOwnKeys(): void
    {
        $constrained = User::query()->whereKey([1, 2])->orderBy('id')->get()->all();
        $matched = User::query()->whereKey([3])->get()->all();

        $relation = Relation::noConstraints(fn (): HasMany => (new User)->posts());
        $relation->addEagerConstraints($constrained);
        $relation->match($relation->initRelation($matched, 'posts'), Post::query()->get(), 'posts');

        $this->assertSame([4], $this->relatedKeys($matched[0]->getRelation('posts')));
    }

    public function testKeysReadUnderAnotherNameAreNotUsedForMatching(): void
    {
        $users = User::with('postsReadingAnotherKey')->orderBy('id')->get();

        $this->assertSame([1, 2], $this->relatedKeys($users[0]->getRelation('postsReadingAnotherKey')));
        $this->assertSame([3], $this->relatedKeys($users[1]->getRelation('postsReadingAnotherKey')));
    }

    public function testARelationDoesNotHoldTheModelsItMatched(): void
    {
        $users = User::query()->get()->all();

        $relation = Relation::noConstraints(fn (): HasMany => (new User)->posts());
        $relation->addEagerConstraints($users);
        $relation->match($relation->initRelation($users, 'posts'), new Collection, 'posts');

        $reference = WeakReference::create($users[0]);
        unset($users);

        $this->assertNull($reference->get());
    }

    public function testNullKeysDoNotMatchUnrelatedRows(): void
    {
        $connection = Model::resolveConnection();
        $connection->table('users')->where('id', 1)->update(['country_id' => null]);
        $connection->table('role_user')->insert(['user_id' => null, 'role_id' => 1]);

        $this->assertSame(0, (new Country)->posts()->delete());
        $this->assertFalse(User::find(4)->belongsTo(Team::class, 'team_id', 'code')->exists());

        $roles = (new User)->roles();
        $this->assertFalse($roles->exists());
        $this->assertSame(0, $roles->detach());
    }

    public function testEmptyRelationshipKeysUseTheConventionalColumns(): void
    {
        $user = User::find(3);

        $this->assertSame([4], $user->hasMany(Post::class, '', '')->get()->modelKeys());
        $this->assertSame(4, $user->hasOne(Post::class, '', '')->getResults()->getKey());
        $this->assertSame(2, $user->belongsTo(Team::class, 'team_id', '')->getResults()->getKey());
        $this->assertSame([2], $user->belongsToMany(Role::class, 'role_user', '', '', '', '')->get()->modelKeys());
    }

    public function testEmptyThroughKeysUseBothModelsDefaults(): void
    {
        $country = Country::find(1);

        $posts = $country->hasManyThrough(Post::class, User::class, '', '', '', '');
        $first = $country->hasOneThrough(Post::class, User::class, '', '', '', '');

        $this->assertSame([3, 4], $posts->orderBy('posts.id')->get()->modelKeys());
        $this->assertSame(3, $first->orderBy('posts.id')->first()->getKey());
    }

    public function testEmptyMorphKeysUseTheNamedTypeAndId(): void
    {
        $user = User::find(3);

        $post = $user->morphMany(Post::class, 'owner', '', '', '')->make();
        $this->assertSame(3, $post->owner_id);
        $this->assertSame(User::class, $post->owner_type);
        $this->assertSame(3, $post->morphTo('owner', '', '')->getResults()->getKey());
        $this->assertSame(3, $user->morphOne(Post::class, 'owner', '', '', '')->make()->owner_id);
    }

    public function testEmptyMorphPivotTableAndKeysWorkInBothDirections(): void
    {
        $connection = Model::resolveConnection();
        $connection->statement('create table "owners" ("owner_type" text, "owner_id" integer, "role_id" integer)');
        $connection->table('owners')->insert(['owner_type' => User::class, 'owner_id' => 3, 'role_id' => 2]);

        $roles = User::find(3)->morphToMany(Role::class, 'owner', '', '', '', '', '');
        $users = Role::find(2)->morphedByMany(User::class, 'owner', '', '', '', '', '');

        $this->assertSame([2], $roles->get()->modelKeys());
        $this->assertSame([3], $users->get()->modelKeys());
    }

    public function testZeroNamedLocalKeyReadsThatAttributeInsteadOfPrimaryKey(): void
    {
        $connection = Model::resolveConnection();
        $connection->statement('create table "zero_parents" ("id" integer primary key, "0" integer)');
        $connection->statement('insert into "zero_parents" ("id", "0") values (1, 2), (2, 1)');
        $connection->table('posts')->delete();
        $connection->table('posts')->insert([
            ['id' => 10, 'user_id' => 2],
            ['id' => 20, 'user_id' => 1],
        ]);

        $parents = ZeroKeyParent::with('posts')->orderBy('id')->get();

        $this->assertSame([10], $this->relatedKeys($parents[0]->getRelation('posts')));
        $this->assertSame([20], $this->relatedKeys($parents[1]->getRelation('posts')));
    }

    public function testMorphToManyKeepsNumericPivotNamesDistinct(): void
    {
        $relation = (new User)->morphToMany(Role::class, 'owner', '0', relation: 'roles')->withPivot('01');

        $this->assertSame('0', $relation->getTable());
        $this->assertTrue($relation->hasPivotColumn('01'));
        $this->assertFalse($relation->hasPivotColumn('1'));
    }

    /**
     * Get the keys of a loaded relation's models.
     *
     * @return null|int|list<int>
     */
    protected function relatedKeys(Collection|Model|null $related): array|int|null
    {
        return $related instanceof Collection
            ? $related->sortBy('id')->modelKeys()
            : $related?->getKey();
    }
}

abstract class CountingModel extends Model
{
    public bool $timestamps = false;

    /**
     * The number of times each attribute was read.
     *
     * @var array<string, int>
     */
    public array $reads = [];

    public function getAttribute(string $key): mixed
    {
        $this->reads[$key] = ($this->reads[$key] ?? 0) + 1;

        return parent::getAttribute($key);
    }
}

class Country extends CountingModel
{
    public function posts(): HasManyThrough
    {
        return $this->hasManyThrough(Post::class, User::class);
    }

    public function firstPost(): HasOneThrough
    {
        return $this->hasOneThrough(Post::class, User::class)->orderBy('posts.id');
    }
}

class User extends CountingModel
{
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    public function firstPost(): HasOne
    {
        return $this->hasOne(Post::class)->orderBy('id');
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    public function postsReadingAnotherKey(): HasMany
    {
        return new PostsReadingAnotherKey((new Post)->newQuery(), $this, 'posts.user_id', 'id');
    }
}

class Team extends Model
{
    public bool $timestamps = false;
}

class Post extends Model
{
    public bool $timestamps = false;
}

class Role extends Model
{
    public bool $timestamps = false;
}

class PostsReadingAnotherKey extends HasMany
{
    public function addEagerConstraints(array $models): void
    {
        parent::addEagerConstraints($models);

        $this->getKeys($models, 'country_id');
    }
}

class ZeroKeyParent extends Model
{
    protected ?string $table = 'zero_parents';

    public bool $timestamps = false;

    /**
     * Get the posts matched by the "0" local key column.
     *
     * @return HasMany<Post, $this>
     */
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class, 'user_id', '0');
    }
}
