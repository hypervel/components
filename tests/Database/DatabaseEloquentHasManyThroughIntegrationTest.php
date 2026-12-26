<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseEloquentHasManyThroughIntegrationTest;

use Generator;
use Hypervel\Database\Capsule\Manager as DB;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Model as Eloquent;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Eloquent\Relations\HasManyThrough;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Schema\Builder;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Tests\Database\Fixtures\Enums\Bar;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_keys;

class DatabaseEloquentHasManyThroughIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $db = new DB;

        $db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $db->bootEloquent();
        $db->setAsGlobal();

        $this->createSchema();
    }

    /**
     * Setup the database schema.
     */
    public function createSchema()
    {
        $this->schema()->create('users', function ($table) {
            $table->increments('id');
            $table->string('email')->unique();
            $table->unsignedInteger('country_id');
            $table->string('country_short');
            $table->timestamps();
            $table->softDeletes();
        });

        $this->schema()->create('posts', function ($table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('title');
            $table->text('body');
            $table->string('email');
            $table->timestamps();
        });

        $this->schema()->create('countries', function ($table) {
            $table->increments('id');
            $table->string('name');
            $table->string('shortname');
            $table->timestamps();
        });
    }

    /**
     * Tear down the database schema.
     */
    protected function tearDown(): void
    {
        $this->schema()->drop('users');
        $this->schema()->drop('posts');
        $this->schema()->drop('countries');

        parent::tearDown();
    }

    public function testItLoadsAHasManyThroughRelationWithCustomKeys(): void
    {
        $this->seedData();
        $posts = Country::first()->posts;

        $this->assertSame('A title', $posts[0]->title);
        $this->assertCount(2, $posts);
    }

    public function testItLoadsADefaultHasManyThroughRelation(): void
    {
        $this->migrateDefault();
        $this->seedDefaultData();

        $posts = DefaultCountry::first()->posts;
        $this->assertSame('A title', $posts[0]->title);
        $this->assertCount(2, $posts);

        $this->resetDefault();
    }

    public function testItLoadsARelationWithCustomIntermediateAndLocalKey(): void
    {
        $this->seedData();
        $posts = IntermediateCountry::first()->posts;

        $this->assertSame('A title', $posts[0]->title);
        $this->assertCount(2, $posts);
    }

    public function testEagerLoadingARelationWithCustomIntermediateAndLocalKey(): void
    {
        $this->seedData();
        $posts = IntermediateCountry::with('posts')->first()->posts;

        $this->assertSame('A title', $posts[0]->title);
        $this->assertCount(2, $posts);
    }

    public function testWhereHasOnARelationWithCustomIntermediateAndLocalKey(): void
    {
        $this->seedData();
        $country = IntermediateCountry::whereHas('posts', function ($query) {
            $query->where('title', 'A title');
        })->get();

        $this->assertCount(1, $country);
    }

    public function testWithWhereHasOnARelationWithCustomIntermediateAndLocalKey(): void
    {
        $this->seedData();
        $country = IntermediateCountry::withWhereHas('posts', function ($query) {
            $query->where('title', 'A title');
        })->get();

        $this->assertCount(1, $country);
        $this->assertTrue($country->first()->relationLoaded('posts'));
        $this->assertEquals(['A title'], $country->first()->posts->pluck('title')->unique()->toArray());
    }

    public function testFindMethod(): void
    {
        Country::create(['id' => 1, 'name' => 'United States of America', 'shortname' => 'us'])
            ->users()->create(['id' => 1, 'email' => 'taylorotwell@gmail.com', 'country_short' => 'us'])
            ->posts()->createMany([
                ['id' => 1, 'title' => 'A title', 'body' => 'A body', 'email' => 'taylorotwell@gmail.com'],
                ['id' => 2, 'title' => 'Another title', 'body' => 'Another body', 'email' => 'taylorotwell@gmail.com'],
            ]);

        $country = Country::first();
        $post = $country->posts()->find(1);

        $this->assertNotNull($post);
        $this->assertSame('A title', $post->title);

        $this->assertCount(2, $country->posts()->find([1, 2]));
        $this->assertCount(2, $country->posts()->find(new Collection([1, 2])));

        $post->setAttribute('other_id', 2);
        $this->assertSame(1, $country->posts()->find($post)->id);
        $this->assertSame([1], $country->posts()->findMany($post)->modelKeys());
        $this->assertSame(1, $country->posts()->findSole($post)->id);
        $this->assertSame(2, $country->posts()->findSole(new Collection([3, 2]))->id);
        $this->assertSame(1, $country->posts()->findOrFail($post)->id);
        $this->assertSame(1, $country->posts()->findOr($post, fn (): string => 'missing')->id);
    }

    public function testFindManyMethod(): void
    {
        Country::create(['id' => 1, 'name' => 'United States of America', 'shortname' => 'us'])
            ->users()->create(['id' => 1, 'email' => 'taylorotwell@gmail.com', 'country_short' => 'us'])
            ->posts()->createMany([
                ['id' => 1, 'title' => 'A title', 'body' => 'A body', 'email' => 'taylorotwell@gmail.com'],
                ['id' => 2, 'title' => 'Another title', 'body' => 'Another body', 'email' => 'taylorotwell@gmail.com'],
            ]);

        $country = Country::first();

        $this->assertCount(2, $country->posts()->findMany([1, 2]));
        $this->assertCount(2, $country->posts()->findMany(new Collection([1, 2])));

        // Post 2's user_id is post 1's ID, so querying its attributes would also find post 1.
        $posts = Post::whereKey(2)->get();

        $this->assertSame([2], $country->posts()->findMany($posts)->modelKeys());
        $this->assertSame([2], $country->posts()->findOrFail($posts)->modelKeys());
        $this->assertSame([2], $country->posts()->findOr($posts, fn (): string => 'missing')->modelKeys());

        // Like a stream, each source produces its IDs only once.
        $ids = function (): LazyCollection {
            $read = false;

            return new LazyCollection(function () use (&$read): Generator {
                if (! $read) {
                    $read = true;

                    yield from [1, 2];
                }
            });
        };

        $this->assertSame([1, 2], $country->posts()->findOrFail($ids())->modelKeys());
        $this->assertSame([1, 2], $country->posts()->findOr($ids(), fn (): string => 'missing')->modelKeys());
    }

    public function testFirstOrFailThrowsAnException(): void
    {
        $this->expectExceptionObject(new ModelNotFoundException('No query results for model [Hypervel\Tests\Database\DatabaseEloquentHasManyThroughIntegrationTest\Post].'));

        Country::create(['id' => 1, 'name' => 'United States of America', 'shortname' => 'us'])
            ->users()->create(['id' => 1, 'email' => 'taylorotwell@gmail.com', 'country_short' => 'us']);

        Country::first()->posts()->firstOrFail();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFindOrFailThrowsAnException(bool $model): void
    {
        $this->expectExceptionObject(new ModelNotFoundException('No query results for model [Hypervel\Tests\Database\DatabaseEloquentHasManyThroughIntegrationTest\Post] 1'));

        Country::create(['id' => 1, 'name' => 'United States of America', 'shortname' => 'us'])
            ->users()->create(['id' => 1, 'email' => 'taylorotwell@gmail.com', 'country_short' => 'us']);

        Country::first()->posts()->findOrFail($model ? (new Post)->forceFill(['id' => 1]) : 1);
    }

    public function testFindOrNewReturnsTheRelatedModel(): void
    {
        $this->seedData();
        $this->seedDataExtended();
        $country = Country::find(2);

        $post = $country->posts()->findOrNew(5);

        $this->assertTrue($post->exists);
        $this->assertSame(5, $post->id);
        $this->assertSame('Example2 title1', $post->title);

        $post = $country->posts()->findOrNew(1);

        $this->assertFalse($post->exists);
        $this->assertInstanceOf(Post::class, $post);
    }

    public function testFindOrFailWithManyThrowsAnException(): void
    {
        $this->expectExceptionObject(new ModelNotFoundException('No query results for model [Hypervel\Tests\Database\DatabaseEloquentHasManyThroughIntegrationTest\Post] 1, 2'));

        Country::create(['id' => 1, 'name' => 'United States of America', 'shortname' => 'us'])
            ->users()->create(['id' => 1, 'email' => 'taylorotwell@gmail.com', 'country_short' => 'us'])
            ->posts()->create(['id' => 1, 'title' => 'A title', 'body' => 'A body', 'email' => 'taylorotwell@gmail.com']);

        Country::first()->posts()->findOrFail([1, 2]);
    }

    public function testFindOrFailWithManyUsingCollectionThrowsAnException(): void
    {
        $this->expectExceptionObject(new ModelNotFoundException('No query results for model [Hypervel\Tests\Database\DatabaseEloquentHasManyThroughIntegrationTest\Post] 1, 2'));

        Country::create(['id' => 1, 'name' => 'United States of America', 'shortname' => 'us'])
            ->users()->create(['id' => 1, 'email' => 'taylorotwell@gmail.com', 'country_short' => 'us'])
            ->posts()->create(['id' => 1, 'title' => 'A title', 'body' => 'A body', 'email' => 'taylorotwell@gmail.com']);

        Country::first()->posts()->findOrFail(new Collection([1, 2]));
    }

    public function testFindOrFailAndFindOrWithEnumIds(): void
    {
        $country = Country::create(['id' => 1, 'name' => 'United States of America', 'shortname' => 'us']);
        $country->users()->create(['id' => 1, 'email' => 'taylorotwell@gmail.com', 'country_short' => 'us'])
            ->posts()->createMany([
                ['id' => 5, 'title' => 'A title', 'body' => 'A body', 'email' => 'taylorotwell@gmail.com'],
                ['id' => 6, 'title' => 'Another title', 'body' => 'Another body', 'email' => 'taylorotwell@gmail.com'],
            ]);

        $ids = [Bar::Foo, 6, Bar::Foo, 5];

        foreach ([$ids, new Collection($ids)] as $ids) {
            $this->assertEqualsCanonicalizing([5, 6], $country->posts()->findOrFail($ids)->modelKeys());
            $this->assertEqualsCanonicalizing([5, 6], $country->posts()->findOr($ids, fn (): never => $this->fail('Unexpected callback.'))->modelKeys());
        }

        $country->posts()->whereKey(5)->delete();

        foreach ([[Bar::Foo, 6], new Collection([Bar::Foo, 6])] as $ids) {
            $this->assertSame('missing', $country->posts()->findOr($ids, fn (): string => 'missing'));

            try {
                $country->posts()->findOrFail($ids);
                $this->fail('Expected ModelNotFoundException was not thrown.');
            } catch (ModelNotFoundException $exception) {
                $this->assertSame(Post::class, $exception->getModel());
                $this->assertSame([5, 6], $exception->getIds());
            }
        }
    }

    public function testFindOrMethod(): void
    {
        Country::create(['id' => 1, 'name' => 'United States of America', 'shortname' => 'us'])
            ->users()->create(['id' => 1, 'email' => 'taylorotwell@gmail.com', 'country_short' => 'us'])
            ->posts()->create(['id' => 1, 'title' => 'A title', 'body' => 'A body', 'email' => 'taylorotwell@gmail.com']);

        $result = Country::first()->posts()->findOr(1, fn (): string => 'callback result');
        $this->assertInstanceOf(Post::class, $result);
        $this->assertSame(1, $result->id);
        $this->assertSame('A title', $result->title);

        $result = Country::first()->posts()->findOr(1, ['posts.id'], fn (): string => 'callback result');
        $this->assertInstanceOf(Post::class, $result);
        $this->assertSame(1, $result->id);
        $this->assertArrayNotHasKey('title', $result->getAttributes());

        $result = Country::first()->posts()->findOr(1, 'posts.id', fn (): string => 'callback result');
        $this->assertInstanceOf(Post::class, $result);
        $this->assertSame(1, $result->id);
        $this->assertArrayNotHasKey('title', $result->getAttributes());

        $result = Country::first()->posts()->findOr(2, fn (): string => 'callback result');
        $this->assertSame('callback result', $result);

        $this->assertSame('callback result', Country::first()->posts()->findOr(
            (new Post)->forceFill(['id' => 2]),
            fn (): string => 'callback result'
        ));
    }

    public function testFindOrMethodWithMany(): void
    {
        Country::create(['id' => 1, 'name' => 'United States of America', 'shortname' => 'us'])
            ->users()->create(['id' => 1, 'email' => 'taylorotwell@gmail.com', 'country_short' => 'us'])
            ->posts()->createMany([
                ['id' => 1, 'title' => 'A title', 'body' => 'A body', 'email' => 'taylorotwell@gmail.com'],
                ['id' => 2, 'title' => 'Another title', 'body' => 'Another body', 'email' => 'taylorotwell@gmail.com'],
            ]);

        $result = Country::first()->posts()->findOr([1, 2], fn () => 'callback result');
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame(1, $result[0]->id);
        $this->assertSame(2, $result[1]->id);
        $this->assertSame('A title', $result[0]->title);
        $this->assertSame('Another title', $result[1]->title);

        $result = Country::first()->posts()->findOr([1, 2], ['posts.id'], fn () => 'callback result');
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame(1, $result[0]->id);
        $this->assertSame(2, $result[1]->id);
        $this->assertArrayNotHasKey('title', $result[0]->getAttributes());
        $this->assertArrayNotHasKey('title', $result[1]->getAttributes());

        $result = Country::first()->posts()->findOr([1, 2, 3], fn () => 'callback result');
        $this->assertSame('callback result', $result);

        $this->assertCount(1, Country::first()->posts()->findOr([1, '01'], fn () => 'callback result'));
        $this->assertCount(1, Country::first()->posts()->findOrFail([1, '01']));
    }

    public function testFindOrMethodWithManyUsingCollection(): void
    {
        Country::create(['id' => 1, 'name' => 'United States of America', 'shortname' => 'us'])
            ->users()->create(['id' => 1, 'email' => 'taylorotwell@gmail.com', 'country_short' => 'us'])
            ->posts()->createMany([
                ['id' => 1, 'title' => 'A title', 'body' => 'A body', 'email' => 'taylorotwell@gmail.com'],
                ['id' => 2, 'title' => 'Another title', 'body' => 'Another body', 'email' => 'taylorotwell@gmail.com'],
            ]);

        $result = Country::first()->posts()->findOr(new Collection([1, 2]), fn () => 'callback result');
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame(1, $result[0]->id);
        $this->assertSame(2, $result[1]->id);
        $this->assertSame('A title', $result[0]->title);
        $this->assertSame('Another title', $result[1]->title);

        $result = Country::first()->posts()->findOr(new Collection([1, 2]), ['posts.id'], fn () => 'callback result');
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame(1, $result[0]->id);
        $this->assertSame(2, $result[1]->id);
        $this->assertArrayNotHasKey('title', $result[0]->getAttributes());
        $this->assertArrayNotHasKey('title', $result[1]->getAttributes());

        $result = Country::first()->posts()->findOr(new Collection([1, 2, 3]), fn () => 'callback result');
        $this->assertSame('callback result', $result);
    }

    public function testFirstRetrievesFirstRecord(): void
    {
        $this->seedData();
        $post = Country::first()->posts()->first();

        $this->assertNotNull($post);
        $this->assertSame('A title', $post->title);
    }

    public function testAllColumnsAreRetrievedByDefault(): void
    {
        $this->seedData();
        $post = Country::first()->posts()->first();
        $this->assertEquals([
            'id',
            'user_id',
            'title',
            'body',
            'email',
            'created_at',
            'updated_at',
            'hypervel_through_key',
        ], array_keys($post->getAttributes()));
    }

    public function testOnlyProperColumnsAreSelectedIfProvided(): void
    {
        $this->seedData();
        $post = Country::first()->posts()->first(['title', 'body']);

        $this->assertEquals([
            'title',
            'body',
            'hypervel_through_key',
        ], array_keys($post->getAttributes()));
    }

    public function testChunkReturnsCorrectModels(): void
    {
        $this->seedData();
        $this->seedDataExtended();
        $country = Country::find(2);

        $country->posts()->chunk(10, function ($postsChunk) {
            $post = $postsChunk->first();
            $this->assertEquals([
                'id',
                'user_id',
                'title',
                'body',
                'email',
                'created_at',
                'updated_at',
                'hypervel_through_key',
            ], array_keys($post->getAttributes()));
        });
    }

    public function testChunkMapReturnsCorrectModels(): void
    {
        $this->seedData();
        $this->seedDataExtended();
        $country = Country::find(2);

        $posts = $country->posts()->chunkMap(fn (Post $post): array => [$post->id, $post->title], 2);

        $this->assertEquals([
            [3, 'Example1 title1'],
            [4, 'Example1 title2'],
            [5, 'Example2 title1'],
            [6, 'Example2 title2'],
            [7, 'Example3 title1'],
            [8, 'Example3 title2'],
        ], $posts->all());
    }

    public function testChunkById(): void
    {
        $this->seedData();
        $this->seedDataExtended();
        $country = Country::find(2);

        $i = 0;
        $count = 0;

        $country->posts()->chunkById(2, function ($collection) use (&$i, &$count) {
            ++$i;
            $count += $collection->count();
        });

        $this->assertEquals(3, $i);
        $this->assertEquals(6, $count);
    }

    public function testChunkByIdWithAnExplicitColumnOnAKeylessRelatedModel(): void
    {
        $this->seedData();
        $this->seedDataExtended();
        $country = Country::find(2);

        $count = 0;

        $country->hasManyThrough(KeylessPost::class, User::class, 'country_id', 'user_id')
            ->chunkById(2, function ($collection) use (&$count) {
                $count += $collection->count();
            }, 'title');

        $this->assertSame(6, $count);
    }

    public function testCursorReturnsCorrectModels(): void
    {
        $this->seedData();
        $this->seedDataExtended();
        $country = Country::find(2);

        $posts = $country->posts()->cursor();

        $this->assertInstanceOf(LazyCollection::class, $posts);

        foreach ($posts as $post) {
            $this->assertEquals([
                'id',
                'user_id',
                'title',
                'body',
                'email',
                'created_at',
                'updated_at',
                'hypervel_through_key',
            ], array_keys($post->getAttributes()));
        }
    }

    public function testEachReturnsCorrectModels(): void
    {
        $this->seedData();
        $this->seedDataExtended();
        $country = Country::find(2);

        $country->posts()->each(function ($post) {
            $this->assertEquals([
                'id',
                'user_id',
                'title',
                'body',
                'email',
                'created_at',
                'updated_at',
                'hypervel_through_key',
            ], array_keys($post->getAttributes()));
        });
    }

    public function testEachByIdReturnsCorrectModels(): void
    {
        $this->seedData();
        $this->seedDataExtended();
        $country = Country::find(2);

        $country->posts()->eachById(function ($post) {
            $this->assertEquals([
                'id',
                'user_id',
                'title',
                'body',
                'email',
                'created_at',
                'updated_at',
                'hypervel_through_key',
            ], array_keys($post->getAttributes()));
        });
    }

    public function testLazyReturnsCorrectModels(): void
    {
        $this->seedData();
        $this->seedDataExtended();
        $country = Country::find(2);

        $country->posts()->lazy(10)->each(function ($post) {
            $this->assertEquals([
                'id',
                'user_id',
                'title',
                'body',
                'email',
                'created_at',
                'updated_at',
                'hypervel_through_key',
            ], array_keys($post->getAttributes()));
        });
    }

    public function testLazyById(): void
    {
        $this->seedData();
        $this->seedDataExtended();
        $country = Country::find(2);

        $i = 0;

        $country->posts()->lazyById(2)->each(function ($post) use (&$i, &$count) {
            ++$i;

            $this->assertEquals([
                'id',
                'user_id',
                'title',
                'body',
                'email',
                'created_at',
                'updated_at',
                'hypervel_through_key',
            ], array_keys($post->getAttributes()));
        });

        $this->assertEquals(6, $i);
    }

    public function testIntermediateSoftDeletesAreIgnored(): void
    {
        $this->seedData();
        SoftDeletesUser::first()->delete();

        $posts = SoftDeletesCountry::first()->posts;

        $this->assertSame('A title', $posts[0]->title);
        $this->assertCount(2, $posts);
    }

    public function testEagerLoadingLoadsRelatedModelsCorrectly(): void
    {
        $this->seedData();
        $country = SoftDeletesCountry::with('posts')->first();

        $this->assertSame('us', $country->shortname);
        $this->assertSame('A title', $country->posts[0]->title);
        $this->assertCount(2, $country->posts);
    }

    public function testTouch(): void
    {
        $this->seedData();
        $country = Country::first();

        Post::query()->update(['updated_at' => '2000-01-01 00:00:00']);
        $this->assertSame('2000-01-01 00:00:00', Post::first()->updated_at->format('Y-m-d H:i:s'));

        $country->posts()->touch();

        $this->assertNotSame('2000-01-01 00:00:00', Post::first()->fresh()->updated_at->format('Y-m-d H:i:s'));
    }

    public function testTouchRespectsIntermediateSoftDeletes(): void
    {
        $this->seedData();
        $user = SoftDeletesUser::first();
        $user->delete();

        Post::query()->update(['updated_at' => '2000-01-01 00:00:00']);

        $country = CountrySoftDeletesIntermediate::first();
        $country->posts()->touch();

        $this->assertSame('2000-01-01 00:00:00', Post::first()->fresh()->updated_at->format('Y-m-d H:i:s'));
    }

    public function testTouchRespectsWithoutTouching(): void
    {
        $this->seedData();
        $country = Country::first();

        Post::query()->update(['updated_at' => '2000-01-01 00:00:00']);

        Eloquent::withoutTouching(function () use ($country) {
            $country->posts()->touch();
        });

        $this->assertSame('2000-01-01 00:00:00', Post::first()->fresh()->updated_at->format('Y-m-d H:i:s'));
    }

    public function testTouchPreservesRemovedRelatedScopes(): void
    {
        $this->schema()->table('posts', fn ($table) => $table->softDeletes());
        $this->seedData();
        TouchSoftDeletedPost::first()->delete();
        TouchSoftDeletedPost::withTrashed()->update(['updated_at' => '2000-01-01 00:00:00']);

        $relation = Country::first()->hasManyThrough(TouchSoftDeletedPost::class, User::class, 'country_id', 'user_id');
        $relation->touch();

        $this->assertSame('2000-01-01 00:00:00', TouchSoftDeletedPost::onlyTrashed()->first()->updated_at->format('Y-m-d H:i:s'));

        $relation->withTrashed()->touch();

        $this->assertNotSame('2000-01-01 00:00:00', TouchSoftDeletedPost::onlyTrashed()->first()->updated_at->format('Y-m-d H:i:s'));
    }

    #[TestWith([null])]
    #[TestWith(['posts.title'])]
    public function testAllRelatedIds(?string $column): void
    {
        $this->seedData();
        $country = Country::first();
        $relation = $country->posts();

        if ($column !== null) {
            $relation->select($column);
        }

        $this->assertEquals([1, 2], $relation->allRelatedIds()->all());
    }

    public function testEagerLoadingDoesNotReadTheEmptyFarParentKey(): void
    {
        $this->seedData();

        $country = StrictKeyCountry::with('posts')->first();

        $this->assertCount(2, $country->posts);
    }

    /**
     * Helpers...
     */
    protected function seedData()
    {
        Country::create(['id' => 1, 'name' => 'United States of America', 'shortname' => 'us'])
            ->users()->create(['id' => 1, 'email' => 'taylorotwell@gmail.com', 'country_short' => 'us'])
            ->posts()->createMany([
                ['title' => 'A title', 'body' => 'A body', 'email' => 'taylorotwell@gmail.com'],
                ['title' => 'Another title', 'body' => 'Another body', 'email' => 'taylorotwell@gmail.com'],
            ]);
    }

    protected function seedDataExtended()
    {
        $country = Country::create(['id' => 2, 'name' => 'United Kingdom', 'shortname' => 'uk']);
        $country->users()->create(['id' => 2, 'email' => 'example1@gmail.com', 'country_short' => 'uk'])
            ->posts()->createMany([
                ['title' => 'Example1 title1', 'body' => 'Example1 body1', 'email' => 'example1post1@gmail.com'],
                ['title' => 'Example1 title2', 'body' => 'Example1 body2', 'email' => 'example1post2@gmail.com'],
            ]);
        $country->users()->create(['id' => 3, 'email' => 'example2@gmail.com', 'country_short' => 'uk'])
            ->posts()->createMany([
                ['title' => 'Example2 title1', 'body' => 'Example2 body1', 'email' => 'example2post1@gmail.com'],
                ['title' => 'Example2 title2', 'body' => 'Example2 body2', 'email' => 'example2post2@gmail.com'],
            ]);
        $country->users()->create(['id' => 4, 'email' => 'example3@gmail.com', 'country_short' => 'uk'])
            ->posts()->createMany([
                ['title' => 'Example3 title1', 'body' => 'Example3 body1', 'email' => 'example3post1@gmail.com'],
                ['title' => 'Example3 title2', 'body' => 'Example3 body2', 'email' => 'example3post2@gmail.com'],
            ]);
    }

    /**
     * Seed data for a default HasManyThrough setup.
     */
    protected function seedDefaultData()
    {
        DefaultCountry::create(['id' => 1, 'name' => 'United States of America'])
            ->users()->create(['id' => 1, 'email' => 'taylorotwell@gmail.com'])
            ->posts()->createMany([
                ['title' => 'A title', 'body' => 'A body'],
                ['title' => 'Another title', 'body' => 'Another body'],
            ]);
    }

    /**
     * Drop the default tables.
     */
    protected function resetDefault()
    {
        $this->schema()->drop('users_default');
        $this->schema()->drop('posts_default');
        $this->schema()->drop('countries_default');
    }

    /**
     * Migrate tables for classes with a Laravel "default" HasManyThrough setup.
     */
    protected function migrateDefault()
    {
        $this->schema()->create('users_default', function ($table) {
            $table->increments('id');
            $table->string('email')->unique();
            $table->unsignedInteger('default_country_id');
            $table->timestamps();
        });

        $this->schema()->create('posts_default', function ($table) {
            $table->increments('id');
            $table->integer('default_user_id');
            $table->string('title');
            $table->text('body');
            $table->timestamps();
        });

        $this->schema()->create('countries_default', function ($table) {
            $table->increments('id');
            $table->string('name');
            $table->timestamps();
        });
    }

    /**
     * Get a database connection instance.
     */
    protected function connection(): ConnectionInterface
    {
        return Eloquent::getConnectionResolver()->connection();
    }

    /**
     * Get a schema builder instance.
     */
    protected function schema(): Builder
    {
        return $this->connection()->getSchemaBuilder();
    }
}

/**
 * Eloquent Models...
 */
class User extends Eloquent
{
    protected ?string $table = 'users';

    protected array $guarded = [];

    public function posts()
    {
        return $this->hasMany(Post::class, 'user_id');
    }
}

/**
 * Eloquent Models...
 */
class Post extends Eloquent
{
    protected ?string $table = 'posts';

    protected array $guarded = [];

    public function owner()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

class KeylessPost extends Post
{
    protected ?string $primaryKey = null;
}

class TouchSoftDeletedPost extends Post
{
    use SoftDeletes;
}

class Country extends Eloquent
{
    protected ?string $table = 'countries';

    protected array $guarded = [];

    public function posts()
    {
        return $this->hasManyThrough(Post::class, User::class, 'country_id', 'user_id');
    }

    public function users()
    {
        return $this->hasMany(User::class, 'country_id');
    }
}

class StrictKeyCountry extends Country
{
    /**
     * Reject a missing key, like a strict value-object cast.
     */
    protected function id(): Attribute
    {
        return Attribute::get(fn (?int $value): int => $value ?? throw new RuntimeException('The country key is missing.'));
    }
}

/**
 * Eloquent Models...
 */
class DefaultUser extends Eloquent
{
    protected ?string $table = 'users_default';

    protected array $guarded = [];

    public function posts()
    {
        return $this->hasMany(DefaultPost::class);
    }
}

/**
 * Eloquent Models...
 */
class DefaultPost extends Eloquent
{
    protected ?string $table = 'posts_default';

    protected array $guarded = [];

    public function owner()
    {
        return $this->belongsTo(DefaultUser::class);
    }
}

class DefaultCountry extends Eloquent
{
    protected ?string $table = 'countries_default';

    protected array $guarded = [];

    public function posts()
    {
        return $this->hasManyThrough(DefaultPost::class, DefaultUser::class);
    }

    public function users()
    {
        return $this->hasMany(DefaultUser::class);
    }
}

class IntermediateCountry extends Eloquent
{
    protected ?string $table = 'countries';

    protected array $guarded = [];

    public function posts()
    {
        return $this->hasManyThrough(Post::class, User::class, 'country_short', 'email', 'shortname', 'email');
    }

    public function users()
    {
        return $this->hasMany(User::class, 'country_id');
    }
}

class SoftDeletesUser extends Eloquent
{
    use SoftDeletes;

    protected ?string $table = 'users';

    protected array $guarded = [];

    public function posts()
    {
        return $this->hasMany(SoftDeletesPost::class, 'user_id');
    }
}

/**
 * Eloquent Models...
 */
class SoftDeletesPost extends Eloquent
{
    protected ?string $table = 'posts';

    protected array $guarded = [];

    public function owner()
    {
        return $this->belongsTo(SoftDeletesUser::class, 'user_id');
    }
}

class SoftDeletesCountry extends Eloquent
{
    protected ?string $table = 'countries';

    protected array $guarded = [];

    public function posts()
    {
        return $this->hasManyThrough(SoftDeletesPost::class, User::class, 'country_id', 'user_id');
    }

    public function users()
    {
        return $this->hasMany(SoftDeletesUser::class, 'country_id');
    }
}

class CountrySoftDeletesIntermediate extends Eloquent
{
    protected ?string $table = 'countries';

    protected array $guarded = [];

    /**
     * Get the posts through soft-deletable users.
     */
    public function posts(): HasManyThrough
    {
        return $this->hasManyThrough(SoftDeletesPost::class, SoftDeletesUser::class, 'country_id', 'user_id');
    }
}
