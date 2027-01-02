<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseEloquentIntegrationTest;

use ArrayObject;
use DateTimeInterface;
use Exception;
use Generator;
use Hypervel\Database\Capsule\Manager as DB;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Casts\AsArrayObject;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Model as Eloquent;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\MorphPivot;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Eloquent\SoftDeletingScope;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Events\Dispatcher;
use Hypervel\Pagination\AbstractPaginator as Paginator;
use Hypervel\Pagination\Cursor;
use Hypervel\Pagination\CursorPaginator;
use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Str;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Database\Fixtures\Enums\Bar;
use Hypervel\Tests\Database\Fixtures\Models\Integration\Post as IgnoringTouchPost;
use Hypervel\Tests\Database\Fixtures\Models\Integration\User as IgnoringTouchUser;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Stringable;
use UnitEnum;

use function array_column;
use function array_fill;
use function array_keys;
use function array_merge;
use function array_shift;
use function array_slice;
use function count;
use function in_array;
use function json_encode;
use function strstr;
use function substr_count;

class DatabaseEloquentIntegrationTest extends TestCase
{
    protected DB $db;

    /**
     * Setup the database schema.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->db = $db = new DB;

        $db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ], 'second_connection');

        $db->bootEloquent();
        $db->setAsGlobal();

        $this->createSchema();
    }

    protected function createSchema()
    {
        $this->schema('default')->create('test_orders', function ($table) {
            $table->increments('id');
            $table->string('item_type');
            $table->integer('item_id');
            $table->timestamps();
        });

        $this->schema('default')->create('with_json', function ($table) {
            $table->increments('id');
            $table->text('json')->default(json_encode([]));
        });

        $this->schema('default')->create('counters', function ($table) {
            $table->increments('id');
            $table->integer('foo')->default(0);
            $table->integer('bar')->default(0);
            $table->integer('category')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        $this->schema('default')->create('generated_users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('name')->virtualAs("first_name || ' ' || last_name");
            $table->integer('votes')->default(0);
        });

        $this->schema('default')->create('generated_totals', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('price');
            $table->integer('quantity');
            $table->string('note')->nullable();
            $table->text('options')->nullable();
            $table->integer('total')->virtualAs('price * quantity');
        });

        $this->schema('default')->create('generated_memberships', function (Blueprint $table): void {
            $table->integer('user_id');
            $table->integer('team_id');
            $table->integer('price');
            $table->integer('quantity');
            $table->integer('total')->virtualAs('price * quantity');
        });

        $this->schema('second_connection')->create('test_items', function ($table) {
            $table->increments('id');
            $table->timestamps();
        });

        $this->schema('default')->create('users_with_space_in_column_name', function ($table) {
            $table->increments('id');
            $table->string('name')->nullable();
            $table->string('email address');
            $table->timestamps();
        });

        $this->schema()->create('users_having_uuids', function (Blueprint $table) {
            $table->id();
            $table->uuid();
            $table->string('name');
            $table->tinyInteger('role');
            $table->string('role_string');
        });

        foreach (['default', 'second_connection'] as $connection) {
            $this->schema($connection)->create('users', function ($table) {
                $table->increments('id');
                $table->string('name')->nullable();
                $table->string('email');
                $table->timestamp('birthday', 6)->nullable();
                $table->timestamps();
            });

            $this->schema($connection)->create('unique_users', function ($table) {
                $table->increments('id');
                $table->string('name')->nullable();
                // Unique constraint will be applied only for non-null values
                $table->string('screen_name')->nullable()->unique();
                $table->string('email')->unique();
                $table->timestamp('birthday', 6)->nullable();
                $table->timestamps();
            });

            $this->schema($connection)->create('friends', function ($table) {
                $table->integer('user_id');
                $table->integer('friend_id');
                $table->integer('friend_level_id')->nullable();
            });

            $this->schema($connection)->create('posts', function ($table) {
                $table->increments('id');
                $table->integer('user_id');
                $table->integer('parent_id')->nullable();
                $table->string('name');
                $table->timestamps();
            });

            $this->schema($connection)->create('comments', function ($table) {
                $table->increments('id');
                $table->integer('post_id');
                $table->string('content');
                $table->timestamps();
            });

            $this->schema($connection)->create('friend_levels', function ($table) {
                $table->increments('id');
                $table->string('level');
                $table->timestamps();
            });

            $this->schema($connection)->create('photos', function ($table) {
                $table->increments('id');
                $table->morphs('imageable');
                $table->string('name');
                $table->timestamps();
            });

            $this->schema($connection)->create('soft_deleted_users', function ($table) {
                $table->increments('id');
                $table->string('name')->nullable();
                $table->string('email');
                $table->timestamps();
                $table->softDeletes();
            });

            $this->schema($connection)->create('tags', function ($table) {
                $table->increments('id');
                $table->string('name');
                $table->timestamps();
            });

            $this->schema($connection)->create('taggables', function ($table) {
                $table->integer('tag_id');
                $table->morphs('taggable');
                $table->string('taxonomy')->nullable();
            });

            $this->schema($connection)->create('categories', function ($table) {
                $table->increments('id');
                $table->string('name');
                $table->integer('parent_id')->nullable();
                $table->timestamps();
            });

            $this->schema($connection)->create('achievements', function ($table) {
                $table->increments('id');
                $table->integer('status')->nullable();
            });

            $this->schema($connection)->create('achievement_user', function ($table) {
                $table->integer('achievement_id');
                $table->integer('user_id');
            });
        }

        $this->schema($connection)->create('non_incrementing_users', function ($table) {
            $table->string('name')->nullable();
        });
    }

    /**
     * Tear down the database schema.
     */
    protected function tearDown(): void
    {
        foreach (['default', 'second_connection'] as $connection) {
            $this->schema($connection)->drop('users');
            $this->schema($connection)->drop('friends');
            $this->schema($connection)->drop('posts');
            $this->schema($connection)->drop('friend_levels');
            $this->schema($connection)->drop('photos');
        }

        DB::flushQueryLog();

        parent::tearDown();
    }

    /**
     * Tests...
     */
    public function testBasicModelRetrieval(): void
    {
        User::insert([['id' => 1, 'email' => 'taylorotwell@gmail.com'], ['id' => 2, 'email' => 'abigailotwell@gmail.com']]);

        $this->assertEquals(2, User::count());

        $this->assertFalse(User::where('email', 'taylorotwell@gmail.com')->doesntExist());
        $this->assertTrue(User::where('email', 'mohamed@laravel.com')->doesntExist());

        $model = User::where('email', 'taylorotwell@gmail.com')->first();
        $this->assertSame('taylorotwell@gmail.com', $model->email);
        $this->assertTrue(isset($model->email));
        $this->assertTrue(isset($model->friends));

        $model = User::find(1);
        $this->assertInstanceOf(User::class, $model);
        $this->assertEquals(1, $model->id);

        $model = User::find(2);
        $this->assertInstanceOf(User::class, $model);
        $this->assertEquals(2, $model->id);

        $missing = User::find(3);
        $this->assertNull($missing);

        $collection = User::find([]);
        $this->assertInstanceOf(Collection::class, $collection);
        $this->assertCount(0, $collection);

        $collection = User::find([1, 2, 3]);
        $this->assertInstanceOf(Collection::class, $collection);
        $this->assertCount(2, $collection);

        $models = User::where('id', 1)->cursor();
        foreach ($models as $model) {
            $this->assertEquals(1, $model->id);
            $this->assertSame('default', $model->getConnectionName());
        }

        $records = DB::table('users')->where('id', 1)->cursor();
        foreach ($records as $record) {
            $this->assertEquals(1, $record->id);
        }

        $records = DB::cursor('select * from users where id = ?', [1]);
        foreach ($records as $record) {
            $this->assertEquals(1, $record->id);
        }
    }

    public function testConfiguredAttributesAreRefreshedAfterInsertAndUpdate(): void
    {
        $user = GeneratedUser::create([
            'first_name' => 'Taylor',
            'last_name' => 'Otwell',
        ]);

        $this->assertSame('Taylor Otwell', $user->name);
        $this->assertSame('Taylor Otwell', GeneratedUser::$createdName);

        $user->update(['first_name' => 'Abigail']);

        $this->assertSame('Abigail Otwell', $user->name);
        $this->assertSame('Abigail Otwell', GeneratedUser::$updatedName);
        $this->assertTrue($user->wasChanged('name'));

        $user->update(['id' => 10, 'first_name' => 'Jess']);

        $this->assertSame(10, $user->id);
        $this->assertSame('Jess Otwell', $user->name);
        $this->assertSame('Jess Otwell', GeneratedUser::$updatedName);
        $this->assertSame('Jess Otwell', GeneratedUser::find(10)->name);
    }

    public function testConfiguredAttributesAreReturnedFromInsert(): void
    {
        $connection = GeneratedUser::resolveConnection();
        $connection->enableQueryLog();

        $user = GeneratedUser::create([
            'first_name' => 'Taylor',
            'last_name' => 'Otwell',
        ]);

        $this->assertCount(1, $connection->getQueryLog());
        $this->assertSame('insert into "generated_users" ("first_name", "last_name") values (?, ?) returning "id", "name"', $connection->getQueryLog()[0]['query']);
        $this->assertSame([
            'first_name' => 'Taylor',
            'last_name' => 'Otwell',
            'id' => 1,
            'name' => 'Taylor Otwell',
        ], $user->getAttributes());
        $this->assertSame('Taylor Otwell', GeneratedUser::$createdName);
        $this->assertTrue($user->exists);
        $this->assertTrue($user->wasRecentlyCreated);
        $this->assertSame([], $user->getDirty());
    }

    public function testConfiguredAttributesAreRefreshedWhenInsertingOnlyDefaults(): void
    {
        $user = new class extends Eloquent {
            public bool $timestamps = false;

            protected ?string $table = 'users_with_default_status';

            protected array $refreshes = ['status'];
        };

        $this->schema('default')->create('users_with_default_status', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('status')->default('active');
        });

        $this->assertTrue($user->save());
        $this->assertSame(['id' => 1, 'status' => 'active'], $user->getAttributes());
    }

    public function testInsertedStringKeysArePreservedWhenAttributesAreRefreshed(): void
    {
        $user = new class extends Eloquent {
            public bool $timestamps = false;

            protected ?string $table = 'users_with_generated_keys';

            protected string $keyType = 'string';

            protected array $refreshes = ['status'];
        };

        $this->schema('default')->create('users_with_generated_keys', function (Blueprint $table): void {
            $table->string('id')->default('12e45678')->primary();
            $table->string('name');
            $table->string('status')->default('active');
        });

        $user->name = 'Taylor';

        $this->assertTrue($user->save());
        $this->assertSame(['name' => 'Taylor', 'id' => '12e45678', 'status' => 'active'], $user->getAttributes());
    }

    public function testInsertOrIgnoreRefreshesAttributesChangedByTriggers(): void
    {
        $this->connection()->statement(
            'create trigger double_generated_total_quantity after insert on generated_totals '
            . 'begin update generated_totals set quantity = new.quantity * 2 where id = new.id; end'
        );

        $item = new GeneratedTotal(['price' => 2, 'quantity' => 3]);

        $this->assertTrue($item->saveOrIgnore());
        $this->assertSame(12, $item->total);
    }

    public function testConfiguredAttributesAreRefreshedAfterIncrementAndDecrement(): void
    {
        $user = GeneratedUser::create([
            'first_name' => 'Taylor',
            'last_name' => 'Otwell',
            'votes' => 1,
        ]);

        $user->increment('votes', 1);

        $this->assertSame(2, $user->votes);
        $this->assertFalse($user->isDirty());
        $this->assertSame([], $user->getDirty());

        $user->save();

        $user->decrement('votes', 1);

        $this->assertSame(1, $user->votes);
        $this->assertFalse($user->isDirty());
        $this->assertSame([], $user->getDirty());

        $user->save();

        $user->incrementEach(['votes' => 2]);

        $this->assertSame(3, $user->votes);
        $this->assertFalse($user->isDirty());
        $this->assertSame([], $user->getDirty());

        $user->save();

        $user->decrementEach(['votes' => 1]);

        $this->assertSame(2, $user->votes);
        $this->assertFalse($user->isDirty());
        $this->assertSame([], $user->getDirty());

        $user->save();

        $user->increment('votes', 1, ['first_name' => 'Abigail']);

        $this->assertSame(3, $user->votes);
        $this->assertSame('Abigail', $user->first_name);
        $this->assertSame('Abigail Otwell', $user->name);
        $this->assertFalse($user->isDirty('name'));
        // Increments record the extra values they store as original values.
        $this->assertFalse($user->isDirty('first_name'));

        $user->save();
    }

    public function testHasManyUpsertFillsTheForeignKey(): void
    {
        $user = User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $this->schema()->table('posts', fn ($table) => $table->unique('name'));

        $user->posts()->upsert([['name' => 'first'], ['name' => 'second']], ['name'], ['name']);
        $user->posts()->upsert(['name' => 'second'], ['name'], ['name']);

        $posts = Post::orderBy('id')->get();

        $this->assertSame(['first', 'second'], $posts->pluck('name')->all());
        $this->assertSame([1, 1], $posts->pluck('user_id')->all());
    }

    public function testMorphManyUpsertFillsTheMorphColumns(): void
    {
        $user = User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $this->schema()->table('photos', fn ($table) => $table->unique('name'));

        $user->photos()->upsert([['name' => 'first'], ['name' => 'second']], ['name'], ['name']);
        $user->photos()->upsert(['name' => 'second'], ['name'], ['name']);

        $photos = Photo::orderBy('id')->get();

        $this->assertSame(['first', 'second'], $photos->pluck('name')->all());
        $this->assertSame([1, 1], $photos->pluck('imageable_id')->all());
        $this->assertSame([User::class, User::class], $photos->pluck('imageable_type')->all());
    }

    public function testMorphToManyAttachInsertsThePivotRecordWithTheMorphColumns(): void
    {
        $post = Post::create(['name' => 'Post', 'user_id' => 1]);
        $tag = Tag::create(['name' => 'php']);

        $post->tags()->attach($tag->id, ['taxonomy' => 'bar']);

        $this->assertEquals([
            (object) [
                'tag_id' => $tag->id,
                'taggable_id' => $post->id,
                'taggable_type' => Post::class,
                'taxonomy' => 'bar',
            ],
        ], $this->connection()->table('taggables')->get()->all());
    }

    public function testMorphToManyDetachOnlyRemovesTheOwnersPivotRecords(): void
    {
        $post = Post::create(['name' => 'Post', 'user_id' => 1]);
        $tags = [
            Tag::create(['name' => 'php']),
            Tag::create(['name' => 'hypervel']),
            Tag::create(['name' => 'testing']),
        ];

        $post->tags()->attach(collect($tags)->pluck('id')->all());
        // Same ids, but owned by a different morph type, so they must survive.
        foreach ($tags as $tag) {
            $this->connection()->table('taggables')->insert([
                'tag_id' => $tag->id,
                'taggable_id' => $post->id,
                'taggable_type' => Photo::class,
            ]);
        }

        $this->assertSame(2, $post->tags()->detach([$tags[0]->id, $tags[1]->id]));
        $this->assertSame([$tags[2]->id], $post->tags()->pluck('tags.id')->all());
        $this->assertSame(3, $this->connection()->table('taggables')->where('taggable_type', Photo::class)->count());

        $this->assertSame(1, $post->tags()->detach());
        $this->assertSame([], $post->tags()->pluck('tags.id')->all());
        $this->assertSame(3, $this->connection()->table('taggables')->where('taggable_type', Photo::class)->count());
    }

    public function testMorphToManyPivotClausesAcceptExpressions(): void
    {
        $post = Post::create(['name' => 'Post', 'user_id' => 1]);
        // The tag ids and the taxonomies sort in opposite orders...
        $b = Tag::create(['name' => 'b']);
        $a = Tag::create(['name' => 'a']);
        $none = Tag::create(['name' => 'none']);

        $post->tags()->attach($a->id, ['taxonomy' => 'a']);
        $post->tags()->attach($b->id, ['taxonomy' => 'b']);
        $post->tags()->attach($none->id);

        // An expression is used as given, instead of being qualified as a pivot column name...
        $column = new Expression('upper("taggables"."taxonomy")');

        $ids = fn ($relation) => $relation->pluck('tags.id')->all();

        $this->assertSame([$a->id], $ids($post->tags()->wherePivot($column, '=', 'A')));
        $this->assertSame([$b->id, $a->id], $ids($post->tags()->wherePivotIn($column, ['A', 'B'])->orderBy('tags.id')));
        $this->assertSame([$a->id], $ids($post->tags()->wherePivotBetween($column, ['A', 'A'])));
        $this->assertSame([$none->id], $ids($post->tags()->wherePivotNull($column)));
        $this->assertSame([$a->id, $b->id], $ids($post->tags()->wherePivotNotNull($column)->orderByPivot($column)));
        $this->assertSame([$b->id, $a->id], $ids($post->tags()->wherePivotNotNull($column)->orderByPivot($column, 'desc')));
        $this->assertSame([$b->id], $ids($post->tags()->withPivotValue($column, 'B')));
    }

    public function testBelongsToManyMatchesStringablePivotKeysToTheirParents(): void
    {
        $first = User::create(['id' => 1, 'email' => 'first@example.com']);
        $second = User::create(['id' => 2, 'email' => 'second@example.com']);

        $result = (object) ['pivot' => (object) ['user_id' => new StringableKey('1')]];

        $models = $first->friends()->match([$first, $second], new Collection([$result]), 'friends');

        $this->assertSame(1, $models[0]->friends->count());
        $this->assertContains($result, $models[0]->friends);
        $this->assertFalse($models[1]->relationLoaded('friends'));
    }

    public function testBelongsToManyWithPivotValuesFiltersAndInsertsDefaults(): void
    {
        $user = User::create(['email' => 'first@example.com']);
        $friend = User::create(['email' => 'second@example.com']);
        $other = User::create(['email' => 'third@example.com']);
        $relation = $user->friends()->withPivotValue(['friend_level_id' => 1]);

        $relation->attach($friend);
        $user->friends()->attach($other, ['friend_level_id' => 2]);

        $this->assertSame(1, DB::table('friends')->where('friend_id', $friend->id)->value('friend_level_id'));
        $this->assertSame([$friend->id], $relation->get()->modelKeys());
    }

    public function testModelsWithNullParentKeysAreNotMatchedToEmptyStringPivotKeys(): void
    {
        $model = (new User)->setKeyType('string')->forceFill(['id' => null]);
        $relation = $model->friends();

        $result = (object) [
            'pivot' => (object) ['user_id' => ''],
        ];

        $relation->match([$model], Collection::wrap($result), 'friends');

        $this->assertFalse($model->relationLoaded('friends'));
    }

    public function testModelsWithNullPivotKeysAreNotMatchedToEmptyStringParentKeys(): void
    {
        $model = (new User)->setKeyType('string')->forceFill(['id' => '']);
        $relation = $model->friends();

        $result = (object) [
            'pivot' => (object) ['user_id' => null],
        ];

        $relation->match([$model], Collection::wrap($result), 'friends');

        $this->assertFalse($model->relationLoaded('friends'));
    }

    public function testHasOneWithDefaultReturnsAnUnsavedModelWithTheForeignKeySet(): void
    {
        $user = User::create(['id' => 7, 'email' => 'taylorotwell@gmail.com']);

        $post = $user->post()->withDefault()->getResults();

        $this->assertInstanceOf(Post::class, $post);
        $this->assertFalse($post->exists);
        $this->assertSame(7, $post->user_id);
        $this->assertSame(0, Post::count());
    }

    public function testHasOneWithDefaultCanBeCustomizedWithAClosureOrArray(): void
    {
        $user = User::create(['id' => 7, 'email' => 'taylorotwell@gmail.com']);

        $post = $user->post()->withDefault(function ($newPost, $parent) {
            $newPost->name = $parent->email;
        })->getResults();

        $this->assertSame('taylorotwell@gmail.com', $post->name);
        $this->assertSame(7, $post->user_id);

        $post = $user->post()->withDefault(['name' => 'Default Post'])->getResults();

        $this->assertSame('Default Post', $post->name);
        $this->assertSame(7, $post->user_id);
    }

    public function testHasOneWithDefaultIsIgnoredWhenTheRelatedModelExists(): void
    {
        $user = User::create(['id' => 7, 'email' => 'taylorotwell@gmail.com']);
        $user->post()->create(['name' => 'Real Post']);

        $post = $user->post()->withDefault(['name' => 'Default Post'])->getResults();

        $this->assertTrue($post->exists);
        $this->assertSame('Real Post', $post->name);
    }

    public function testHasManyCreatingMethodsFillTheForeignKey(): void
    {
        $user = User::create(['id' => 7, 'email' => 'taylorotwell@gmail.com']);

        $made = $user->posts()->make(['name' => 'made']);
        $this->assertFalse($made->exists);
        $this->assertSame(7, $made->user_id);

        $madeMany = $user->posts()->makeMany([['name' => 'a'], ['name' => 'b']]);
        $this->assertSame([7, 7], $madeMany->pluck('user_id')->all());
        $this->assertSame(0, Post::count());

        $user->posts()->create(['name' => 'created']);
        $user->posts()->forceCreate(['name' => 'forced']);
        $user->posts()->createMany([['name' => 'many-a'], ['name' => 'many-b']]);
        $user->posts()->save(new Post(['name' => 'saved']));

        $posts = Post::orderBy('id')->get();
        $this->assertSame(['created', 'forced', 'many-a', 'many-b', 'saved'], $posts->pluck('name')->all());
        $this->assertSame([7, 7, 7, 7, 7], $posts->pluck('user_id')->all());
    }

    public function testHasManyFindingOrCreatingMethodsFillTheForeignKey(): void
    {
        $user = User::create(['id' => 7, 'email' => 'taylorotwell@gmail.com']);
        $existing = $user->posts()->create(['name' => 'existing']);

        $this->assertTrue($user->posts()->findOrNew($existing->id)->is($existing));
        $new = $user->posts()->findOrNew(999);
        $this->assertFalse($new->exists);
        $this->assertSame(7, $new->user_id);

        $this->assertTrue($user->posts()->firstOrNew(['name' => 'existing'])->is($existing));
        $new = $user->posts()->firstOrNew(['name' => 'new'], ['user_id' => 1]);
        $this->assertFalse($new->exists);
        $this->assertSame(7, $new->user_id);

        $this->assertTrue($user->posts()->firstOrCreate(['name' => 'existing'], ['name' => 'ignored'])->is($existing));
        $created = $user->posts()->firstOrCreate(['name' => 'first-or-create']);
        $this->assertTrue($created->exists);
        $this->assertSame(7, $created->user_id);

        $updated = $user->posts()->updateOrCreate(['name' => 'existing'], ['name' => 'updated']);
        $this->assertTrue($updated->is($existing));
        $this->assertSame('updated', $existing->fresh()->name);
        $created = $user->posts()->updateOrCreate(['name' => 'update-or-create']);
        $this->assertTrue($created->exists);
        $this->assertSame(7, $created->user_id);
    }

    public function testHasOneCreatingMethodsFillTheForeignKey(): void
    {
        $user = User::create(['id' => 7, 'email' => 'taylorotwell@gmail.com']);

        $made = $user->post()->make(['name' => 'made']);
        $this->assertFalse($made->exists);
        $this->assertSame(7, $made->user_id);
        $this->assertSame(0, Post::count());

        $user->post()->create(['name' => 'created']);
        $user->post()->forceCreate(['name' => 'forced']);
        $user->post()->save(new Post(['name' => 'saved']));

        $this->assertSame([7, 7, 7], Post::pluck('user_id')->all());
    }

    public function testHasOneWithDynamicDefaultReceivesTheParent(): void
    {
        $user = User::create(['id' => 7, 'email' => 'taylorotwell@gmail.com']);

        $post = $user->post()->withDefault(function ($newPost, $parent) {
            $newPost->name = $parent->email;
        })->getResults();

        $this->assertSame('taylorotwell@gmail.com', $post->name);
    }

    public function testMorphManyCreatingMethodsFillTheMorphColumns(): void
    {
        $user = User::create(['id' => 7, 'email' => 'taylorotwell@gmail.com']);

        $made = $user->photos()->make(['name' => 'made']);
        $this->assertFalse($made->exists);
        $this->assertSame(7, $made->imageable_id);
        $this->assertSame(User::class, $made->imageable_type);

        $user->photos()->create(['name' => 'created']);
        $user->photos()->forceCreate(['name' => 'forced']);
        $user->photos()->createMany([['name' => 'many']]);

        $photos = Photo::orderBy('id')->get();
        $this->assertSame(['created', 'forced', 'many'], $photos->pluck('name')->all());
        $this->assertSame([7, 7, 7], $photos->pluck('imageable_id')->all());
        $this->assertSame(array_fill(0, 3, User::class), $photos->pluck('imageable_type')->all());
    }

    public function testMorphManyUsesTheMorphMapAlias(): void
    {
        Relation::morphMap(['user' => User::class]);

        $user = User::create(['id' => 7, 'email' => 'taylorotwell@gmail.com']);
        $photo = $user->photos()->create(['name' => 'created']);

        $this->assertSame('user', $photo->imageable_type);
        $this->assertTrue($photo->imageable->is($user));
    }

    public function testMorphManyFindingOrCreatingMethodsFillTheMorphColumns(): void
    {
        $user = User::create(['id' => 7, 'email' => 'taylorotwell@gmail.com']);
        $existing = $user->photos()->create(['name' => 'existing']);

        $this->assertTrue($user->photos()->findOrNew($existing->id)->is($existing));
        $this->assertTrue($user->photos()->firstOrNew(['name' => 'existing'])->is($existing));
        $this->assertTrue($user->photos()->firstOrCreate(['name' => 'existing'])->is($existing));
        $this->assertTrue($user->photos()->updateOrCreate(['name' => 'existing'], ['name' => 'updated'])->is($existing));
        $this->assertSame('updated', $existing->fresh()->name);

        foreach ([
            $user->photos()->findOrNew(999),
            $user->photos()->firstOrNew(['name' => 'a']),
        ] as $new) {
            $this->assertFalse($new->exists);
            $this->assertSame(7, $new->imageable_id);
            $this->assertSame(User::class, $new->imageable_type);
        }

        foreach ([
            $user->photos()->firstOrCreate(['name' => 'b']),
            $user->photos()->createOrFirst(['name' => 'c']),
            $user->photos()->updateOrCreate(['name' => 'd']),
        ] as $created) {
            $this->assertTrue($created->exists);
            $this->assertSame(7, $created->imageable_id);
            $this->assertSame(User::class, $created->imageable_type);
        }
    }

    public function testFindOrReturnsTheModelOrTheCallbackResult(): void
    {
        $user = User::create(['id' => 1, 'email' => 'first@example.com']);

        $this->assertTrue($user->is(User::findOr(1, fn () => 'callback result')));
        $this->assertSame('first@example.com', User::findOr(1, ['email'], fn () => 'callback result')->email);
        $this->assertArrayNotHasKey('name', User::findOr(1, ['email'], fn () => 'callback result')->getAttributes());
        $this->assertSame('callback result', User::findOr(2, fn () => 'callback result'));
        $this->assertSame('callback result', User::findOr(2, ['email'], fn () => 'callback result'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFindOrWithManyIdentifiersReturnsACollection(bool $useCollection): void
    {
        User::create(['id' => 1, 'email' => 'first@example.com']);
        User::create(['id' => 2, 'email' => 'second@example.com']);

        $ids = $useCollection ? new Collection([1, 2]) : [1, 2];
        $found = User::findOr($ids, fn () => 'callback result');

        $this->assertInstanceOf(Collection::class, $found);
        $this->assertSame([1, 2], $found->modelKeys());

        $found = User::findOr($ids, ['email'], fn () => 'callback result');

        $this->assertInstanceOf(Collection::class, $found);
        $this->assertSame(['first@example.com', 'second@example.com'], $found->pluck('email')->all());
        $this->assertArrayNotHasKey('name', $found->first()->getAttributes());

        $missing = $useCollection ? new Collection([1, 2, 3]) : [1, 2, 3];
        $this->assertSame('callback result', User::findOr($missing, fn () => 'callback result'));

        $empty = $useCollection ? new Collection : [];
        $found = User::findOr($empty, fn () => 'callback result');

        $this->assertInstanceOf(Collection::class, $found);
        $this->assertCount(0, $found);
    }

    public function testFindOrFailWithACollectionOfModelsReturnsTheModels(): void
    {
        User::create(['id' => 1, 'email' => 'first@example.com']);
        User::create(['id' => 2, 'email' => 'second@example.com']);

        $found = User::findOrFail(User::all());

        $this->assertInstanceOf(Collection::class, $found);
        $this->assertSame([1, 2], $found->modelKeys());
    }

    public function testFindWithModelsQueriesOnlyTheirKeys(): void
    {
        $first = Post::create(['id' => 1, 'user_id' => 3, 'name' => 'First']);
        $second = Post::create(['id' => 2, 'user_id' => 3, 'name' => 'Second']);
        Post::create(['id' => 3, 'user_id' => 1, 'name' => 'Third']);

        // Each model's user_id is another post's ID, so querying their attributes would also find post 3.
        $this->assertSame([1, 2], Post::find(Post::whereKey([1, 2])->get())->modelKeys());
        $this->assertSame([1, 2], Post::find([$first, $second])->modelKeys());
        $this->assertSame([3], Post::whereKeyNot(Post::whereKey([1, 2])->cursor())->pluck('id')->all());
    }

    public function testFindOrFailAndFindOrReadLazyIdsOnce(): void
    {
        User::create(['id' => 1, 'email' => 'first@example.com']);
        User::create(['id' => 2, 'email' => 'second@example.com']);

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

        $this->assertSame([1, 2], User::findOrFail($ids())->modelKeys());
        $this->assertSame([1, 2], User::findOr($ids(), fn (): string => 'missing')->modelKeys());
    }

    public function testDestroyAcceptsVariousIdentifierShapes(): void
    {
        foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $id) {
            User::create(['id' => $id, 'email' => "user{$id}@example.com"]);
        }

        $this->assertSame(3, User::destroy(1, 2, 3));
        $this->assertSame(1, User::destroy([4]));
        $this->assertSame(1, User::destroy(new BaseCollection([5])));
        $this->assertSame(2, User::destroy(new Collection([
            User::find(6),
            User::find(7),
        ])));

        $this->assertSame([8], User::pluck('id')->all());
    }

    public function testDestroyWithNoIdentifiersDeletesNothing(): void
    {
        User::create(['email' => 'taylorotwell@gmail.com']);

        $this->assertSame(0, User::destroy([]));
        $this->assertSame(1, User::count());
    }

    public function testDestroyDoesNotReadAMalformedIdentifierAsAnInteger(): void
    {
        User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);

        $this->assertSame(0, User::destroy('1 .0'));
        $this->assertSame(1, User::count());
    }

    public function testOnWriteConnectionFindsRecordsTheReplicaHasNotSeenYet(): void
    {
        $this->db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'read' => ['database' => ':memory:'],
            'write' => ['database' => ':memory:'],
        ], 'replicated');

        $connection = $this->connection('replicated');

        foreach ([$connection->getPdo(), $connection->getReadPdo()] as $pdo) {
            $pdo->exec('create table "users" ("id" integer primary key autoincrement not null, "email" varchar not null, "created_at" datetime null, "updated_at" datetime null)');
        }

        $connection->table('users')->insert(['email' => 'taylorotwell@gmail.com']);

        $this->assertNull(ReplicatedUser::find(1));
        $this->assertSame('taylorotwell@gmail.com', ReplicatedUser::onWriteConnection()->find(1)->email);
    }

    public function testIncrementAndDecrementAreScopedToTheModelKey(): void
    {
        $counter = Counter::create(['foo' => 2]);
        $other = Counter::create(['foo' => 2]);

        $counter->increment('foo', 3);

        $this->assertSame(5, $counter->foo);
        $this->assertFalse($counter->isDirty());
        $this->assertSame(5, $counter->fresh()->foo);
        $this->assertSame(2, $other->fresh()->foo);

        $counter->decrement('foo', 1);

        $this->assertSame(4, $counter->foo);
        $this->assertSame(4, $counter->fresh()->foo);
        $this->assertSame(2, $other->fresh()->foo);
    }

    public function testIncrementAndDecrementEachAreScopedToTheModelKey(): void
    {
        $counter = Counter::create(['foo' => 2, 'bar' => 5]);
        $other = Counter::create(['foo' => 2, 'bar' => 5]);

        $this->assertSame(1, $counter->incrementEach(['foo' => 1, 'bar' => 2]));

        $this->assertSame(3, $counter->foo);
        $this->assertSame(7, $counter->bar);
        $this->assertFalse($counter->isDirty());
        $this->assertSame(3, $counter->fresh()->foo);
        $this->assertSame(7, $counter->fresh()->bar);

        $this->assertSame(1, $counter->decrementEach(['foo' => 3, 'bar' => 2]));

        $this->assertSame(0, $counter->foo);
        $this->assertSame(5, $counter->bar);
        $this->assertSame(0, $counter->fresh()->foo);
        $this->assertSame(5, $counter->fresh()->bar);

        $this->assertSame(2, $other->fresh()->foo);
        $this->assertSame(5, $other->fresh()->bar);
    }

    public function testIncrementEachWithExtraColumns(): void
    {
        $counter = Counter::create(['foo' => 2]);

        $this->assertSame(1, $counter->incrementEach(['foo' => 5], ['name' => 'test']));

        $this->assertSame(7, $counter->foo);
        $this->assertSame('test', $counter->name);
        $this->assertSame('test', $counter->fresh()->name);
        $this->assertSame(7, $counter->fresh()->foo);
    }

    public function testUnsavedModelCannotIncrementEveryRow(): void
    {
        Counter::create(['foo' => 1]);
        Counter::create(['foo' => 2]);

        try {
            (new Counter)->incrementEach(['foo' => 1]);
            $this->fail('An unsaved model updated counters.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('query()->incrementEach(', $exception->getMessage());
        }

        $this->assertSame([1, 2], Counter::orderBy('id')->pluck('foo')->all());
    }

    public function testCanceledCreationDoesNotIncrementUnrelatedRows(): void
    {
        Counter::create(['foo' => 7]);
        Eloquent::setEventDispatcher(new Dispatcher);
        Counter::creating(static fn () => false);

        $counter = Counter::incrementOrCreate(['name' => 'missing'], 'foo');

        $this->assertFalse($counter->exists);
        $this->assertSame([7], Counter::pluck('foo')->all());
    }

    public function testRelatedWritesUseTheConnectionThatSelectedTheRows(): void
    {
        User::create(['id' => 1, 'email' => 'user@example.com']);
        User::on('second_connection')->create(['id' => 1, 'email' => 'other@example.com']);
        $user = new User(['id' => 1]);
        $friends = $user->friends();
        $posts = $user->posts();

        $this->db->getDatabaseManager()->usingConnection('second_connection', static function () use ($friends, $posts): void {
            $friends->firstOrCreate(['email' => 'other@example.com']);
            $posts->firstOrCreate(['name' => 'first']);
            $posts->forceCreate(['name' => 'second']);
            $posts->save(new Post(['name' => 'third']));
            $posts->make(['name' => 'fourth'])->save();
        });

        $this->assertSame(['other@example.com'], $friends->pluck('email')->all());
        $this->assertSame(['first', 'second', 'third', 'fourth'], $posts->orderBy('id')->pluck('name')->all());
        $this->assertSame(0, Post::on('second_connection')->count());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCreatedListenerSeesTheInsertConnection(bool $ignore): void
    {
        Eloquent::setEventDispatcher(new Dispatcher);
        $connection = null;
        User::created(static function (User $user) use (&$connection): void {
            $connection = $user->getConnectionName();
        });
        $user = new User(['email' => 'user@example.com']);

        $this->db->getDatabaseManager()->usingConnection(
            'second_connection',
            static fn () => $ignore ? $user->saveOrIgnore() : $user->save(),
        );

        $this->assertSame('second_connection', $connection);
    }

    public function testCanceledSavesCannotAttachAnExistingRowWithTheSameKey(): void
    {
        $user = User::create(['email' => 'user@example.com']);
        $other = User::create(['email' => 'other@example.com']);
        $friends = $user->friends();
        Eloquent::setEventDispatcher(new Dispatcher);
        User::creating(static fn (User $friend) => $friend->email !== 'blocked@example.com');
        $blocked = ['id' => $other->id, 'email' => 'blocked@example.com'];

        $this->assertFalse($friends->save(new User($blocked)));
        $this->assertFalse($friends->forceCreate($blocked)->exists);
        [$rejected, $created] = $friends->createMany([$blocked, ['email' => 'friend@example.com']]);

        $this->assertFalse($rejected->exists);
        $this->assertSame([$created->id], $friends->allRelatedIds()->all());
    }

    public function testIncrementAndDecrementFireModelEvents(): void
    {
        $counter = Counter::create(['foo' => 1]);
        $events = $this->recordEvents();

        $counter->increment('foo');
        $counter->decrement('foo');
        $counter->incrementEach(['foo' => 1]);
        $counter->decrementEach(['foo' => 1]);

        $this->assertSame([
            'eloquent.updating', 'eloquent.counterUpdated', 'eloquent.updated',
            'eloquent.updating', 'eloquent.counterUpdated', 'eloquent.updated',
            'eloquent.updating', 'eloquent.counterUpdated', 'eloquent.updated',
            'eloquent.updating', 'eloquent.counterUpdated', 'eloquent.updated',
        ], $events->getArrayCopy());
    }

    public function testQuietIncrementAndDecrementDoNotFireModelEvents(): void
    {
        $counter = Counter::create(['foo' => 4, 'bar' => 4]);
        $events = $this->recordEvents();

        $counter->incrementQuietly('foo', 1);
        $counter->decrementQuietly('foo', 2);
        $counter->incrementEachQuietly(['bar' => 1]);
        $counter->decrementEachQuietly(['bar' => 3]);

        $this->assertSame([], $events->getArrayCopy());
        $this->assertSame(3, $counter->foo);
        $this->assertSame(2, $counter->bar);
        $this->assertSame(3, $counter->fresh()->foo);
        $this->assertSame(2, $counter->fresh()->bar);
        $this->assertFalse($counter->isDirty());
    }

    public function testQuietIncrementAndDecrementWithExtraColumnsSyncTheStoredValues(): void
    {
        $counter = Counter::create(['foo' => 4, 'bar' => 4]);
        $events = $this->recordEvents();

        $counter->incrementQuietly('foo', 1, ['category' => 1]);

        $this->assertSame(5, $counter->foo);
        $this->assertSame(1, $counter->category);
        // Hypervel records extra values written by increments as original values.
        $this->assertFalse($counter->isDirty('category'));
        $this->assertFalse($counter->isDirty('foo'));

        $counter->decrementQuietly('foo', 1, ['category' => 2]);

        $this->assertSame(4, $counter->foo);
        $this->assertSame(2, $counter->category);
        $this->assertFalse($counter->isDirty());

        $counter->decrementEachQuietly(['bar' => 1], ['category' => 3]);

        $this->assertSame(3, $counter->bar);
        $this->assertSame(3, $counter->category);
        $this->assertFalse($counter->isDirty('category'));
        $this->assertSame([], $events->getArrayCopy());
    }

    public function testIncrementEachReturnsFalseWhenTheUpdatingEventIsCancelled(): void
    {
        $counter = Counter::create(['foo' => 1]);

        $events = new Dispatcher;
        $events->listen('eloquent.updating: ' . Counter::class, fn () => false);
        Eloquent::setEventDispatcher($events);

        $this->assertFalse($counter->incrementEach(['foo' => 1]));

        // Attributes are set before the event fires, matching increment() behavior.
        // The in-memory value changes but the database is not updated.
        $this->assertSame(2, $counter->foo);
        Eloquent::unsetEventDispatcher();
        $this->assertSame(1, $counter->fresh()->foo);
    }

    public function testUpdateOnlyWritesDirtyAttributesAndFiresEvents(): void
    {
        $counter = Counter::create(['foo' => 1, 'name' => 'taylor']);
        $events = $this->recordEvents();

        // Another process changes a column this model never touched...
        $this->connection()->table('counters')->where('id', $counter->id)->update(['foo' => 99]);

        $counter->name = 'abigail';

        $this->assertTrue($counter->save());
        $this->assertSame(['eloquent.saving', 'eloquent.updating', 'eloquent.updated', 'eloquent.saved'], $events->getArrayCopy());
        $this->assertSame('abigail', $counter->fresh()->name);
        $this->assertSame(99, $counter->fresh()->foo);
    }

    public function testUpdateUsesTheOriginalPrimaryKey(): void
    {
        $counter = Counter::create(['foo' => 1]);
        $originalKey = $counter->id;

        $counter->id = 100;
        $counter->foo = 2;

        $this->assertTrue($counter->save());
        $this->assertNull(Counter::find($originalKey));
        $this->assertSame(2, Counter::find(100)->foo);
    }

    public function testUpdateDoesNotOverrideExplicitTimestamps(): void
    {
        $counter = Counter::create(['foo' => 1]);

        $counter->created_at = '2020-01-01 00:00:00';
        $counter->updated_at = '2020-01-02 00:00:00';
        $counter->save();

        $counter = $counter->fresh();

        $this->assertSame('2020-01-01 00:00:00', $counter->created_at->toDateTimeString());
        $this->assertSame('2020-01-02 00:00:00', $counter->updated_at->toDateTimeString());
    }

    public function testUpdateWithoutTimestampsLeavesTheUpdatedAtColumnAlone(): void
    {
        $counter = Counter::create(['foo' => 1]);
        $counter->newQuery()->toBase()->update(['updated_at' => '2020-01-02 00:00:00']);
        $counter = $counter->fresh();

        $counter->timestamps = false;
        $counter->name = 'taylor';
        $counter->save();

        $this->assertSame('2020-01-02 00:00:00', $counter->fresh()->updated_at->toDateTimeString());
        $this->assertSame('taylor', $counter->fresh()->name);
    }

    public function testDeleteRemovesTheModelOnly(): void
    {
        $counter = Counter::create(['foo' => 1]);
        $other = Counter::create(['foo' => 2]);

        $counter->delete();

        $this->assertFalse($counter->exists);
        $this->assertNull(Counter::find($counter->id));
        $this->assertNotNull(Counter::find($other->id));
    }

    /**
     * Record model events without their model-class suffix.
     */
    protected function recordEvents(): ArrayObject
    {
        $log = new ArrayObject;
        $events = new Dispatcher;
        $events->listen('eloquent.*', function ($event) use ($log) {
            $name = strstr($event, ':', true);

            if (! in_array($name, ['eloquent.booting', 'eloquent.booted'])) {
                $log[] = $name;
            }
        });
        Eloquent::setEventDispatcher($events);

        return $log;
    }

    public function testConfiguredAttributesAreExcludedWhenReplicating(): void
    {
        $user = GeneratedUser::create([
            'first_name' => 'Taylor',
            'last_name' => 'Otwell',
        ]);

        $replica = $user->replicate();
        $replica->save();

        $this->assertSame(2, $replica->id);
        $this->assertSame('Taylor Otwell', $replica->name);

        $quietReplica = $user->replicateQuietly();
        $quietReplica->save();

        $this->assertSame(3, $quietReplica->id);
        $this->assertSame('Taylor Otwell', $quietReplica->name);
    }

    public function testRefreshedAttributesAreNotWrittenBackAfterIncrements(): void
    {
        $item = GeneratedTotal::create(['price' => 2, 'quantity' => 3, 'options' => ['color' => 'red']]);

        $this->assertSame(6, $item->summary->total);
        $item->options['size'] = 'large';

        $item->increment('quantity');

        $this->assertSame(8, $item->total);
        $this->assertSame(8, $item->summary->total);
        $this->assertTrue($item->wasChanged('total'));
        $this->assertFalse($item->isDirty('total'));
        $this->assertSame('large', $item->options['size']);

        $item->options['size'] = 'small';

        $item->incrementEach(['price' => 1, 'quantity' => 1]);

        $this->assertSame(15, $item->total);
        $this->assertSame(15, $item->summary->total);
        $this->assertFalse($item->isDirty('total'));
        $this->assertSame('small', $item->options['size']);

        $item->update(['note' => 'restocked']);

        $item = $item->fresh();

        $this->assertSame('restocked', $item->note);
        $this->assertSame(['color' => 'red', 'size' => 'small'], $item->options->getArrayCopy());
    }

    public function testIncrementsTrackTheValuesTheyStore(): void
    {
        $this->connection()->statement(
            'create trigger uppercase_generated_total_notes after update of note on generated_totals '
            . 'begin update generated_totals set note = upper(new.note) where id = new.id; end'
        );

        $item = IncrementedGeneratedTotal::create(['price' => 2, 'quantity' => 3]);
        $id = $item->id;

        $item->id = 50;
        $item->increment('quantity');

        $this->assertSame(8, $item->total);
        $this->assertTrue($item->isDirty('id'));
        $this->assertSame(4, GeneratedTotal::find($id)->quantity);

        $item->id = $id;
        IncrementedGeneratedTotal::$updatingKey = 61;
        $item->increment('quantity', 1, ['id' => 60, 'note' => 'restocked']);

        $this->assertSame(10, $item->total);
        $this->assertSame('RESTOCKED', $item->note);
        $this->assertFalse($item->isDirty('note'));
        $this->assertSame(60, $item->getOriginal('id'));
        $this->assertSame(60, $item->getChanges()['id']);
        $this->assertSame(61, $item->id);
        $this->assertNull(GeneratedTotal::find($id));

        $item->id = 60;
        $item->update(['price' => 3]);

        $this->assertSame(15, GeneratedTotal::find(60)->total);

        $item->incrementEach(['quantity' => 1], ['id' => 70]);

        $this->assertSame(18, $item->total);
        $this->assertFalse($item->isDirty());

        $item->update(['price' => 4]);

        $this->assertSame(24, GeneratedTotal::find(70)->total);
    }

    public function testRefreshedAttributesSelectKeylessPivotsByTheirStoredKeys(): void
    {
        $pivot = GeneratedMembership::fromAttributes(new GeneratedUser, [
            'user_id' => 1,
            'team_id' => 2,
            'price' => 2,
            'quantity' => 3,
        ], 'generated_memberships')->setPivotKeys('user_id', 'team_id');

        $pivot->save();

        $this->assertSame(6, $pivot->total);

        $pivot->update(['quantity' => 4]);

        $this->assertSame(8, $pivot->total);

        $pivot->increment('quantity', 1, ['team_id' => 3]);

        $this->assertSame(10, $pivot->total);
        $this->assertFalse($pivot->isDirty('team_id'));

        $pivot->update(['price' => 3]);

        $this->assertSame(15, $pivot->total);
    }

    public function testRefreshedAttributesReplaceCachedCastValuesAfterUpdate(): void
    {
        $item = GeneratedTotal::create(['price' => 2, 'quantity' => 3]);

        $this->assertSame(6, $item->summary->total);

        $item->update(['price' => 4]);

        $this->assertSame(12, $item->total);
        $this->assertSame(12, $item->summary->total);
        $this->assertFalse($item->isDirty());
    }

    public function testRefreshingAttributesOnlySelectsTheConfiguredColumns(): void
    {
        $retrieved = 0;

        GeneratedTotalWithPosts::retrieved(function () use (&$retrieved): void {
            ++$retrieved;
        });

        $item = GeneratedTotalWithPosts::create(['price' => 2, 'quantity' => 3]);

        $this->connection()->enableQueryLog();

        $item->update(['price' => 4]);

        $this->assertSame(12, $item->total);
        $this->assertSame(
            ['select "total" from "generated_totals" where "id" = ? limit 1'],
            array_slice(array_column($this->connection()->getQueryLog(), 'query'), 1)
        );
        $this->assertSame(0, $retrieved);
    }

    public function testBasicModelCollectionRetrieval(): void
    {
        User::insert([['id' => 1, 'email' => 'taylorotwell@gmail.com'], ['id' => 2, 'email' => 'abigailotwell@gmail.com']]);

        $models = User::oldest('id')->get();

        $this->assertCount(2, $models);
        $this->assertInstanceOf(Collection::class, $models);
        $this->assertInstanceOf(User::class, $models[0]);
        $this->assertInstanceOf(User::class, $models[1]);
        $this->assertSame('taylorotwell@gmail.com', $models[0]->email);
        $this->assertSame('abigailotwell@gmail.com', $models[1]->email);
    }

    public function testPaginatedModelCollectionRetrieval(): void
    {
        User::insert([
            ['id' => 1, 'email' => 'taylorotwell@gmail.com'],
            ['id' => 2, 'email' => 'abigailotwell@gmail.com'],
            ['id' => 3, 'email' => 'foo@gmail.com'],
        ]);

        Paginator::currentPageResolver(function () {
            return 1;
        });
        $models = User::oldest('id')->paginate(2);

        $this->assertCount(2, $models);
        $this->assertInstanceOf(LengthAwarePaginator::class, $models);
        $this->assertInstanceOf(User::class, $models[0]);
        $this->assertInstanceOf(User::class, $models[1]);
        $this->assertSame('taylorotwell@gmail.com', $models[0]->email);
        $this->assertSame('abigailotwell@gmail.com', $models[1]->email);

        Paginator::currentPageResolver(function () {
            return 2;
        });
        $models = User::oldest('id')->paginate(2);

        $this->assertCount(1, $models);
        $this->assertInstanceOf(LengthAwarePaginator::class, $models);
        $this->assertInstanceOf(User::class, $models[0]);
        $this->assertSame('foo@gmail.com', $models[0]->email);
    }

    public function testExplicitZeroPageDoesNotConsultResolver(): void
    {
        User::insert([
            ['id' => 1, 'email' => 'taylorotwell@gmail.com'],
            ['id' => 2, 'email' => 'abigailotwell@gmail.com'],
        ]);

        Paginator::currentPageResolver(fn () => 9);

        $paginator = User::oldest('id')->paginate(1, page: 0);
        $simplePaginator = User::oldest('id')->simplePaginate(1, page: 0);

        $this->assertSame(1, $paginator->currentPage());
        $this->assertSame(1, $paginator->first()->getKey());
        $this->assertSame(1, $simplePaginator->currentPage());
        $this->assertSame(1, $simplePaginator->first()->getKey());
    }

    public function testPaginatedModelCollectionRetrievalUsingCallablePerPage(): void
    {
        User::insert([
            ['id' => 1, 'email' => 'taylorotwell@gmail.com'],
            ['id' => 2, 'email' => 'abigailotwell@gmail.com'],
            ['id' => 3, 'email' => 'foo@gmail.com'],
        ]);

        Paginator::currentPageResolver(function () {
            return 1;
        });
        $models = User::oldest('id')->paginate(function ($total) {
            return $total <= 3 ? 3 : 2;
        });

        $this->assertCount(3, $models);
        $this->assertInstanceOf(LengthAwarePaginator::class, $models);
        $this->assertInstanceOf(User::class, $models[0]);
        $this->assertInstanceOf(User::class, $models[1]);
        $this->assertInstanceOf(User::class, $models[2]);
        $this->assertSame('taylorotwell@gmail.com', $models[0]->email);
        $this->assertSame('abigailotwell@gmail.com', $models[1]->email);
        $this->assertSame('foo@gmail.com', $models[2]->email);

        Paginator::currentPageResolver(function () {
            return 2;
        });
        $models = User::oldest('id')->paginate(function ($total) {
            return $total <= 3 ? 3 : 2;
        });

        $this->assertCount(0, $models);
        $this->assertInstanceOf(LengthAwarePaginator::class, $models);

        User::create(['id' => 4, 'email' => 'bar@gmail.com']);

        Paginator::currentPageResolver(function () {
            return 1;
        });
        $models = User::oldest('id')->paginate(function ($total) {
            return $total <= 3 ? 3 : 2;
        });

        $this->assertCount(2, $models);
        $this->assertInstanceOf(LengthAwarePaginator::class, $models);
        $this->assertInstanceOf(User::class, $models[0]);
        $this->assertInstanceOf(User::class, $models[1]);
        $this->assertSame('taylorotwell@gmail.com', $models[0]->email);
        $this->assertSame('abigailotwell@gmail.com', $models[1]->email);

        Paginator::currentPageResolver(function () {
            return 2;
        });
        $models = User::oldest('id')->paginate(function ($total) {
            return $total <= 3 ? 3 : 2;
        });

        $this->assertCount(2, $models);
        $this->assertInstanceOf(LengthAwarePaginator::class, $models);
        $this->assertInstanceOf(User::class, $models[0]);
        $this->assertInstanceOf(User::class, $models[1]);
        $this->assertSame('foo@gmail.com', $models[0]->email);
        $this->assertSame('bar@gmail.com', $models[1]->email);
    }

    public function testPaginatedModelCollectionRetrievalWhenNoElements(): void
    {
        Paginator::currentPageResolver(function () {
            return 1;
        });
        $models = User::oldest('id')->paginate(2);

        $this->assertCount(0, $models);
        $this->assertInstanceOf(LengthAwarePaginator::class, $models);

        Paginator::currentPageResolver(function () {
            return 2;
        });
        $models = User::oldest('id')->paginate(2);

        $this->assertCount(0, $models);
    }

    public function testPaginatedModelCollectionRetrievalWhenNoElementsAndDefaultPerPage(): void
    {
        $models = User::oldest('id')->paginate();

        $this->assertCount(0, $models);
        $this->assertInstanceOf(LengthAwarePaginator::class, $models);
    }

    public function testCountForPaginationWithGrouping(): void
    {
        User::insert([
            ['id' => 1, 'email' => 'taylorotwell@gmail.com'],
            ['id' => 2, 'email' => 'abigailotwell@gmail.com'],
            ['id' => 3, 'email' => 'foo@gmail.com'],
            ['id' => 4, 'email' => 'foo@gmail.com'],
        ]);

        $query = User::groupBy('email')->getQuery();

        $this->assertEquals(3, $query->getCountForPagination());
    }

    public function testCountForPaginationWithGroupingAndSubSelects(): void
    {
        User::insert([
            ['id' => 1, 'email' => 'taylorotwell@gmail.com'],
            ['id' => 2, 'email' => 'abigailotwell@gmail.com'],
            ['id' => 3, 'email' => 'foo@gmail.com'],
            ['id' => 4, 'email' => 'foo@gmail.com'],
        ]);
        $user1 = User::find(1);

        $user1->friends()->create(['id' => 5, 'email' => 'friend@gmail.com']);

        $query = User::select([
            'id',
            'friends_count' => User::whereColumn('friend_id', 'user_id')->count(),
        ])->groupBy('email')->getQuery();

        $this->assertEquals(4, $query->getCountForPagination());
    }

    public function testCursorPaginatedModelCollectionRetrieval(): void
    {
        User::insert([
            ['id' => 1, 'email' => 'taylorotwell@gmail.com'],
            $secondParams = ['id' => 2, 'email' => 'abigailotwell@gmail.com'],
            ['id' => 3, 'email' => 'foo@gmail.com'],
        ]);

        CursorPaginator::currentCursorResolver(function () {
            return null;
        });
        $models = User::oldest('id')->cursorPaginate(2);

        $this->assertCount(2, $models);
        $this->assertInstanceOf(CursorPaginator::class, $models);
        $this->assertInstanceOf(User::class, $models[0]);
        $this->assertInstanceOf(User::class, $models[1]);
        $this->assertSame('taylorotwell@gmail.com', $models[0]->email);
        $this->assertSame('abigailotwell@gmail.com', $models[1]->email);
        $this->assertTrue($models->hasMorePages());
        $this->assertTrue($models->hasPages());

        CursorPaginator::currentCursorResolver(function () use ($secondParams) {
            return new Cursor($secondParams);
        });
        $models = User::oldest('id')->cursorPaginate(2);

        $this->assertCount(1, $models);
        $this->assertInstanceOf(CursorPaginator::class, $models);
        $this->assertInstanceOf(User::class, $models[0]);
        $this->assertSame('foo@gmail.com', $models[0]->email);
        $this->assertFalse($models->hasMorePages());
        $this->assertTrue($models->hasPages());
    }

    public function testPreviousCursorPaginatedModelCollectionRetrieval(): void
    {
        User::insert([
            ['id' => 1, 'email' => 'taylorotwell@gmail.com'],
            ['id' => 2, 'email' => 'abigailotwell@gmail.com'],
            $thirdParams = ['id' => 3, 'email' => 'foo@gmail.com'],
        ]);

        CursorPaginator::currentCursorResolver(function () use ($thirdParams) {
            return new Cursor($thirdParams, false);
        });
        $models = User::oldest('id')->cursorPaginate(2);

        $this->assertCount(2, $models);
        $this->assertInstanceOf(CursorPaginator::class, $models);
        $this->assertInstanceOf(User::class, $models[0]);
        $this->assertInstanceOf(User::class, $models[1]);
        $this->assertSame('taylorotwell@gmail.com', $models[0]->email);
        $this->assertSame('abigailotwell@gmail.com', $models[1]->email);
        $this->assertTrue($models->hasMorePages());
        $this->assertTrue($models->hasPages());
    }

    public function testCursorPaginatedModelCollectionRetrievalWhenNoElements(): void
    {
        CursorPaginator::currentCursorResolver(function () {
            return null;
        });
        $models = User::oldest('id')->cursorPaginate(2);

        $this->assertCount(0, $models);
        $this->assertInstanceOf(CursorPaginator::class, $models);

        Paginator::currentPageResolver(function () {
            return new Cursor(['id' => 1]);
        });
        $models = User::oldest('id')->cursorPaginate(2);

        $this->assertCount(0, $models);
    }

    public function testCursorPaginatedModelCollectionRetrievalWhenNoElementsAndDefaultPerPage(): void
    {
        $models = User::oldest('id')->cursorPaginate();

        $this->assertCount(0, $models);
        $this->assertInstanceOf(CursorPaginator::class, $models);
    }

    public function testFirstOrNew(): void
    {
        $user1 = User::firstOrNew(
            ['name' => 'Dries Vints'],
            ['name' => 'Nuno Maduro']
        );

        $this->assertSame('Nuno Maduro', $user1->name);
    }

    public function testFirstOrCreate(): void
    {
        $user1 = User::firstOrCreate(['email' => 'taylorotwell@gmail.com']);

        $this->assertSame('taylorotwell@gmail.com', $user1->email);
        $this->assertNull($user1->name);

        $user2 = User::firstOrCreate(
            ['email' => 'taylorotwell@gmail.com'],
            ['name' => 'Taylor Otwell']
        );

        $this->assertEquals($user1->id, $user2->id);
        $this->assertSame('taylorotwell@gmail.com', $user2->email);
        $this->assertNull($user2->name);

        $user3 = User::firstOrCreate(
            ['email' => 'abigailotwell@gmail.com'],
            ['name' => 'Abigail Otwell']
        );

        $this->assertNotEquals($user3->id, $user1->id);
        $this->assertSame('abigailotwell@gmail.com', $user3->email);
        $this->assertSame('Abigail Otwell', $user3->name);

        $user4 = User::firstOrCreate(
            ['name' => 'Dries Vints'],
            ['name' => 'Nuno Maduro', 'email' => 'nuno@laravel.com']
        );

        $this->assertSame('Nuno Maduro', $user4->name);
    }

    public function testCreateOrFirst(): void
    {
        $user1 = UniqueUser::createOrFirst(['email' => 'taylorotwell@gmail.com']);

        $this->assertSame('taylorotwell@gmail.com', $user1->email);
        $this->assertNull($user1->name);

        $user2 = UniqueUser::createOrFirst(
            ['email' => 'taylorotwell@gmail.com'],
            ['name' => 'Taylor Otwell']
        );

        $this->assertEquals($user1->id, $user2->id);
        $this->assertSame('taylorotwell@gmail.com', $user2->email);
        $this->assertNull($user2->name);

        $user3 = UniqueUser::createOrFirst(
            ['email' => 'abigailotwell@gmail.com'],
            ['name' => 'Abigail Otwell']
        );

        $this->assertNotEquals($user3->id, $user1->id);
        $this->assertSame('abigailotwell@gmail.com', $user3->email);
        $this->assertSame('Abigail Otwell', $user3->name);

        $user4 = UniqueUser::createOrFirst(
            ['name' => 'Dries Vints'],
            ['name' => 'Nuno Maduro', 'email' => 'nuno@laravel.com']
        );

        $this->assertSame('Nuno Maduro', $user4->name);
    }

    public function testCreateOrFirstNonAttributeFieldViolation(): void
    {
        // 'email' and 'screen_name' are unique and independent of each other.
        UniqueUser::create([
            'email' => 'taylorotwell+foo@gmail.com',
            'screen_name' => '@taylorotwell',
        ]);

        $this->expectException(UniqueConstraintViolationException::class);

        // Although 'email' is expected to be unique and is passed as $attributes,
        // if the 'screen_name' attribute listed in non-unique $values causes a violation,
        // a UniqueConstraintViolationException should be thrown.
        UniqueUser::createOrFirst(
            ['email' => 'taylorotwell+bar@gmail.com'],
            [
                'screen_name' => '@taylorotwell',
            ]
        );
    }

    public function testCreateOrFirstWithinTransaction(): void
    {
        $user1 = UniqueUser::create(['email' => 'taylorotwell@gmail.com']);

        DB::transaction(function () use ($user1) {
            $user2 = UniqueUser::createOrFirst(
                ['email' => 'taylorotwell@gmail.com'],
                ['name' => 'Taylor Otwell']
            );

            $this->assertEquals($user1->id, $user2->id);
            $this->assertSame('taylorotwell@gmail.com', $user2->email);
            $this->assertNull($user2->name);
        });
    }

    public function testUpdateOrCreate(): void
    {
        $user1 = User::create(['email' => 'taylorotwell@gmail.com']);

        $user2 = User::updateOrCreate(
            ['email' => 'taylorotwell@gmail.com'],
            ['name' => 'Taylor Otwell']
        );

        $this->assertEquals($user1->id, $user2->id);
        $this->assertSame('taylorotwell@gmail.com', $user2->email);
        $this->assertSame('Taylor Otwell', $user2->name);

        $user3 = User::updateOrCreate(
            ['email' => 'themsaid@gmail.com'],
            ['name' => 'Mohamed Said']
        );

        $this->assertSame('Mohamed Said', $user3->name);
        $this->assertEquals(2, User::count());
    }

    public function testUpdateOrCreateOnDifferentConnection(): void
    {
        User::create(['email' => 'taylorotwell@gmail.com']);

        User::on('second_connection')->updateOrCreate(
            ['email' => 'taylorotwell@gmail.com'],
            ['name' => 'Taylor Otwell']
        );

        User::on('second_connection')->updateOrCreate(
            ['email' => 'themsaid@gmail.com'],
            ['name' => 'Mohamed Said']
        );

        $this->assertEquals(1, User::count());
        $this->assertEquals(2, User::on('second_connection')->count());
    }

    public function testCheckAndCreateMethodsOnMultiConnections(): void
    {
        User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        User::on('second_connection')->find(
            User::on('second_connection')->insert(['id' => 2, 'email' => 'themsaid@gmail.com'])
        );

        $user1 = User::on('second_connection')->findOrNew(1);
        $user2 = User::on('second_connection')->findOrNew(2);
        $this->assertFalse($user1->exists);
        $this->assertTrue($user2->exists);
        $this->assertSame('second_connection', $user1->getConnectionName());
        $this->assertSame('second_connection', $user2->getConnectionName());

        $user1 = User::on('second_connection')->firstOrNew(['email' => 'taylorotwell@gmail.com']);
        $user2 = User::on('second_connection')->firstOrNew(['email' => 'themsaid@gmail.com']);
        $this->assertFalse($user1->exists);
        $this->assertTrue($user2->exists);
        $this->assertSame('second_connection', $user1->getConnectionName());
        $this->assertSame('second_connection', $user2->getConnectionName());

        $this->assertEquals(1, User::on('second_connection')->count());
        $user1 = User::on('second_connection')->firstOrCreate(['email' => 'taylorotwell@gmail.com']);
        $user2 = User::on('second_connection')->firstOrCreate(['email' => 'themsaid@gmail.com']);
        $this->assertSame('second_connection', $user1->getConnectionName());
        $this->assertSame('second_connection', $user2->getConnectionName());
        $this->assertEquals(2, User::on('second_connection')->count());
    }

    public function testCreatingModelWithEmptyAttributes(): void
    {
        Eloquent::setEventDispatcher(new Dispatcher);
        NonIncrementing::saved(fn () => $this->fail('An empty insert fired the saved event.'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('non-incrementing model without attributes');
        NonIncrementing::create([]);
    }

    public function testChunk(): void
    {
        User::insert([
            ['name' => 'First', 'email' => 'first@example.com'],
            ['name' => 'Second', 'email' => 'second@example.com'],
            ['name' => 'Third', 'email' => 'third@example.com'],
        ]);

        $chunks = 0;

        User::query()->orderBy('id', 'asc')->chunk(2, function (Collection $users, $page) use (&$chunks) {
            if ($page == 1) {
                $this->assertCount(2, $users);
                $this->assertSame('First', $users[0]->name);
                $this->assertSame('Second', $users[1]->name);
            } else {
                $this->assertCount(1, $users);
                $this->assertSame('Third', $users[0]->name);
            }

            ++$chunks;
        });

        $this->assertEquals(2, $chunks);
    }

    public function testChunksWithLimitsWhereLimitIsLessThanTotal(): void
    {
        User::insert([
            ['name' => 'First', 'email' => 'first@example.com'],
            ['name' => 'Second', 'email' => 'second@example.com'],
            ['name' => 'Third', 'email' => 'third@example.com'],
        ]);

        $chunks = 0;

        User::query()->orderBy('id', 'asc')->limit(2)->chunk(2, function (Collection $users, $page) use (&$chunks) {
            if ($page == 1) {
                $this->assertCount(2, $users);
                $this->assertSame('First', $users[0]->name);
                $this->assertSame('Second', $users[1]->name);
            } else {
                $this->fail('Should only have had one page.');
            }

            ++$chunks;
        });

        $this->assertEquals(1, $chunks);
    }

    public function testChunksWithLimitsWhereLimitIsMoreThanTotal(): void
    {
        User::insert([
            ['name' => 'First', 'email' => 'first@example.com'],
            ['name' => 'Second', 'email' => 'second@example.com'],
            ['name' => 'Third', 'email' => 'third@example.com'],
        ]);

        $chunks = 0;

        User::query()->orderBy('id', 'asc')->limit(10)->chunk(2, function (Collection $users, $page) use (&$chunks) {
            if ($page == 1) {
                $this->assertCount(2, $users);
                $this->assertSame('First', $users[0]->name);
                $this->assertSame('Second', $users[1]->name);
            } elseif ($page === 2) {
                $this->assertCount(1, $users);
                $this->assertSame('Third', $users[0]->name);
            } else {
                $this->fail('Should have had two pages.');
            }

            ++$chunks;
        });

        $this->assertEquals(2, $chunks);
    }

    public function testChunksWithOffset(): void
    {
        User::insert([
            ['name' => 'First', 'email' => 'first@example.com'],
            ['name' => 'Second', 'email' => 'second@example.com'],
            ['name' => 'Third', 'email' => 'third@example.com'],
        ]);

        $chunks = 0;

        User::query()->orderBy('id', 'asc')->offset(1)->chunk(2, function (Collection $users, $page) use (&$chunks) {
            if ($page == 1) {
                $this->assertCount(2, $users);
                $this->assertSame('Second', $users[0]->name);
                $this->assertSame('Third', $users[1]->name);
            } else {
                $this->fail('Should only have had one page.');
            }

            ++$chunks;
        });

        $this->assertEquals(1, $chunks);
    }

    public function testChunksWithOffsetWhereMoreThanTotal(): void
    {
        User::insert([
            ['name' => 'First', 'email' => 'first@example.com'],
            ['name' => 'Second', 'email' => 'second@example.com'],
            ['name' => 'Third', 'email' => 'third@example.com'],
        ]);

        $chunks = 0;

        User::query()->orderBy('id', 'asc')->offset(3)->chunk(2, function () use (&$chunks) {
            ++$chunks;
        });

        $this->assertEquals(0, $chunks);
    }

    public function testChunksWithLimitsAndOffsets(): void
    {
        User::insert([
            ['name' => 'First', 'email' => 'first@example.com'],
            ['name' => 'Second', 'email' => 'second@example.com'],
            ['name' => 'Third', 'email' => 'third@example.com'],
            ['name' => 'Fourth', 'email' => 'fourth@example.com'],
            ['name' => 'Fifth', 'email' => 'fifth@example.com'],
            ['name' => 'Sixth', 'email' => 'sixth@example.com'],
            ['name' => 'Seventh', 'email' => 'seventh@example.com'],
        ]);

        $chunks = 0;

        User::query()->orderBy('id', 'asc')->offset(2)->limit(3)->chunk(2, function (Collection $users, $page) use (&$chunks) {
            if ($page == 1) {
                $this->assertCount(2, $users);
                $this->assertSame('Third', $users[0]->name);
                $this->assertSame('Fourth', $users[1]->name);
            } elseif ($page == 2) {
                $this->assertCount(1, $users);
                $this->assertSame('Fifth', $users[0]->name);
            } else {
                $this->fail('Should only have had two pages.');
            }

            ++$chunks;
        });

        $this->assertEquals(2, $chunks);
    }

    public function testChunkByIdWithLimits(): void
    {
        User::insert([
            ['name' => 'First', 'email' => 'first@example.com'],
            ['name' => 'Second', 'email' => 'second@example.com'],
            ['name' => 'Third', 'email' => 'third@example.com'],
        ]);

        $chunks = 0;

        User::query()->limit(2)->chunkById(2, function (Collection $users, $page) use (&$chunks) {
            if ($page == 1) {
                $this->assertCount(2, $users);
                $this->assertSame('First', $users[0]->name);
                $this->assertSame('Second', $users[1]->name);
            } else {
                $this->fail('Should only have had one page.');
            }

            ++$chunks;
        });

        $this->assertEquals(1, $chunks);
    }

    public function testChunkByIdWithOffsets(): void
    {
        User::insert([
            ['name' => 'First', 'email' => 'first@example.com'],
            ['name' => 'Second', 'email' => 'second@example.com'],
            ['name' => 'Third', 'email' => 'third@example.com'],
        ]);

        $chunks = 0;

        User::query()->offset(1)->chunkById(2, function (Collection $users, $page) use (&$chunks) {
            if ($page == 1) {
                $this->assertCount(2, $users);
                $this->assertSame('Second', $users[0]->name);
                $this->assertSame('Third', $users[1]->name);
            } else {
                $this->fail('Should only have had one page.');
            }

            ++$chunks;
        });

        $this->assertEquals(1, $chunks);
    }

    public function testChunkByIdWithLimitsAndOffsets(): void
    {
        User::insert([
            ['name' => 'First', 'email' => 'first@example.com'],
            ['name' => 'Second', 'email' => 'second@example.com'],
            ['name' => 'Third', 'email' => 'third@example.com'],
            ['name' => 'Fourth', 'email' => 'fourth@example.com'],
            ['name' => 'Fifth', 'email' => 'fifth@example.com'],
            ['name' => 'Sixth', 'email' => 'sixth@example.com'],
            ['name' => 'Seventh', 'email' => 'seventh@example.com'],
        ]);

        $chunks = 0;

        User::query()->offset(2)->limit(3)->chunkById(2, function (Collection $users, $page) use (&$chunks) {
            if ($page == 1) {
                $this->assertCount(2, $users);
                $this->assertSame('Third', $users[0]->name);
                $this->assertSame('Fourth', $users[1]->name);
            } elseif ($page == 2) {
                $this->assertCount(1, $users);
                $this->assertSame('Fifth', $users[0]->name);
            } else {
                $this->fail('Should only have had two pages.');
            }

            ++$chunks;
        });

        $this->assertEquals(2, $chunks);
    }

    public function testLazyWithLimits(): void
    {
        User::insert([
            ['name' => 'First', 'email' => 'first@example.com'],
            ['name' => 'Second', 'email' => 'second@example.com'],
            ['name' => 'Third', 'email' => 'third@example.com'],
        ]);

        DB::enableQueryLog();

        $users = User::query()->orderBy('id', 'asc')->limit(2)->lazy(2);

        $this->assertSame(['First', 'Second'], $users->pluck('name')->all());
        $this->assertCount(1, DB::getQueryLog());
    }

    public function testLazyWithLimitsAndOffsets(): void
    {
        User::insert([
            ['name' => 'First', 'email' => 'first@example.com'],
            ['name' => 'Second', 'email' => 'second@example.com'],
            ['name' => 'Third', 'email' => 'third@example.com'],
            ['name' => 'Fourth', 'email' => 'fourth@example.com'],
            ['name' => 'Fifth', 'email' => 'fifth@example.com'],
            ['name' => 'Sixth', 'email' => 'sixth@example.com'],
            ['name' => 'Seventh', 'email' => 'seventh@example.com'],
        ]);

        $users = User::query()->orderBy('id', 'asc')->offset(2)->limit(3)->lazy(2);

        $this->assertSame(['Third', 'Fourth', 'Fifth'], $users->pluck('name')->all());
    }

    public function testLazyByIdWithLimits(): void
    {
        User::insert([
            ['name' => 'First', 'email' => 'first@example.com'],
            ['name' => 'Second', 'email' => 'second@example.com'],
            ['name' => 'Third', 'email' => 'third@example.com'],
        ]);

        DB::enableQueryLog();

        $users = User::query()->limit(2)->lazyById(2);

        $this->assertSame(['First', 'Second'], $users->pluck('name')->all());
        $this->assertCount(1, DB::getQueryLog());
    }

    public function testLazyByIdWithLimitsAndOffsets(): void
    {
        User::insert([
            ['name' => 'First', 'email' => 'first@example.com'],
            ['name' => 'Second', 'email' => 'second@example.com'],
            ['name' => 'Third', 'email' => 'third@example.com'],
            ['name' => 'Fourth', 'email' => 'fourth@example.com'],
            ['name' => 'Fifth', 'email' => 'fifth@example.com'],
            ['name' => 'Sixth', 'email' => 'sixth@example.com'],
            ['name' => 'Seventh', 'email' => 'seventh@example.com'],
        ]);

        $users = User::query()->offset(2)->limit(3)->lazyById(2);

        $this->assertSame(['Third', 'Fourth', 'Fifth'], $users->pluck('name')->all());

        $users = User::query()->offset(2)->limit(3)->lazyByIdDesc(2);

        $this->assertSame(['Fifth', 'Fourth', 'Third'], $users->pluck('name')->all());
    }

    public function testChunkByIdWithNonIncrementingKey(): void
    {
        NonIncrementingSecond::insert([
            ['name' => ' First'],
            ['name' => ' Second'],
            ['name' => ' Third'],
        ]);

        $i = 0;
        NonIncrementingSecond::query()->chunkById(2, function (Collection $users) use (&$i) {
            if (! $i) {
                $this->assertSame(' First', $users[0]->name);
                $this->assertSame(' Second', $users[1]->name);
            } else {
                $this->assertSame(' Third', $users[0]->name);
            }
            ++$i;
        }, 'name');
        $this->assertEquals(2, $i);
    }

    public function testEachByIdWithNonIncrementingKey(): void
    {
        NonIncrementingSecond::insert([
            ['name' => ' First'],
            ['name' => ' Second'],
            ['name' => ' Third'],
        ]);

        $users = [];
        NonIncrementingSecond::query()->eachById(
            function (NonIncrementingSecond $user, $i) use (&$users) {
                $users[] = [$user->name, $i];
            },
            2,
            'name'
        );
        $this->assertSame([[' First', 0], [' Second', 1], [' Third', 2]], $users);
    }

    public function testPluck(): void
    {
        User::insert([
            ['id' => 1, 'email' => 'taylorotwell@gmail.com'],
            ['id' => 2, 'email' => 'abigailotwell@gmail.com'],
        ]);

        $simple = User::oldest('id')->pluck('users.email')->all();
        $keyed = User::oldest('id')->pluck('users.email', 'users.id')->all();

        $this->assertEquals(['taylorotwell@gmail.com', 'abigailotwell@gmail.com'], $simple);
        $this->assertEquals([1 => 'taylorotwell@gmail.com', 2 => 'abigailotwell@gmail.com'], $keyed);
    }

    public function testPluckWithJoin(): void
    {
        $user1 = User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $user2 = User::create(['id' => 2, 'email' => 'abigailotwell@gmail.com']);

        $user2->posts()->create(['id' => 1, 'name' => 'First post']);
        $user1->posts()->create(['id' => 2, 'name' => 'Second post']);

        $query = User::join('posts', 'users.id', '=', 'posts.user_id');

        $this->assertEquals([1 => 'First post', 2 => 'Second post'], $query->pluck('posts.name', 'posts.id')->all());
        $this->assertEquals([2 => 'First post', 1 => 'Second post'], $query->pluck('posts.name', 'users.id')->all());
        $this->assertEquals(['abigailotwell@gmail.com' => 'First post', 'taylorotwell@gmail.com' => 'Second post'], $query->pluck('posts.name', 'users.email AS user_email')->all());
    }

    public function testPluckWithColumnNameContainingASpace(): void
    {
        UserWithSpaceInColumnName::insert([
            ['id' => 1, 'email address' => 'taylorotwell@gmail.com'],
            ['id' => 2, 'email address' => 'abigailotwell@gmail.com'],
        ]);

        $simple = UserWithSpaceInColumnName::oldest('id')->pluck('users_with_space_in_column_name.email address')->all();
        $keyed = UserWithSpaceInColumnName::oldest('id')->pluck('email address', 'id')->all();

        $this->assertEquals(['taylorotwell@gmail.com', 'abigailotwell@gmail.com'], $simple);
        $this->assertEquals([1 => 'taylorotwell@gmail.com', 2 => 'abigailotwell@gmail.com'], $keyed);
    }

    public function testModelKeys(): void
    {
        User::insert([
            ['id' => 1, 'email' => 'taylorotwell@gmail.com'],
            ['id' => 2, 'email' => 'abigailotwell@gmail.com'],
        ]);

        $this->assertSame([1, 2], User::oldest('id')->modelKeys());
    }

    public function testModelKeysWithCastPrimaryKey(): void
    {
        UserWithStringCastId::insert([
            ['id' => 1, 'email' => 'taylorotwell@gmail.com'],
            ['id' => 2, 'email' => 'abigailotwell@gmail.com'],
        ]);

        $this->assertSame(['1', '2'], UserWithStringCastId::oldest('id')->modelKeys());
        $this->assertSame(['1', '2'], UserWithStringCastId::orderBy('id')->pluck('main.users.id')->all());

        $query = UserWithStringCastId::query()->from('users', 'authors');
        $this->assertSame(['2'], (clone $query)->whereKeyNot([1])->modelKeys());
        $this->assertSame(['1', '2'], $query->lazy(1)->pluck('id')->all());
    }

    public function testPluckDoesNotCastAJoinedTableWithASimilarName(): void
    {
        User::create(['id' => 1, 'email' => 'author@example.com']);

        $ids = UserWithStringCastId::query()
            ->join('users as other_users', 'other_users.id', '=', 'users.id')
            ->pluck('other_users.id');

        $this->assertSame([1], $ids->all());
    }

    public function testModelKeysWithCustomPrimaryKey(): void
    {
        UniqueUserWithCustomKey::insert([
            ['screen_name' => 'first', 'email' => 'taylorotwell@gmail.com'],
            ['screen_name' => 'second', 'email' => 'abigailotwell@gmail.com'],
        ]);

        $this->assertSame(['first', 'second'], UniqueUserWithCustomKey::orderBy('screen_name')->modelKeys());
    }

    public function testModelKeysWithQueryConstraints(): void
    {
        User::insert([
            ['id' => 1, 'email' => 'taylorotwell@gmail.com'],
            ['id' => 2, 'email' => 'abigailotwell@gmail.com'],
            ['id' => 3, 'email' => 'foo@gmail.com'],
        ]);

        $this->assertSame([2, 3], User::where('id', '>', 1)->oldest('id')->modelKeys());
        $this->assertSame([1], User::oldest('id')->take(1)->modelKeys());
    }

    public function testModelKeysWithRelationshipAndJoin(): void
    {
        $user1 = User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $user2 = User::create(['id' => 2, 'email' => 'abigailotwell@gmail.com']);

        $user1->posts()->create(['id' => 1, 'name' => 'First post']);
        $user1->posts()->create(['id' => 2, 'name' => 'Second post']);
        $user2->posts()->create(['id' => 3, 'name' => 'Third post']);

        $this->assertSame([1, 2], $user1->posts()->oldest('id')->modelKeys());

        $join = User::join('posts', 'users.id', '=', 'posts.user_id')->where('users.id', 1);

        $this->assertSame([1, 1], $join->modelKeys());
    }

    public function testFindOrFail(): void
    {
        User::insert([
            ['id' => 1, 'email' => 'taylorotwell@gmail.com'],
            ['id' => 2, 'email' => 'abigailotwell@gmail.com'],
        ]);

        $single = User::findOrFail(1);
        $multiple = User::findOrFail([1, 2]);

        $this->assertInstanceOf(User::class, $single);
        $this->assertSame('taylorotwell@gmail.com', $single->email);
        $this->assertInstanceOf(Collection::class, $multiple);
        $this->assertInstanceOf(User::class, $multiple[0]);
        $this->assertInstanceOf(User::class, $multiple[1]);
    }

    public function testFindOrFailComparesDistinctKeys(): void
    {
        User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        Post::insert([['user_id' => 1, 'name' => 'First'], ['user_id' => 1, 'name' => 'Second']]);

        $query = User::join('posts', 'users.id', '=', 'posts.user_id')->select('users.*');

        $this->assertSame([1], User::findOrFail([1, '01'])->modelKeys());
        $this->assertSame([1, 1], (clone $query)->findOrFail([1])->modelKeys());

        $this->expectExceptionObject((new ModelNotFoundException)->setModel(User::class, [2]));

        $query->findOrFail([1, 2]);
    }

    public function testFindOrFailWithoutSelectingTheKeyThrowsModelNotFoundException(): void
    {
        User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);

        $this->assertSame('taylorotwell@gmail.com', User::findOrFail([1], ['email'])->sole()->email);

        $this->expectExceptionObject((new ModelNotFoundException)->setModel(User::class, [1, 2]));

        User::findOrFail([1, 2], ['email']);
    }

    public function testFindOrAndFindOrFailWithBackedEnumIds(): void
    {
        User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        User::create(['id' => 2, 'email' => 'abigailotwell@gmail.com']);

        $this->assertCount(2, User::findOr([EloquentTestUserId::One, EloquentTestUserId::Two], fn (): string => 'missing'));
        $this->assertSame('missing', User::findOr([EloquentTestUserId::One, EloquentTestUserId::Three], fn (): string => 'missing'));
        $this->assertCount(2, User::findOrFail([EloquentTestUserId::One, EloquentTestUserId::Two]));

        $this->expectException(ModelNotFoundException::class);

        User::findOrFail([EloquentTestUserId::One, EloquentTestUserId::Three]);
    }

    public function testFindOrFailWithSingleIdThrowsModelNotFoundException(): void
    {
        $this->expectExceptionObject(
            (new ModelNotFoundException)->setModel(User::class, [1]),
        );

        User::findOrFail(1);
    }

    public function testFindOrFailWithMultipleIdsThrowsModelNotFoundException(): void
    {
        $this->expectExceptionObject(
            (new ModelNotFoundException)->setModel(User::class, [2, 3]),
        );

        User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        User::findOrFail([1, 2, 3]);
    }

    public function testFindOrFailWithMultipleIdsUsingCollectionThrowsModelNotFoundException(): void
    {
        $this->expectExceptionObject(
            (new ModelNotFoundException)->setModel(User::class, [2, 3]),
        );

        User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        User::findOrFail(new Collection([1, 1, 2, 3]));
    }

    public function testBelongsToManyFindOrFailAndFindOrWithEnumIds(): void
    {
        $user = User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        User::create(['id' => 5, 'email' => 'first@example.com']);
        User::create(['id' => 6, 'email' => 'second@example.com']);
        $user->friends()->attach([5, 6]);

        $ids = [Bar::Foo, 6, Bar::Foo, 5];

        foreach ([$ids, new Collection($ids)] as $ids) {
            $this->assertEqualsCanonicalizing([5, 6], $user->friends()->findOrFail($ids)->modelKeys());
            $this->assertEqualsCanonicalizing([5, 6], $user->friends()->findOr($ids, fn (): never => $this->fail('Unexpected callback.'))->modelKeys());
        }

        $user->friends()->detach(5);

        foreach ([[Bar::Foo, 6], new Collection([Bar::Foo, 6])] as $ids) {
            $this->assertSame('missing', $user->friends()->findOr($ids, fn (): string => 'missing'));

            try {
                $user->friends()->findOrFail($ids);
                $this->fail('Expected ModelNotFoundException was not thrown.');
            } catch (ModelNotFoundException $exception) {
                $this->assertSame(User::class, $exception->getModel());
                $this->assertSame([5, 6], $exception->getIds());
            }
        }
    }

    public function testOneToOneRelationship(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $user->post()->create(['name' => 'First Post']);

        $post = $user->post;
        $user = $post->user;

        $this->assertTrue(isset($user->post->name));
        $this->assertInstanceOf(User::class, $user);
        $this->assertInstanceOf(Post::class, $post);
        $this->assertSame('taylorotwell@gmail.com', $user->email);
        $this->assertSame('First Post', $post->name);
    }

    public function testIssetLoadsInRelationshipIfItIsntLoadedAlready(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $user->post()->create(['name' => 'First Post']);

        $this->assertTrue(isset($user->post->name));
    }

    public function testOneToManyRelationship(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $user->posts()->create(['name' => 'First Post']);
        $user->posts()->create(['name' => 'Second Post']);

        $posts = $user->posts;
        $post2 = $user->posts()->where('name', 'Second Post')->first();

        $this->assertInstanceOf(Collection::class, $posts);
        $this->assertCount(2, $posts);
        $this->assertInstanceOf(Post::class, $posts[0]);
        $this->assertInstanceOf(Post::class, $posts[1]);
        $this->assertInstanceOf(Post::class, $post2);
        $this->assertSame('Second Post', $post2->name);
        $this->assertInstanceOf(User::class, $post2->user);
        $this->assertSame('taylorotwell@gmail.com', $post2->user->email);
    }

    public function testBasicModelHydration(): void
    {
        $user = new User(['email' => 'taylorotwell@gmail.com']);
        $user->setConnection('second_connection');
        $user->save();

        $user = new User(['email' => 'abigailotwell@gmail.com']);
        $user->setConnection('second_connection');
        $user->save();

        $models = User::on('second_connection')->fromQuery('SELECT * FROM users WHERE email = ?', ['abigailotwell@gmail.com']);

        $this->assertInstanceOf(Collection::class, $models);
        $this->assertInstanceOf(User::class, $models[0]);
        $this->assertSame('abigailotwell@gmail.com', $models[0]->email);
        $this->assertSame('second_connection', $models[0]->getConnectionName());
        $this->assertCount(1, $models);
    }

    public function testFirstOrNewOnHasOneRelationShip(): void
    {
        $user1 = User::create(['email' => 'taylorotwell@gmail.com']);
        $post1 = $user1->post()->firstOrNew(['name' => 'First Post'], ['name' => 'New Post']);

        $this->assertSame('New Post', $post1->name);

        $user2 = User::create(['email' => 'abigailotwell@gmail.com']);
        $post = $user2->post()->create(['name' => 'First Post']);
        $post2 = $user2->post()->firstOrNew(['name' => 'First Post'], ['name' => 'New Post']);

        $this->assertSame('First Post', $post2->name);
        $this->assertSame($post->id, $post2->id);
    }

    public function testFirstOrCreateOnHasOneRelationShip(): void
    {
        $user1 = User::create(['email' => 'taylorotwell@gmail.com']);
        $post1 = $user1->post()->firstOrCreate(['name' => 'First Post'], ['name' => 'New Post']);

        $this->assertSame('New Post', $post1->name);

        $user2 = User::create(['email' => 'abigailotwell@gmail.com']);
        $post = $user2->post()->create(['name' => 'First Post']);
        $post2 = $user2->post()->firstOrCreate(['name' => 'First Post'], ['name' => 'New Post']);

        $this->assertSame('First Post', $post2->name);
        $this->assertSame($post->id, $post2->id);
    }

    public function testHasOnSelfReferencingBelongsToManyRelationship(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $user->friends()->create(['email' => 'abigailotwell@gmail.com']);

        $this->assertTrue(isset($user->friends[0]->id));

        $results = User::has('friends')->get();

        $this->assertCount(1, $results);
        $this->assertSame('taylorotwell@gmail.com', $results->first()->email);
    }

    public function testWhereHasOnSelfReferencingBelongsToManyRelationship(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $user->friends()->create(['email' => 'abigailotwell@gmail.com']);

        $results = User::whereHas('friends', function ($query) {
            $query->where('email', 'abigailotwell@gmail.com');
        })->get();

        $this->assertCount(1, $results);
        $this->assertSame('taylorotwell@gmail.com', $results->first()->email);
    }

    public function testWithWhereHasOnSelfReferencingBelongsToManyRelationship(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $user->friends()->create(['email' => 'abigailotwell@gmail.com']);

        $results = User::withWhereHas('friends', function ($query) {
            $query->where('email', 'abigailotwell@gmail.com');
        })->get();

        $this->assertCount(1, $results);
        $this->assertSame('taylorotwell@gmail.com', $results->first()->email);
        $this->assertTrue($results->first()->relationLoaded('friends'));
        $this->assertSame(['abigailotwell@gmail.com'], $results->first()->friends->pluck('email')->unique()->toArray());
    }

    public function testWithWhereHasWithSpecificColumnsAndCallback(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $user->friends()->create(['email' => 'abigailotwell@gmail.com']);
        $user->friends()->create(['email' => 'foo@gmail.com']);

        $results = User::withWhereHas('friends:id,email', function ($query) {
            $query->where('email', 'abigailotwell@gmail.com');
        })->get();

        $this->assertCount(1, $results);
        $this->assertSame('taylorotwell@gmail.com', $results->first()->email);
        $this->assertCount(1, $results->first()->friends);
        $this->assertSame(['id', 'email'], array_keys($results->first()->friends->first()->getAttributes()));
        $this->assertSame('abigailotwell@gmail.com', $results->first()->friends->first()->email);
    }

    public function testHasOnNestedSelfReferencingBelongsToManyRelationship(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $friend = $user->friends()->create(['email' => 'abigailotwell@gmail.com']);
        $friend->friends()->create(['email' => 'foo@gmail.com']);

        $results = User::has('friends.friends')->get();

        $this->assertCount(1, $results);
        $this->assertSame('taylorotwell@gmail.com', $results->first()->email);
    }

    public function testWhereHasOnNestedSelfReferencingBelongsToManyRelationship(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $friend = $user->friends()->create(['email' => 'abigailotwell@gmail.com']);
        $friend->friends()->create(['email' => 'foo@gmail.com']);

        $results = User::whereHas('friends.friends', function ($query) {
            $query->where('email', 'foo@gmail.com');
        })->get();

        $this->assertCount(1, $results);
        $this->assertSame('taylorotwell@gmail.com', $results->first()->email);
    }

    public function testWithWhereHasOnNestedSelfReferencingBelongsToManyRelationship(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $friend = $user->friends()->create(['email' => 'abigailotwell@gmail.com']);
        $friend->friends()->create(['email' => 'foo@gmail.com']);

        $results = User::withWhereHas('friends.friends', function ($query) {
            $query->where('email', 'foo@gmail.com');
        })->get();

        $this->assertCount(1, $results);
        $this->assertSame('taylorotwell@gmail.com', $results->first()->email);
        $this->assertTrue($results->first()->relationLoaded('friends'));
        $this->assertSame(['abigailotwell@gmail.com'], $results->first()->friends->pluck('email')->unique()->toArray());
        $this->assertSame(['foo@gmail.com'], $results->first()->friends->pluck('friends')->flatten()->pluck('email')->unique()->toArray());
    }

    public function testHasOnSelfReferencingBelongsToManyRelationshipWithWherePivot(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $user->friends()->create(['email' => 'abigailotwell@gmail.com']);

        $results = User::has('friendsOne')->get();

        $this->assertCount(1, $results);
        $this->assertSame('taylorotwell@gmail.com', $results->first()->email);
    }

    public function testHasOnNestedSelfReferencingBelongsToManyRelationshipWithWherePivot(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $friend = $user->friends()->create(['email' => 'abigailotwell@gmail.com']);
        $friend->friends()->create(['email' => 'foo@gmail.com']);

        $results = User::has('friendsOne.friendsTwo')->get();

        $this->assertCount(1, $results);
        $this->assertSame('taylorotwell@gmail.com', $results->first()->email);
    }

    public function testHasOnSelfReferencingBelongsToRelationship(): void
    {
        $parentPost = Post::create(['name' => 'Parent Post', 'user_id' => 1]);
        Post::create(['name' => 'Child Post', 'parent_id' => $parentPost->id, 'user_id' => 2]);

        $results = Post::has('parentPost')->get();

        $this->assertCount(1, $results);
        $this->assertSame('Child Post', $results->first()->name);
    }

    public function testAggregatedValuesOfDatetimeField(): void
    {
        User::insert([
            ['id' => 1, 'email' => 'test1@test.test', 'created_at' => '2016-08-10 09:21:00', 'updated_at' => CarbonImmutable::now()],
            ['id' => 2, 'email' => 'test2@test.test', 'created_at' => '2016-08-01 12:00:00', 'updated_at' => CarbonImmutable::now()],
        ]);

        $this->assertSame('2016-08-10 09:21:00', User::max('created_at'));
        $this->assertSame('2016-08-01 12:00:00', User::min('created_at'));
    }

    public function testWhereHasOnSelfReferencingBelongsToRelationship(): void
    {
        $parentPost = Post::create(['name' => 'Parent Post', 'user_id' => 1]);
        Post::create(['name' => 'Child Post', 'parent_id' => $parentPost->id, 'user_id' => 2]);

        $results = Post::whereHas('parentPost', function ($query) {
            $query->where('name', 'Parent Post');
        })->get();

        $this->assertCount(1, $results);
        $this->assertSame('Child Post', $results->first()->name);
    }

    public function testWithWhereHasOnSelfReferencingBelongsToRelationship(): void
    {
        $parentPost = Post::create(['name' => 'Parent Post', 'user_id' => 1]);
        Post::create(['name' => 'Child Post', 'parent_id' => $parentPost->id, 'user_id' => 2]);

        $results = Post::withWhereHas('parentPost', function ($query) {
            $query->where('name', 'Parent Post');
        })->get();

        $this->assertCount(1, $results);
        $this->assertSame('Child Post', $results->first()->name);
        $this->assertTrue($results->first()->relationLoaded('parentPost'));
        $this->assertSame('Parent Post', $results->first()->parentPost->name);
    }

    public function testHasOnNestedSelfReferencingBelongsToRelationship(): void
    {
        $grandParentPost = Post::create(['name' => 'Grandparent Post', 'user_id' => 1]);
        $parentPost = Post::create(['name' => 'Parent Post', 'parent_id' => $grandParentPost->id, 'user_id' => 2]);
        Post::create(['name' => 'Child Post', 'parent_id' => $parentPost->id, 'user_id' => 3]);

        $results = Post::has('parentPost.parentPost')->get();

        $this->assertCount(1, $results);
        $this->assertSame('Child Post', $results->first()->name);
    }

    public function testWhereHasOnNestedSelfReferencingBelongsToRelationship(): void
    {
        $grandParentPost = Post::create(['name' => 'Grandparent Post', 'user_id' => 1]);
        $parentPost = Post::create(['name' => 'Parent Post', 'parent_id' => $grandParentPost->id, 'user_id' => 2]);
        Post::create(['name' => 'Child Post', 'parent_id' => $parentPost->id, 'user_id' => 3]);

        $results = Post::whereHas('parentPost.parentPost', function ($query) {
            $query->where('name', 'Grandparent Post');
        })->get();

        $this->assertCount(1, $results);
        $this->assertSame('Child Post', $results->first()->name);
    }

    public function testWithWhereHasOnNestedSelfReferencingBelongsToRelationship(): void
    {
        $grandParentPost = Post::create(['name' => 'Grandparent Post', 'user_id' => 1]);
        $parentPost = Post::create(['name' => 'Parent Post', 'parent_id' => $grandParentPost->id, 'user_id' => 2]);
        Post::create(['name' => 'Child Post', 'parent_id' => $parentPost->id, 'user_id' => 3]);

        $results = Post::withWhereHas('parentPost.parentPost', function ($query) {
            $query->where('name', 'Grandparent Post');
        })->get();

        $this->assertCount(1, $results);
        $this->assertSame('Child Post', $results->first()->name);
        $this->assertTrue($results->first()->relationLoaded('parentPost'));
        $this->assertSame('Parent Post', $results->first()->parentPost->name);
        $this->assertTrue($results->first()->parentPost->relationLoaded('parentPost'));
        $this->assertSame('Grandparent Post', $results->first()->parentPost->parentPost->name);
    }

    public function testHasOnSelfReferencingHasManyRelationship(): void
    {
        $parentPost = Post::create(['name' => 'Parent Post', 'user_id' => 1]);
        Post::create(['name' => 'Child Post', 'parent_id' => $parentPost->id, 'user_id' => 2]);

        $results = Post::has('childPosts')->get();

        $this->assertCount(1, $results);
        $this->assertSame('Parent Post', $results->first()->name);
    }

    public function testWhereHasOnSelfReferencingHasManyRelationship(): void
    {
        $parentPost = Post::create(['name' => 'Parent Post', 'user_id' => 1]);
        Post::create(['name' => 'Child Post', 'parent_id' => $parentPost->id, 'user_id' => 2]);

        $results = Post::whereHas('childPosts', function ($query) {
            $query->where('name', 'Child Post');
        })->get();

        $this->assertCount(1, $results);
        $this->assertSame('Parent Post', $results->first()->name);
    }

    public function testWithWhereHasOnSelfReferencingHasManyRelationship(): void
    {
        $parentPost = Post::create(['name' => 'Parent Post', 'user_id' => 1]);
        Post::create(['name' => 'Child Post', 'parent_id' => $parentPost->id, 'user_id' => 2]);

        $results = Post::withWhereHas('childPosts', function ($query) {
            $query->where('name', 'Child Post');
        })->get();

        $this->assertCount(1, $results);
        $this->assertSame('Parent Post', $results->first()->name);
        $this->assertTrue($results->first()->relationLoaded('childPosts'));
        $this->assertSame(['Child Post'], $results->first()->childPosts->pluck('name')->unique()->toArray());
    }

    public function testHasOnNestedSelfReferencingHasManyRelationship(): void
    {
        $grandParentPost = Post::create(['name' => 'Grandparent Post', 'user_id' => 1]);
        $parentPost = Post::create(['name' => 'Parent Post', 'parent_id' => $grandParentPost->id, 'user_id' => 2]);
        Post::create(['name' => 'Child Post', 'parent_id' => $parentPost->id, 'user_id' => 3]);

        $results = Post::has('childPosts.childPosts')->get();

        $this->assertCount(1, $results);
        $this->assertSame('Grandparent Post', $results->first()->name);
    }

    public function testWhereHasOnNestedSelfReferencingHasManyRelationship(): void
    {
        $grandParentPost = Post::create(['name' => 'Grandparent Post', 'user_id' => 1]);
        $parentPost = Post::create(['name' => 'Parent Post', 'parent_id' => $grandParentPost->id, 'user_id' => 2]);
        Post::create(['name' => 'Child Post', 'parent_id' => $parentPost->id, 'user_id' => 3]);

        $results = Post::whereHas('childPosts.childPosts', function ($query) {
            $query->where('name', 'Child Post');
        })->get();

        $this->assertCount(1, $results);
        $this->assertSame('Grandparent Post', $results->first()->name);
    }

    public function testWithWhereHasOnNestedSelfReferencingHasManyRelationship(): void
    {
        $grandParentPost = Post::create(['name' => 'Grandparent Post', 'user_id' => 1]);
        $parentPost = Post::create(['name' => 'Parent Post', 'parent_id' => $grandParentPost->id, 'user_id' => 2]);
        Post::create(['name' => 'Child Post', 'parent_id' => $parentPost->id, 'user_id' => 3]);

        $results = Post::withWhereHas('childPosts.childPosts', function ($query) {
            $query->where('name', 'Child Post');
        })->get();

        $this->assertCount(1, $results);
        $this->assertSame('Grandparent Post', $results->first()->name);
        $this->assertTrue($results->first()->relationLoaded('childPosts'));
        $this->assertSame(['Parent Post'], $results->first()->childPosts->pluck('name')->unique()->toArray());
        $this->assertSame(['Child Post'], $results->first()->childPosts->pluck('childPosts')->flatten()->pluck('name')->unique()->toArray());
    }

    public function testHasWithNonWhereBindings(): void
    {
        $user = User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);

        $user->posts()->create(['name' => 'Post 2'])
            ->photos()->create(['name' => 'photo.jpg']);

        $query = User::has('postWithPhotos');

        $bindingsCount = count($query->getBindings());
        $questionMarksCount = substr_count($query->toSql(), '?');

        $this->assertEquals($questionMarksCount, $bindingsCount);
    }

    public function testHasOnMorphToRelationship(): void
    {
        $post = Post::create(['name' => 'Morph Post', 'user_id' => 1]);
        (new Photo)->imageable()->associate($post)->fill(['name' => 'Morph Photo'])->save();

        $photos = Photo::has('imageable')->get();

        $this->assertEquals(1, $photos->count());
    }

    public function testBelongsToManyRelationshipModelsAreProperlyHydratedWithSoleQuery(): void
    {
        $user = UserWithCustomFriendPivot::create(['email' => 'taylorotwell@gmail.com']);
        $user->friends()->create(['email' => 'abigailotwell@gmail.com']);

        $user->friends()->get()->each(function ($friend) {
            $this->assertInstanceOf(FriendPivot::class, $friend->pivot);
        });

        $soleFriend = $user->friends()->where('email', 'abigailotwell@gmail.com')->sole();

        $this->assertInstanceOf(FriendPivot::class, $soleFriend->pivot);

        $soleFriendByColumn = $user->friends()->where('email', 'abigailotwell@gmail.com')->sole('users.id');

        $this->assertInstanceOf(FriendPivot::class, $soleFriendByColumn->pivot);
        $this->assertSame($soleFriend->id, $soleFriendByColumn->id);
        $this->assertArrayNotHasKey('email', $soleFriendByColumn->getAttributes());
    }

    public function testBelongsToManyRelationshipMissingModelExceptionWithSoleQueryWorks(): void
    {
        $this->expectException(ModelNotFoundException::class);
        $user = UserWithCustomFriendPivot::create(['email' => 'taylorotwell@gmail.com']);
        $user->friends()->where('email', 'abigailotwell@gmail.com')->sole();
    }

    public function testBelongsToManyRelationshipModelsAreProperlyHydratedOverChunkedRequest(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $friend = $user->friends()->create(['email' => 'abigailotwell@gmail.com']);

        User::first()->friends()->chunk(2, function ($friends) use ($user, $friend) {
            $this->assertCount(1, $friends);
            $this->assertSame('abigailotwell@gmail.com', $friends->first()->email);
            $this->assertEquals($user->id, $friends->first()->pivot->user_id);
            $this->assertEquals($friend->id, $friends->first()->pivot->friend_id);
        });
    }

    public function testBelongsToManyRelationshipModelsAreProperlyHydratedOverEachRequest(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $friend = $user->friends()->create(['email' => 'abigailotwell@gmail.com']);

        User::first()->friends()->each(function ($result) use ($user, $friend) {
            $this->assertSame('abigailotwell@gmail.com', $result->email);
            $this->assertEquals($user->id, $result->pivot->user_id);
            $this->assertEquals($friend->id, $result->pivot->friend_id);
        });
    }

    public function testBelongsToManyRelationshipModelsAreProperlyHydratedOverChunkMapRequest(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $friend = $user->friends()->create(['email' => 'abigailotwell@gmail.com']);

        $results = User::first()->friends()->chunkMap(fn (User $result): User => $result, 2);

        $this->assertCount(1, $results);
        $this->assertSame('abigailotwell@gmail.com', $results->first()->email);
        $this->assertEquals($user->id, $results->first()->pivot->user_id);
        $this->assertEquals($friend->id, $results->first()->pivot->friend_id);
    }

    public function testCursorDoesNotCreateExtraModelInstancesForEachRecord(): void
    {
        User::insert([
            ['email' => 'taylorotwell@gmail.com'],
            ['email' => 'abigailotwell@gmail.com'],
            ['email' => 'foo@gmail.com'],
        ]);

        $query = UserWithInstanceCount::query();

        UserWithInstanceCount::$instances = 0;

        $models = $query->cursor()->all();

        $this->assertCount(3, $models);
        $this->assertSame(4, UserWithInstanceCount::$instances);
    }

    public function testCursorAppliesCallbacksAddedBetweenRowsWithoutReindexing(): void
    {
        User::insert([['email' => 'a@example.com'], ['email' => 'b@example.com'], ['email' => 'c@example.com']]);
        $query = User::query()->orderBy('id');
        $emails = [];

        foreach ($query->cursor() as $key => $user) {
            $emails[$key] = $user->email;

            if ($key === 0) {
                $query->afterQuery(fn (Collection $users) => $users->reject(fn (User $user) => $user->email === 'b@example.com'));
            }
        }

        $this->assertSame([0 => 'a@example.com', 2 => 'c@example.com'], $emails);
    }

    public function testCursorChecksAutomaticEagerLoadingAsEachRowIsRead(): void
    {
        User::insert([['email' => 'a@example.com'], ['email' => 'b@example.com']]);
        Model::automaticallyEagerLoadRelationships();
        $cursor = User::query()->cursor()->getIterator();

        $first = Model::withoutAutomaticallyEagerLoadingRelationships(fn () => $cursor->current());
        $this->assertFalse($first->hasRelationAutoloadCallback());
        $cursor->next();
        $this->assertTrue($cursor->current()->hasRelationAutoloadCallback());
    }

    public function testCursorPreservesCustomCollectionSetupOnEveryRow(): void
    {
        User::insert([['email' => 'a@example.com'], ['email' => 'b@example.com']]);
        $model = new class extends User {
            public function newCollection(array $models = []): Collection
            {
                return parent::newCollection($models)->withRelationshipAutoloading();
            }
        };

        $users = $model->newQuery()->cursor()->all();

        $this->assertTrue($users[1]->hasRelationAutoloadCallback());
    }

    public function testBelongsToManyRelationshipModelsAreProperlyHydratedOverCursorRequest(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $friend = $user->friends()->create(['email' => 'abigailotwell@gmail.com']);

        foreach (User::first()->friends()->cursor() as $result) {
            $this->assertSame('abigailotwell@gmail.com', $result->email);
            $this->assertEquals($user->id, $result->pivot->user_id);
            $this->assertEquals($friend->id, $result->pivot->friend_id);
        }
    }

    public function testWhereAttachedTo(): void
    {
        User::insert([
            ['email' => 'user1@gmail.com'],
            ['email' => 'user2@gmail.com'],
            ['email' => 'user3@gmail.com'],
        ]);

        [$user1, $user2, $user3] = User::get();

        Achievement::fillAndInsert([['status' => 3], [], []]);
        [$achievement1, $achievement2, $achievement3] = Achievement::get();

        $user1->achievements()->attach([$achievement1]);
        $user2->achievements()->attach([$achievement1, $achievement3]);
        $user3->achievements()->attach([$achievement2, $achievement3]);

        $achievedAchievement1 = User::whereAttachedTo($achievement1)->get();

        $this->assertSame(2, $achievedAchievement1->count());
        $this->assertTrue($achievedAchievement1->contains($user1));
        $this->assertTrue($achievedAchievement1->contains($user2));

        $achievedByUser1or2 = Achievement::whereAttachedTo(
            new Collection([$user1, $user2])
        )->get();

        $this->assertSame(2, $achievedByUser1or2->count());
        $this->assertTrue($achievedByUser1or2->contains($achievement1));
        $this->assertTrue($achievedByUser1or2->contains($achievement3));
    }

    public function testBasicHasManyEagerLoading(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $user->posts()->create(['name' => 'First Post']);
        $user = User::with('posts')->where('email', 'taylorotwell@gmail.com')->first();

        $this->assertSame('First Post', $user->posts->first()->name);

        $post = Post::with('user')->where('name', 'First Post')->get();
        $this->assertSame('taylorotwell@gmail.com', $post->first()->user->email);
    }

    public function testBasicNestedSelfReferencingHasManyEagerLoading(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $post = $user->posts()->create(['name' => 'First Post']);
        $post->childPosts()->create(['name' => 'Child Post', 'user_id' => $user->id]);

        $user = User::with('posts.childPosts')->where('email', 'taylorotwell@gmail.com')->first();

        $this->assertNotNull($user->posts->first());
        $this->assertSame('First Post', $user->posts->first()->name);

        $this->assertNotNull($user->posts->first()->childPosts->first());
        $this->assertSame('Child Post', $user->posts->first()->childPosts->first()->name);

        $post = Post::with('parentPost.user')->where('name', 'Child Post')->get();
        $this->assertNotNull($post->first()->parentPost);
        $this->assertNotNull($post->first()->parentPost->user);
        $this->assertSame('taylorotwell@gmail.com', $post->first()->parentPost->user->email);
    }

    public function testBasicMorphManyRelationship(): void
    {
        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $user->photos()->create(['name' => 'Avatar 1']);
        $user->photos()->create(['name' => 'Avatar 2']);
        $post = $user->posts()->create(['name' => 'First Post']);
        $post->photos()->create(['name' => 'Hero 1']);
        $post->photos()->create(['name' => 'Hero 2']);

        $this->assertInstanceOf(Collection::class, $user->photos);
        $this->assertInstanceOf(Photo::class, $user->photos[0]);
        $this->assertInstanceOf(Collection::class, $post->photos);
        $this->assertInstanceOf(Photo::class, $post->photos[0]);
        $this->assertCount(2, $user->photos);
        $this->assertCount(2, $post->photos);
        $this->assertSame('Avatar 1', $user->photos[0]->name);
        $this->assertSame('Avatar 2', $user->photos[1]->name);
        $this->assertSame('Hero 1', $post->photos[0]->name);
        $this->assertSame('Hero 2', $post->photos[1]->name);

        $photos = Photo::orderBy('name')->get();

        $this->assertInstanceOf(Collection::class, $photos);
        $this->assertCount(4, $photos);
        $this->assertInstanceOf(User::class, $photos[0]->imageable);
        $this->assertInstanceOf(Post::class, $photos[2]->imageable);
        $this->assertSame('taylorotwell@gmail.com', $photos[1]->imageable->email);
        $this->assertSame('First Post', $photos[3]->imageable->name);
    }

    public function testMorphMapIsUsedForCreatingAndFetchingThroughRelation(): void
    {
        Relation::morphMap([
            'user' => User::class,
            'post' => Post::class,
        ]);

        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $user->photos()->create(['name' => 'Avatar 1']);
        $user->photos()->create(['name' => 'Avatar 2']);
        $post = $user->posts()->create(['name' => 'First Post']);
        $post->photos()->create(['name' => 'Hero 1']);
        $post->photos()->create(['name' => 'Hero 2']);

        $this->assertInstanceOf(Collection::class, $user->photos);
        $this->assertInstanceOf(Photo::class, $user->photos[0]);
        $this->assertInstanceOf(Collection::class, $post->photos);
        $this->assertInstanceOf(Photo::class, $post->photos[0]);
        $this->assertCount(2, $user->photos);
        $this->assertCount(2, $post->photos);
        $this->assertSame('Avatar 1', $user->photos[0]->name);
        $this->assertSame('Avatar 2', $user->photos[1]->name);
        $this->assertSame('Hero 1', $post->photos[0]->name);
        $this->assertSame('Hero 2', $post->photos[1]->name);

        $this->assertSame('user', $user->photos[0]->imageable_type);
        $this->assertSame('user', $user->photos[1]->imageable_type);
        $this->assertSame('post', $post->photos[0]->imageable_type);
        $this->assertSame('post', $post->photos[1]->imageable_type);
    }

    public function testMorphMapIsUsedWhenFetchingParent(): void
    {
        Relation::morphMap([
            'user' => User::class,
            'post' => Post::class,
        ]);

        $user = User::create(['email' => 'taylorotwell@gmail.com']);
        $user->photos()->create(['name' => 'Avatar 1']);

        $photo = Photo::first();
        $this->assertSame('user', $photo->imageable_type);
        $this->assertInstanceOf(User::class, $photo->imageable);
    }

    public function testMorphMapIsMergedByDefault(): void
    {
        $map1 = [
            'user' => User::class,
        ];
        $map2 = [
            'post' => Post::class,
        ];

        Relation::morphMap($map1);
        Relation::morphMap($map2);

        $this->assertEquals(array_merge($map1, $map2), Relation::morphMap());
    }

    public function testMorphMapOverwritesCurrentMap(): void
    {
        $map1 = [
            'user' => User::class,
        ];
        $map2 = [
            'post' => Post::class,
        ];

        Relation::morphMap($map1, false);
        $this->assertEquals($map1, Relation::morphMap());
        Relation::morphMap($map2, false);
        $this->assertEquals($map2, Relation::morphMap());
    }

    public function testEmptyMorphToRelationship(): void
    {
        $photo = new Photo;

        $this->assertNull($photo->imageable);
    }

    public function testSaveOrFail(): void
    {
        $date = '1970-01-01';
        $post = new Post([
            'user_id' => 1, 'name' => 'Post', 'created_at' => $date, 'updated_at' => $date,
        ]);

        $this->assertTrue($post->saveOrFail());
        $this->assertEquals(1, Post::count());
    }

    public function testSavingJSONFields(): void
    {
        $model = WithJSON::create(['json' => ['x' => 0]]);
        $this->assertEquals(['x' => 0], $model->json);

        $model->fillable(['json->y', 'json->a->b']);

        $model->update(['json->y' => '1']);
        $this->assertArrayNotHasKey('json->y', $model->toArray());
        $this->assertEquals(['x' => 0, 'y' => 1], $model->json);

        $model->update(['json->a->b' => '3']);
        $this->assertArrayNotHasKey('json->a->b', $model->toArray());
        $this->assertEquals(['x' => 0, 'y' => 1, 'a' => ['b' => 3]], $model->json);
    }

    public function testSaveOrFailWithDuplicatedEntry(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageIsOrContains('SQLSTATE[23000]:');

        $date = '1970-01-01';
        Post::create([
            'id' => 1, 'user_id' => 1, 'name' => 'Post', 'created_at' => $date, 'updated_at' => $date,
        ]);

        $post = new Post([
            'id' => 1, 'user_id' => 1, 'name' => 'Post', 'created_at' => $date, 'updated_at' => $date,
        ]);

        $post->saveOrFail();
    }

    public function testMultiInsertsWithDifferentValues(): void
    {
        $date = '1970-01-01';
        $result = Post::insert([
            ['user_id' => 1, 'name' => 'Post', 'created_at' => $date, 'updated_at' => $date],
            ['user_id' => 2, 'name' => 'Post', 'created_at' => $date, 'updated_at' => $date],
        ]);

        $this->assertTrue($result);
        $this->assertEquals(2, Post::count());
    }

    public function testMultiInsertsWithSameValues(): void
    {
        $date = '1970-01-01';
        $result = Post::insert([
            ['user_id' => 1, 'name' => 'Post', 'created_at' => $date, 'updated_at' => $date],
            ['user_id' => 1, 'name' => 'Post', 'created_at' => $date, 'updated_at' => $date],
        ]);

        $this->assertTrue($result);
        $this->assertEquals(2, Post::count());
    }

    public function testNestedTransactions(): void
    {
        $user = User::create(['email' => 'taylor@laravel.com']);
        $this->connection()->transaction(function () use ($user) {
            try {
                $this->connection()->transaction(function () use ($user) {
                    $user->email = 'otwell@laravel.com';
                    $user->save();
                    throw new Exception;
                });
            } catch (Exception) {
                // ignore the exception
            }
            $user = User::first();
            $this->assertSame('taylor@laravel.com', $user->email);
        });
    }

    public function testNestedTransactionsUsingSaveOrFailWillSucceed(): void
    {
        $user = User::create(['email' => 'taylor@laravel.com']);
        $this->connection()->transaction(function () use ($user) {
            try {
                $user->email = 'otwell@laravel.com';
                $user->saveOrFail();
            } catch (Exception) {
                // ignore the exception
            }

            $user = User::first();
            $this->assertSame('otwell@laravel.com', $user->email);
            $this->assertEquals(1, $user->id);
        });
    }

    public function testNestedTransactionsUsingSaveOrFailWillFails(): void
    {
        $user = User::create(['email' => 'taylor@laravel.com']);
        $this->connection()->transaction(function () use ($user) {
            try {
                $user->id = 'invalid';
                $user->email = 'otwell@laravel.com';
                $user->saveOrFail();
            } catch (Exception) {
                // ignore the exception
            }

            $user = User::first();
            $this->assertSame('taylor@laravel.com', $user->email);
            $this->assertEquals(1, $user->id);
        });
    }

    public function testToArrayIncludesDefaultFormattedTimestamps(): void
    {
        $model = new User;

        $model->setRawAttributes([
            'created_at' => '2012-12-04',
            'updated_at' => '2012-12-05',
        ]);

        $array = $model->toArray();

        $this->assertSame('2012-12-04T00:00:00.000000Z', $array['created_at']);
        $this->assertSame('2012-12-05T00:00:00.000000Z', $array['updated_at']);
    }

    public function testToArrayIncludesCustomFormattedTimestamps(): void
    {
        $model = new UserWithCustomDateSerialization;

        $model->setRawAttributes([
            'created_at' => '2012-12-04',
            'updated_at' => '2012-12-05',
        ]);

        $array = $model->toArray();

        $this->assertSame('04-12-12', $array['created_at']);
        $this->assertSame('05-12-12', $array['updated_at']);
    }

    public function testIncrementingPrimaryKeysAreCastToIntegersByDefault(): void
    {
        User::create(['email' => 'taylorotwell@gmail.com']);

        $user = User::first();
        $this->assertIsInt($user->id);
    }

    public function testDefaultIncrementingPrimaryKeyIntegerCastCanBeOverwritten(): void
    {
        UserWithStringCastId::create(['email' => 'taylorotwell@gmail.com']);

        $user = UserWithStringCastId::first();
        $this->assertIsString($user->id);
    }

    public function testRelationsArePreloadedInGlobalScope(): void
    {
        $user = UserWithGlobalScope::create(['email' => 'taylorotwell@gmail.com']);
        $user->posts()->create(['name' => 'My Post']);

        $result = UserWithGlobalScope::first();

        $this->assertCount(1, $result->getRelations());
    }

    public function testModelIgnoredByGlobalScopeCanBeRefreshed(): void
    {
        $user = UserWithOmittingGlobalScope::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);

        $this->assertNotNull($user->fresh());
    }

    public function testGlobalScopeCanBeRemovedByOtherGlobalScope(): void
    {
        $user = UserWithGlobalScopeRemovingOtherScope::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $user->delete();

        $this->assertNotNull(UserWithGlobalScopeRemovingOtherScope::find($user->id));
    }

    public function testForPageBeforeIdCorrectlyPaginates(): void
    {
        User::insert([
            ['id' => 1, 'email' => 'taylorotwell@gmail.com'],
            ['id' => 2, 'email' => 'abigailotwell@gmail.com'],
        ]);

        $results = User::forPageBeforeId(15, 2);
        $this->assertInstanceOf(Builder::class, $results);
        $this->assertEquals(1, $results->first()->id);

        $results = User::orderBy('id', 'desc')->forPageBeforeId(15, 2);
        $this->assertInstanceOf(Builder::class, $results);
        $this->assertEquals(1, $results->first()->id);
    }

    public function testForPageAfterIdCorrectlyPaginates(): void
    {
        User::insert([
            ['id' => 1, 'email' => 'taylorotwell@gmail.com'],
            ['id' => 2, 'email' => 'abigailotwell@gmail.com'],
        ]);

        $results = User::forPageAfterId(15, 1);
        $this->assertInstanceOf(Builder::class, $results);
        $this->assertEquals(2, $results->first()->id);

        $results = User::orderBy('id', 'desc')->forPageAfterId(15, 1);
        $this->assertInstanceOf(Builder::class, $results);
        $this->assertEquals(2, $results->first()->id);
    }

    public function testMorphToRelationsAcrossDatabaseConnections(): void
    {
        $item = null;

        Item::create(['id' => 1]);
        Order::create(['id' => 1, 'item_type' => Item::class, 'item_id' => 1]);
        try {
            $item = Order::first()->item;
        } catch (Exception) {
            // ignore the exception
        }

        $this->assertInstanceOf(Item::class, $item);
    }

    public function testEagerLoadedMorphToRelationsOnAnotherDatabaseConnection(): void
    {
        Post::create(['id' => 1, 'name' => 'Default Connection Post', 'user_id' => 1]);
        Photo::create(['id' => 1, 'imageable_type' => Post::class, 'imageable_id' => 1, 'name' => 'Photo']);

        Post::on('second_connection')
            ->create(['id' => 1, 'name' => 'Second Connection Post', 'user_id' => 1]);
        Photo::on('second_connection')
            ->create(['id' => 1, 'imageable_type' => Post::class, 'imageable_id' => 1, 'name' => 'Photo']);

        $defaultConnectionPost = Photo::with('imageable')->first()->imageable;
        $secondConnectionPost = Photo::on('second_connection')->with('imageable')->first()->imageable;

        $this->assertSame('Default Connection Post', $defaultConnectionPost->name);
        $this->assertSame('Second Connection Post', $secondConnectionPost->name);
    }

    public function testBelongsToManyCustomPivot(): void
    {
        $john = UserWithCustomFriendPivot::create(['id' => 1, 'name' => 'John Doe', 'email' => 'johndoe@example.com']);
        $jane = UserWithCustomFriendPivot::create(['id' => 2, 'name' => 'Jane Doe', 'email' => 'janedoe@example.com']);
        $jack = UserWithCustomFriendPivot::create(['id' => 3, 'name' => 'Jack Doe', 'email' => 'jackdoe@example.com']);
        $jule = UserWithCustomFriendPivot::create(['id' => 4, 'name' => 'Jule Doe', 'email' => 'juledoe@example.com']);

        FriendLevel::insert([
            ['id' => 1, 'level' => 'acquaintance'],
            ['id' => 2, 'level' => 'friend'],
            ['id' => 3, 'level' => 'bff'],
        ]);

        $john->friends()->attach($jane, ['friend_level_id' => 1]);
        $john->friends()->attach($jack, ['friend_level_id' => 2]);
        $john->friends()->attach($jule, ['friend_level_id' => 3]);

        $johnWithFriends = UserWithCustomFriendPivot::with('friends')->find(1);

        $this->assertCount(3, $johnWithFriends->friends);
        $this->assertSame('friend', $johnWithFriends->friends->find(3)->pivot->level->level);
        $this->assertSame('Jule Doe', $johnWithFriends->friends->find(4)->pivot->friend->name);
    }

    public function testIsAfterRetrievingTheSameModel(): void
    {
        $saved = User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $retrieved = User::find(1);

        $this->assertTrue($saved->is($retrieved));
    }

    public function testFreshMethodOnModel(): void
    {
        $now = CarbonImmutable::now()->startOfSecond();
        $nowSerialized = $now->toJSON();
        $nowWithFractionsSerialized = $now->toJSON();
        CarbonImmutable::setTestNow($now);

        $storedUser1 = User::create([
            'id' => 1,
            'email' => 'taylorotwell@gmail.com',
            'birthday' => $now,
        ]);
        $storedUser1->newQuery()->update([
            'email' => 'dev@mathieutu.ovh',
            'name' => 'Mathieu TUDISCO',
        ]);
        $freshStoredUser1 = $storedUser1->fresh();

        $storedUser2 = User::create([
            'id' => 2,
            'email' => 'taylorotwell@gmail.com',
            'birthday' => $now,
        ]);
        $storedUser2->newQuery()->update(['email' => 'dev@mathieutu.ovh']);
        $freshStoredUser2 = $storedUser2->fresh();

        $notStoredUser = new User([
            'id' => 3,
            'email' => 'taylorotwell@gmail.com',
            'birthday' => $now,
        ]);
        $freshNotStoredUser = $notStoredUser->fresh();

        $this->assertEquals([
            'id' => 1,
            'email' => 'taylorotwell@gmail.com',
            'birthday' => $nowWithFractionsSerialized,
            'created_at' => $nowSerialized,
            'updated_at' => $nowSerialized,
        ], $storedUser1->toArray());
        $this->assertEquals([
            'id' => 1,
            'name' => 'Mathieu TUDISCO',
            'email' => 'dev@mathieutu.ovh',
            'birthday' => $nowWithFractionsSerialized,
            'created_at' => $nowSerialized,
            'updated_at' => $nowSerialized,
        ], $freshStoredUser1->toArray());
        $this->assertInstanceOf(User::class, $storedUser1);

        $this->assertEquals([
            'id' => 2,
            'email' => 'taylorotwell@gmail.com',
            'birthday' => $nowWithFractionsSerialized,
            'created_at' => $nowSerialized,
            'updated_at' => $nowSerialized,
        ], $storedUser2->toArray());
        $this->assertEquals([
            'id' => 2,
            'name' => null,
            'email' => 'dev@mathieutu.ovh',
            'birthday' => $nowWithFractionsSerialized,
            'created_at' => $nowSerialized,
            'updated_at' => $nowSerialized,
        ], $freshStoredUser2->toArray());
        $this->assertInstanceOf(User::class, $storedUser2);

        $this->assertEquals([
            'id' => 3,
            'email' => 'taylorotwell@gmail.com',
            'birthday' => $nowWithFractionsSerialized,
        ], $notStoredUser->toArray());
        $this->assertNull($freshNotStoredUser);
    }

    public function testFreshMethodOnCollection(): void
    {
        User::insert([['id' => 1, 'email' => 'taylorotwell@gmail.com'], ['id' => 2, 'email' => 'taylorotwell@gmail.com']]);

        $users = User::all()
            ->add(new User(['id' => 3, 'email' => 'taylorotwell@gmail.com']));

        User::find(1)->update(['name' => 'Mathieu TUDISCO']);
        User::find(2)->update(['email' => 'dev@mathieutu.ovh']);

        $this->assertCount(3, $users);
        $this->assertNotSame('Mathieu TUDISCO', $users[0]->name);
        $this->assertNotSame('dev@mathieutu.ovh', $users[1]->email);

        $refreshedUsers = $users->fresh();

        $this->assertCount(2, $refreshedUsers);
        $this->assertSame('Mathieu TUDISCO', $refreshedUsers[0]->name);
        $this->assertSame('dev@mathieutu.ovh', $refreshedUsers[1]->email);
    }

    public function testTimestampsUsingDefaultDateFormat(): void
    {
        $model = new User;
        $model->setDateFormat('Y-m-d H:i:s'); // Default MySQL/PostgreSQL/SQLite date format
        $model->setRawAttributes([
            'created_at' => '2017-11-14 08:23:19',
        ]);

        $this->assertSame('2017-11-14 08:23:19', $model->fromDateTime($model->getAttribute('created_at')));
    }

    public function testTimestampsUsingDefaultSqlServerDateFormat(): void
    {
        $model = new User;
        $model->setDateFormat('Y-m-d H:i:s.v'); // Default SQL Server date format
        $model->setRawAttributes([
            'created_at' => '2017-11-14 08:23:19.000',
            'updated_at' => '2017-11-14 08:23:19.734',
        ]);

        $this->assertSame('2017-11-14 08:23:19.000', $model->fromDateTime($model->getAttribute('created_at')));
        $this->assertSame('2017-11-14 08:23:19.734', $model->fromDateTime($model->getAttribute('updated_at')));
    }

    public function testTimestampsUsingCustomDateFormat(): void
    {
        // Simulating using custom precisions with timestamps(4)
        $model = new User;
        $model->setDateFormat('Y-m-d H:i:s.u'); // Custom date format
        $model->setRawAttributes([
            'created_at' => '2017-11-14 08:23:19.0000',
            'updated_at' => '2017-11-14 08:23:19.7348',
        ]);

        // Note: when storing databases would truncate the value to the given precision
        $this->assertSame('2017-11-14 08:23:19.000000', $model->fromDateTime($model->getAttribute('created_at')));
        $this->assertSame('2017-11-14 08:23:19.734800', $model->fromDateTime($model->getAttribute('updated_at')));
    }

    public function testTimestampsUsingOldSqlServerDateFormat(): void
    {
        $model = new User;
        $model->setDateFormat('Y-m-d H:i:s.000'); // Old SQL Server date format
        $model->setRawAttributes([
            'created_at' => '2017-11-14 08:23:19.000',
        ]);

        $this->assertSame('2017-11-14 08:23:19.000', $model->fromDateTime($model->getAttribute('created_at')));
    }

    public function testTimestampsUsingOldSqlServerDateFormatFallbackToDefaultParsing(): void
    {
        $model = new User;
        $model->setDateFormat('Y-m-d H:i:s.000'); // Old SQL Server date format
        $model->setRawAttributes([
            'updated_at' => '2017-11-14 08:23:19.734',
        ]);

        $date = $model->getAttribute('updated_at');
        $this->assertSame('2017-11-14 08:23:19.734', $date->format('Y-m-d H:i:s.v'), 'the date should contains the precision');
        $this->assertSame('2017-11-14 08:23:19.000', $model->fromDateTime($date), 'the format should trims it');
        $this->assertTrue(CarbonImmutable::hasFormat('2017-11-14 08:23:19.000', $model->getDateFormat()));
        $this->assertFalse(CarbonImmutable::hasFormat('2017-11-14 08:23:19.734', $model->getDateFormat()));
    }

    public function testSpecialFormats(): void
    {
        $model = new User;
        $model->setDateFormat('!Y-d-m \Y');
        $model->setRawAttributes([
            'updated_at' => '2017-05-11 Y',
        ]);

        $date = $model->getAttribute('updated_at');
        $this->assertSame('2017-11-05 00:00:00.000000', $date->format('Y-m-d H:i:s.u'), 'the date should respect the whole format');

        $model->setDateFormat('Y d m|');
        $model->setRawAttributes([
            'updated_at' => '2020 11 09',
        ]);

        $date = $model->getAttribute('updated_at');
        $this->assertSame('2020-09-11 00:00:00.000000', $date->format('Y-m-d H:i:s.u'), 'the date should respect the whole format');

        $model->setDateFormat('!Y-m-d+');
        $model->setRawAttributes([
            'updated_at' => '2020-09-11 trailing data',
        ]);

        $date = $model->getAttribute('updated_at');
        $this->assertSame('2020-09-11 00:00:00.000000', $date->format('Y-m-d H:i:s.u'), 'the date should allow trailing data when the format does');

        $model->setDateFormat('Y d m|*');
        $model->setRawAttributes([
            'updated_at' => '2020 11 09 foo',
        ]);

        $date = $model->getAttribute('updated_at');
        $this->assertSame('2020-09-11 00:00:00.000000', $date->format('Y-m-d H:i:s.u'), 'the date should respect the whole format');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testResavingAnInsertedChildTouchesItsOwnerOnce(bool $touch): void
    {
        $owner = TouchingUser::create(['id' => 1, 'email' => 'owner@example.com']);
        Eloquent::setEventDispatcher(new Dispatcher);
        TouchingUser::saved(static function (): void {});
        TouchingPost::created(static function (TouchingPost $post) use ($touch): void {
            $post->name = 'Updated';
            $post->save(['touch' => $touch]);
            $post->name = 'Pending';
        });

        $connection = $owner->getConnection();
        $connection->enableQueryLog();
        $post = TouchingPost::create(['name' => 'Initial', 'user_id' => 1]);

        // Insert and update the post, then touch and load the owner for its listener.
        $this->assertCount(4, $connection->getQueryLog());
        $this->assertSame('Updated', $post->fresh()->name);
        $this->assertTrue($post->isDirty('name'));
    }

    public function testUpdatingChildModelTouchesParent(): void
    {
        $before = CarbonImmutable::now();

        $user = TouchingUser::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $post = TouchingPost::create(['name' => 'Parent Post', 'user_id' => 1]);

        $this->assertTrue($before->isSameDay($user->updated_at));
        $this->assertTrue($before->isSameDay($post->updated_at));

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        $post->update(['name' => 'Updated']);

        $this->assertTrue($future->isSameDay($post->fresh()->updated_at), 'It is not touching model own timestamps.');
        $this->assertTrue($future->isSameDay($user->fresh()->updated_at), 'It is not touching models related timestamps.');
    }

    public function testMultiLevelTouchingWorks(): void
    {
        $before = CarbonImmutable::now();

        $user = TouchingUser::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $post = TouchingPost::create(['id' => 1, 'name' => 'Parent Post', 'user_id' => 1]);

        $this->assertTrue($before->isSameDay($user->updated_at));
        $this->assertTrue($before->isSameDay($post->updated_at));

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        TouchingComment::create(['content' => 'Comment content', 'post_id' => 1]);

        $this->assertTrue($future->isSameDay($post->fresh()->updated_at), 'It is not touching models related timestamps.');
        $this->assertTrue($future->isSameDay($user->fresh()->updated_at), 'It is not touching models related timestamps.');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTouchFollowsTheCurrentOwnerWithoutLoadingTheLeaf(bool $preload): void
    {
        $previous = TouchingUser::create(['email' => 'first@example.com']);
        $current = TouchingUser::create(['email' => 'second@example.com']);
        $post = TouchingPost::create(['name' => 'Post', 'user_id' => $previous->id]);
        $comment = TouchingComment::create(['content' => 'Comment', 'post_id' => $post->id])->fresh();
        if ($preload) {
            $comment->load('post.user');
        }

        TouchingPost::whereKey($post->id)->update(['user_id' => $current->id]);
        CarbonImmutable::setTestNow($future = CarbonImmutable::now()->addDay());
        $connection = $comment->getConnection();
        $connection->enableQueryLog();
        $comment->touch();

        $queries = $connection->getQueryLog();
        $this->assertTrue($future->isSameDay($current->fresh()->updated_at));
        $this->assertFalse($future->isSameDay($previous->fresh()->updated_at));
        $this->assertCount(4, $queries);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testOnlyStoredOwnersCanPropagateConditionalTouches(bool $hasPost): void
    {
        $user = TouchingUser::create(['email' => 'owner@example.com']);
        if ($hasPost) {
            TouchingPost::create(['id' => 1, 'name' => 'Post', 'user_id' => $user->id]);
        } else {
            Eloquent::setEventDispatcher(new Dispatcher);
            ConditionalTouchingPost::saved(fn () => $this->fail('The default post was never saved.'));
        }

        $comment = new class extends TouchingComment {
            public function post(): BelongsTo
            {
                return $this->belongsTo(ConditionalTouchingPost::class, 'post_id')->withDefault();
            }
        };
        $comment->post_id = 1;
        CarbonImmutable::setTestNow($future = CarbonImmutable::now()->addDay());
        $comment->touchOwners();

        $this->assertSame($hasPost, $future->isSameDay($user->fresh()->updated_at));
    }

    public function testTouchingIsSkippedWhenTheOwnerDoesNotExist(): void
    {
        $before = CarbonImmutable::now();

        $user = TouchingUser::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $post = TouchingPost::create(['id' => 1, 'name' => 'Parent Post', 'user_id' => 1]);

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        // The comment points at a post that doesn't exist, so there is nothing to touch up the chain.
        $comment = TouchingComment::create(['content' => 'Comment content', 'post_id' => 99]);

        $this->assertTrue($comment->exists);
        $this->assertTrue($before->isSameDay($post->fresh()->updated_at));
        $this->assertTrue($before->isSameDay($user->fresh()->updated_at));
        $this->assertFalse($future->isSameDay($post->fresh()->updated_at));
    }

    public function testDeletingChildModelTouchesParentTimestamps(): void
    {
        $before = CarbonImmutable::now();

        $user = TouchingUser::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $post = TouchingPost::create(['name' => 'Parent Post', 'user_id' => 1]);

        $this->assertTrue($before->isSameDay($user->updated_at));
        $this->assertTrue($before->isSameDay($post->updated_at));

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        $post->delete();

        $this->assertTrue($future->isSameDay($user->fresh()->updated_at), 'It is not touching models related timestamps.');
    }

    public function testTouchingChildModelUpdatesParentsTimestamps(): void
    {
        $before = CarbonImmutable::now();

        $user = TouchingUser::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $post = TouchingPost::create(['id' => 1, 'name' => 'Parent Post', 'user_id' => 1]);

        $this->assertTrue($before->isSameDay($user->updated_at));
        $this->assertTrue($before->isSameDay($post->updated_at));

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        $post->touch();

        $this->assertTrue($future->isSameDay($post->fresh()->updated_at), 'It is not touching model own timestamps.');
        $this->assertTrue($future->isSameDay($user->fresh()->updated_at), 'It is not touching models related timestamps.');
    }

    public function testTouchingChildModelRespectsParentNoTouching(): void
    {
        $before = CarbonImmutable::now();

        $user = TouchingUser::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $post = TouchingPost::create(['id' => 1, 'name' => 'Parent Post', 'user_id' => 1]);

        $this->assertTrue($before->isSameDay($user->updated_at));
        $this->assertTrue($before->isSameDay($post->updated_at));

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        TouchingUser::withoutTouching(function () use ($post) {
            $post->touch();
        });

        $this->assertTrue(
            $future->isSameDay($post->fresh()->updated_at),
            'It is not touching model own timestamps in withoutTouching scope.'
        );

        $this->assertTrue(
            $before->isSameDay($user->fresh()->updated_at),
            'It is touching model own timestamps in withoutTouching scope, when it should not.'
        );
    }

    public function testUpdatingChildPostRespectsNoTouchingDefinition(): void
    {
        $before = CarbonImmutable::now();

        $user = TouchingUser::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $post = TouchingPost::create(['name' => 'Parent Post', 'user_id' => 1]);

        $this->assertTrue($before->isSameDay($user->updated_at));
        $this->assertTrue($before->isSameDay($post->updated_at));

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        TouchingUser::withoutTouching(function () use ($post) {
            $post->update(['name' => 'Updated']);
        });

        $this->assertTrue($future->isSameDay($post->fresh()->updated_at), 'It is not touching model own timestamps when it should.');
        $this->assertTrue($before->isSameDay($user->fresh()->updated_at), 'It is touching models relationships when it should be disabled.');
    }

    public function testUpdatingModelInTheDisabledScopeTouchesItsOwnTimestamps(): void
    {
        $before = CarbonImmutable::now();

        $user = TouchingUser::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $post = TouchingPost::create(['name' => 'Parent Post', 'user_id' => 1]);

        $this->assertTrue($before->isSameDay($user->updated_at));
        $this->assertTrue($before->isSameDay($post->updated_at));

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        Model::withoutTouching(function () use ($post) {
            $post->update(['name' => 'Updated']);
        });

        $this->assertTrue($future->isSameDay($post->fresh()->updated_at), 'It is touching models when it should be disabled.');
        $this->assertTrue($before->isSameDay($user->fresh()->updated_at), 'It is touching models when it should be disabled.');
    }

    public function testDeletingChildModelRespectsTheNoTouchingRule(): void
    {
        $before = CarbonImmutable::now();

        $user = TouchingUser::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $post = TouchingPost::create(['name' => 'Parent Post', 'user_id' => 1]);

        $this->assertTrue($before->isSameDay($user->updated_at));
        $this->assertTrue($before->isSameDay($post->updated_at));

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        TouchingUser::withoutTouching(function () use ($post) {
            $post->delete();
        });

        $this->assertTrue($before->isSameDay($user->fresh()->updated_at), 'It is touching models when it should be disabled.');
    }

    public function testRespectedMultiLevelTouchingChain(): void
    {
        $before = CarbonImmutable::now();

        $user = TouchingUser::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $post = TouchingPost::create(['id' => 1, 'name' => 'Parent Post', 'user_id' => 1]);

        $this->assertTrue($before->isSameDay($user->updated_at));
        $this->assertTrue($before->isSameDay($post->updated_at));

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        TouchingUser::withoutTouching(function () {
            TouchingComment::create(['content' => 'Comment content', 'post_id' => 1]);
        });

        $this->assertTrue($future->isSameDay($post->fresh()->updated_at), 'It is touching models when it should be disabled.');
        $this->assertTrue($before->isSameDay($user->fresh()->updated_at), 'It is touching models when it should be disabled.');
    }

    public function testTouchesGreatParentEvenWhenParentIsInNoTouchScope(): void
    {
        $before = CarbonImmutable::now();

        $user = TouchingUser::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $post = TouchingPost::create(['id' => 1, 'name' => 'Parent Post', 'user_id' => 1]);

        $this->assertTrue($before->isSameDay($user->updated_at));
        $this->assertTrue($before->isSameDay($post->updated_at));

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        TouchingPost::withoutTouching(function () {
            TouchingComment::create(['content' => 'Comment content', 'post_id' => 1]);
        });

        $this->assertTrue($before->isSameDay($post->fresh()->updated_at), 'It is touching models when it should be disabled.');
        $this->assertTrue($future->isSameDay($user->fresh()->updated_at), 'It is touching models when it should be disabled.');
    }

    public function testCanNestCallsOfNoTouching(): void
    {
        $before = CarbonImmutable::now();

        $user = TouchingUser::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $post = TouchingPost::create(['id' => 1, 'name' => 'Parent Post', 'user_id' => 1]);

        $this->assertTrue($before->isSameDay($user->updated_at));
        $this->assertTrue($before->isSameDay($post->updated_at));

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        TouchingUser::withoutTouching(function () {
            TouchingPost::withoutTouching(function () {
                TouchingComment::create(['content' => 'Comment content', 'post_id' => 1]);
            });
        });

        $this->assertTrue($before->isSameDay($post->fresh()->updated_at), 'It is touching models when it should be disabled.');
        $this->assertTrue($before->isSameDay($user->fresh()->updated_at), 'It is touching models when it should be disabled.');
    }

    public function testCanPassArrayOfModelsToIgnore(): void
    {
        $before = CarbonImmutable::now();

        $user = TouchingUser::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $post = TouchingPost::create(['id' => 1, 'name' => 'Parent Post', 'user_id' => 1]);

        $this->assertTrue($before->isSameDay($user->updated_at));
        $this->assertTrue($before->isSameDay($post->updated_at));

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        Model::withoutTouchingOn([TouchingUser::class, TouchingPost::class], function () {
            TouchingComment::create(['content' => 'Comment content', 'post_id' => 1]);
        });

        $this->assertTrue($before->isSameDay($post->fresh()->updated_at), 'It is touching models when it should be disabled.');
        $this->assertTrue($before->isSameDay($user->fresh()->updated_at), 'It is touching models when it should be disabled.');
    }

    public function testWhenBaseModelIsIgnoredAllChildModelsAreIgnored(): void
    {
        $this->assertFalse(Model::isIgnoringTouch());
        $this->assertFalse(IgnoringTouchUser::isIgnoringTouch());

        Model::withoutTouching(function () {
            $this->assertTrue(Model::isIgnoringTouch());
            $this->assertTrue(IgnoringTouchUser::isIgnoringTouch());
        });

        $this->assertFalse(IgnoringTouchUser::isIgnoringTouch());
        $this->assertFalse(Model::isIgnoringTouch());
    }

    public function testChildModelsAreIgnored(): void
    {
        $this->assertFalse(Model::isIgnoringTouch());
        $this->assertFalse(IgnoringTouchUser::isIgnoringTouch());
        $this->assertFalse(IgnoringTouchPost::isIgnoringTouch());

        IgnoringTouchUser::withoutTouching(function () {
            $this->assertFalse(Model::isIgnoringTouch());
            $this->assertFalse(IgnoringTouchPost::isIgnoringTouch());
            $this->assertTrue(IgnoringTouchUser::isIgnoringTouch());
        });

        $this->assertFalse(IgnoringTouchPost::isIgnoringTouch());
        $this->assertFalse(IgnoringTouchUser::isIgnoringTouch());
        $this->assertFalse(Model::isIgnoringTouch());
    }

    public function testPivotsCanBeRefreshed(): void
    {
        FriendLevel::create(['id' => 1, 'level' => 'acquaintance']);
        FriendLevel::create(['id' => 2, 'level' => 'friend']);

        $user = User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        $user->friends()->create(['id' => 2, 'email' => 'abigailotwell@gmail.com'], ['friend_level_id' => 1]);

        $pivot = $user->friends[0]->pivot;

        // Simulate a change that happened externally
        DB::table('friends')->where('user_id', 1)->where('friend_id', 2)->update([
            'friend_level_id' => 2,
        ]);

        $this->assertInstanceOf(Pivot::class, $freshPivot = $pivot->fresh());
        $this->assertEquals(2, $freshPivot->friend_level_id);

        $this->assertSame($pivot, $pivot->refresh());
        $this->assertEquals(2, $pivot->friend_level_id);
    }

    public function testMorphPivotsCanBeRefreshed(): void
    {
        $post = Post::create(['name' => 'MorphToMany Post', 'user_id' => 1]);
        $post->tags()->create(['id' => 1, 'name' => 'News']);

        $pivot = $post->tags[0]->pivot;

        // Simulate a change that happened externally
        DB::table('taggables')
            ->where([
                'taggable_type' => Post::class,
                'taggable_id' => 1,
                'tag_id' => 1,
            ])
            ->update([
                'taxonomy' => 'primary',
            ]);

        $this->assertInstanceOf(MorphPivot::class, $freshPivot = $pivot->fresh());
        $this->assertSame('primary', $freshPivot->taxonomy);

        $this->assertSame($pivot, $pivot->refresh());
        $this->assertSame('primary', $pivot->taxonomy);
    }

    public function testTouchingChaperonedChildModelUpdatesParentTimestamps(): void
    {
        $before = CarbonImmutable::now();

        $one = TouchingCategory::create(['id' => 1, 'name' => 'One']);
        $two = $one->children()->create(['id' => 2, 'name' => 'Two']);

        $this->assertTrue($before->isSameDay($one->updated_at));
        $this->assertTrue($before->isSameDay($two->updated_at));

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        $two->touch();

        $this->assertTrue($future->isSameDay($two->fresh()->updated_at), 'It is not touching model own timestamps.');
        $this->assertTrue($future->isSameDay($one->fresh()->updated_at), 'It is not touching chaperoned models related timestamps.');
    }

    public function testTouchingBiDirectionalChaperonedModelUpdatesAllRelatedTimestamps(): void
    {
        $before = CarbonImmutable::now();

        TouchingCategory::insert([
            ['id' => 1, 'name' => 'One', 'parent_id' => null, 'created_at' => $before, 'updated_at' => $before],
            ['id' => 2, 'name' => 'Two', 'parent_id' => 1, 'created_at' => $before, 'updated_at' => $before],
            ['id' => 3, 'name' => 'Three', 'parent_id' => 1, 'created_at' => $before, 'updated_at' => $before],
            ['id' => 4, 'name' => 'Four', 'parent_id' => 2, 'created_at' => $before, 'updated_at' => $before],
        ]);

        $one = TouchingCategory::find(1);
        [$two, $three] = $one->children;
        [$four] = $two->children;

        $this->assertTrue($before->isSameDay($one->updated_at));
        $this->assertTrue($before->isSameDay($two->updated_at));
        $this->assertTrue($before->isSameDay($three->updated_at));
        $this->assertTrue($before->isSameDay($four->updated_at));

        CarbonImmutable::setTestNow($future = $before->addDays(3));

        // Touch a random model and check that all of the others have been updated
        $models = tap([$one, $two, $three, $four], shuffle(...));
        $target = array_shift($models);
        $target->touch();

        $this->assertTrue($future->isSameDay($target->fresh()->updated_at), 'It is not touching model own timestamps.');

        while ($next = array_shift($models)) {
            $this->assertTrue(
                $future->isSameDay($next->fresh()->updated_at),
                'It is not touching related models timestamps.'
            );
        }
    }

    public function testCanFillAndInsert(): void
    {
        DB::enableQueryLog();
        CarbonImmutable::setTestNow('2025-03-15T07:32:00Z');

        $this->assertTrue(User::fillAndInsert([
            ['email' => 'taylor@laravel.com', 'birthday' => null],
            ['email' => 'nuno@laravel.com', 'birthday' => new CarbonImmutable('1980-01-01')],
            ['email' => 'tim@laravel.com', 'birthday' => '1987-11-01', 'created_at' => '2025-01-02T02:00:55', 'updated_at' => CarbonImmutable::parse('2025-02-19T11:41:13')],
        ]));

        $this->assertCount(1, DB::getQueryLog());

        $this->assertCount(3, $users = User::get());

        $users->take(2)->each(function (User $user) {
            $this->assertEquals(CarbonImmutable::parse('2025-03-15T07:32:00Z'), $user->created_at);
            $this->assertEquals(CarbonImmutable::parse('2025-03-15T07:32:00Z'), $user->updated_at);
        });

        $tim = $users->firstWhere('email', 'tim@laravel.com');
        $this->assertEquals(CarbonImmutable::parse('2025-01-02T02:00:55'), $tim->created_at);
        $this->assertEquals(CarbonImmutable::parse('2025-02-19T11:41:13'), $tim->updated_at);

        $this->assertNull($users[0]->birthday);
        $this->assertSame(CarbonImmutable::class, $users[1]->birthday::class);
        $this->assertSame(CarbonImmutable::class, $users[2]->birthday::class);
        $this->assertSame('1987-11-01', $users[2]->birthday->format('Y-m-d'));

        DB::flushQueryLog();

        $this->assertTrue(WithJSON::fillAndInsert([
            ['id' => 1, 'json' => ['album' => 'Keep It Like a Secret', 'release_date' => '1999-02-02']],
            ['id' => 2, 'json' => (object) ['album' => 'You In Reverse', 'release_date' => '2006-04-11']],
        ]));

        $this->assertCount(1, DB::getQueryLog());

        $this->assertCount(2, $testsWithJson = WithJSON::get());

        $testsWithJson->each(function (WithJSON $testWithJson) {
            $this->assertIsArray($testWithJson->json);
            $this->assertArrayHasKey('album', $testWithJson->json);
        });
    }

    public function testCanFillAndInsertWithUniqueStringIds(): void
    {
        Str::createUuidsUsingSequence([
            '00000000-0000-7000-0000-000000000000',
            '11111111-0000-7000-0000-000000000000',
            '22222222-0000-7000-0000-000000000000',
        ]);

        $this->assertTrue(ModelWithUniqueStringIds::fillAndInsert([
            [
                'name' => 'Taylor', 'role' => IntBackedRole::Admin, 'role_string' => StringBackedRole::Admin,
            ],
            [
                'name' => 'Nuno', 'role' => 3, 'role_string' => 'admin',
            ],
            [
                'name' => 'Dries', 'uuid' => 'bbbb0000-0000-7000-0000-000000000000',
            ],
            [
                'name' => 'Chris',
            ],
        ]));

        $models = ModelWithUniqueStringIds::get();

        $taylor = $models->firstWhere('name', 'Taylor');
        $nuno = $models->firstWhere('name', 'Nuno');
        $dries = $models->firstWhere('name', 'Dries');
        $chris = $models->firstWhere('name', 'Chris');

        $this->assertEquals(IntBackedRole::Admin, $taylor->role);
        $this->assertEquals(StringBackedRole::Admin, $taylor->role_string);
        $this->assertSame('00000000-0000-7000-0000-000000000000', $taylor->uuid);

        $this->assertEquals(IntBackedRole::Admin, $nuno->role);
        $this->assertEquals(StringBackedRole::Admin, $nuno->role_string);
        $this->assertSame('11111111-0000-7000-0000-000000000000', $nuno->uuid);

        $this->assertEquals(IntBackedRole::User, $dries->role);
        $this->assertEquals(StringBackedRole::User, $dries->role_string);
        $this->assertSame('bbbb0000-0000-7000-0000-000000000000', $dries->uuid);

        $this->assertEquals(IntBackedRole::User, $chris->role);
        $this->assertEquals(StringBackedRole::User, $chris->role_string);
        $this->assertSame('22222222-0000-7000-0000-000000000000', $chris->uuid);
    }

    public function testFillAndInsertOrIgnore(): void
    {
        Str::createUuidsUsingSequence([
            '00000000-0000-7000-0000-000000000000',
            '11111111-0000-7000-0000-000000000000',
            '22222222-0000-7000-0000-000000000000',
        ]);

        $this->assertEquals(1, ModelWithUniqueStringIds::fillAndInsertOrIgnore([
            [
                'id' => 1, 'name' => 'Taylor', 'role' => IntBackedRole::Admin, 'role_string' => StringBackedRole::Admin,
            ],
        ]));

        $this->assertSame(1, ModelWithUniqueStringIds::fillAndInsertOrIgnore([
            [
                'id' => 1, 'name' => 'Taylor', 'role' => IntBackedRole::Admin, 'role_string' => StringBackedRole::Admin,
            ],
            [
                'id' => 2, 'name' => 'Nuno',
            ],
        ]));

        $models = ModelWithUniqueStringIds::get();
        $this->assertSame('00000000-0000-7000-0000-000000000000', $models->firstWhere('name', 'Taylor')->uuid);
        $this->assertSame(
            ['uuid' => '22222222-0000-7000-0000-000000000000', 'role' => IntBackedRole::User],
            $models->firstWhere('name', 'Nuno')->only('uuid', 'role')
        );
    }

    public function testFillAndInsertGetId(): void
    {
        Str::createUuidsUsingSequence([
            '00000000-0000-7000-0000-000000000000',
        ]);

        DB::enableQueryLog();

        $this->assertIsInt($newId = ModelWithUniqueStringIds::fillAndInsertGetId([
            'name' => 'Taylor',
            'role' => IntBackedRole::Admin,
            'role_string' => StringBackedRole::Admin,
        ]));
        $this->assertCount(1, DB::getRawQueryLog());
        $this->assertSame($newId, ModelWithUniqueStringIds::sole()->id);
    }

    /**
     * Helpers...
     */

    /**
     * Get a database connection instance.
     */
    protected function connection(string $connection = 'default'): ConnectionInterface
    {
        return Eloquent::getConnectionResolver()->connection($connection);
    }

    /**
     * Get a schema builder instance.
     */
    protected function schema(string $connection = 'default'): SchemaBuilder
    {
        return $this->connection($connection)->getSchemaBuilder();
    }
}

/**
 * Eloquent Models...
 */
class User extends Eloquent
{
    protected ?string $table = 'users';

    protected array $casts = ['birthday' => 'datetime'];

    protected array $guarded = [];

    public function friends()
    {
        return $this->belongsToMany(self::class, 'friends', 'user_id', 'friend_id');
    }

    public function friendsOne()
    {
        return $this->belongsToMany(self::class, 'friends', 'user_id', 'friend_id')->wherePivot('user_id', 1);
    }

    public function friendsTwo()
    {
        return $this->belongsToMany(self::class, 'friends', 'user_id', 'friend_id')->wherePivot('user_id', 2);
    }

    public function posts()
    {
        return $this->hasMany(Post::class, 'user_id');
    }

    public function post()
    {
        return $this->hasOne(Post::class, 'user_id');
    }

    public function photos()
    {
        return $this->morphMany(Photo::class, 'imageable');
    }

    public function postWithPhotos()
    {
        return $this->post()->join('photo', function ($join) {
            $join->on('photo.imageable_id', 'post.id');
            $join->where('photo.imageable_type', 'Post');
        });
    }

    public function achievements()
    {
        return $this->belongsToMany(Achievement::class);
    }
}

class UserWithInstanceCount extends User
{
    public static int $instances = 0;

    /**
     * Count model instances created while consuming the cursor.
     */
    public function __construct(array $attributes = [])
    {
        ++static::$instances;

        parent::__construct($attributes);
    }
}

class UserWithCustomFriendPivot extends User
{
    public function friends()
    {
        return $this->belongsToMany(User::class, 'friends', 'user_id', 'friend_id')
            ->using(FriendPivot::class)->withPivot('user_id', 'friend_id', 'friend_level_id');
    }
}

class UserWithSpaceInColumnName extends User
{
    protected ?string $table = 'users_with_space_in_column_name';
}

class NonIncrementing extends Eloquent
{
    protected ?string $table = 'non_incrementing_users';

    protected array $guarded = [];

    public bool $incrementing = false;

    public bool $timestamps = false;
}

class NonIncrementingSecond extends NonIncrementing
{
    protected UnitEnum|string|null $connection = 'second_connection';
}

class UserWithGlobalScope extends User
{
    public static function boot(): void
    {
        parent::boot();

        static::addGlobalScope(function ($builder) {
            $builder->with('posts');
        });
    }
}

class UserWithOmittingGlobalScope extends User
{
    public static function boot(): void
    {
        parent::boot();

        static::addGlobalScope(function ($builder) {
            $builder->where('email', '!=', 'taylorotwell@gmail.com');
        });
    }
}

class UserWithGlobalScopeRemovingOtherScope extends Eloquent
{
    use SoftDeletes;

    protected ?string $table = 'soft_deleted_users';

    protected array $guarded = [];

    public static function boot(): void
    {
        static::addGlobalScope(function ($builder) {
            $builder->withoutGlobalScope(SoftDeletingScope::class);
        });

        parent::boot();
    }
}

class UniqueUser extends Eloquent
{
    protected ?string $table = 'unique_users';

    protected array $casts = ['birthday' => 'datetime'];

    protected array $guarded = [];
}

class UniqueUserWithCustomKey extends UniqueUser
{
    public bool $incrementing = false;

    protected ?string $primaryKey = 'screen_name';

    protected string $keyType = 'string';
}

class Post extends Eloquent
{
    protected ?string $table = 'posts';

    protected array $guarded = [];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function photos()
    {
        return $this->morphMany(Photo::class, 'imageable');
    }

    public function childPosts()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function parentPost()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function tags()
    {
        return $this->morphToMany(Tag::class, 'taggable', Taggable::class, null, 'tag_id')->withPivot('taxonomy');
    }
}

class Taggable extends MorphPivot
{
    protected ?string $table = 'taggables';
}

class Tag extends Eloquent
{
    protected ?string $table = 'tags';

    protected array $guarded = [];
}

class FriendLevel extends Eloquent
{
    protected ?string $table = 'friend_levels';

    protected array $guarded = [];
}

class Photo extends Eloquent
{
    protected ?string $table = 'photos';

    protected array $guarded = [];

    public function imageable()
    {
        return $this->morphTo();
    }
}

class UserWithStringCastId extends User
{
    protected array $casts = [
        'id' => 'string',
    ];
}

class UserWithCustomDateSerialization extends User
{
    protected function serializeDate(DateTimeInterface $date): string
    {
        return $date->format('d-m-y');
    }
}

class Order extends Eloquent
{
    protected array $guarded = [];

    protected ?string $table = 'test_orders';

    protected array $with = ['item'];

    public function item()
    {
        return $this->morphTo();
    }
}

class Item extends Eloquent
{
    protected array $guarded = [];

    protected ?string $table = 'test_items';

    protected UnitEnum|string|null $connection = 'second_connection';
}

class WithJSON extends Eloquent
{
    protected array $guarded = [];

    protected ?string $table = 'with_json';

    public bool $timestamps = false;

    protected array $casts = [
        'json' => 'array',
    ];
}

class ReplicatedUser extends User
{
    protected UnitEnum|string|null $connection = 'replicated';
}

class StringableKey implements Stringable
{
    /**
     * Create a stringable model key.
     */
    public function __construct(protected string $value)
    {
    }

    /**
     * Get the string key.
     */
    public function __toString(): string
    {
        return $this->value;
    }
}

class Counter extends Eloquent
{
    protected ?string $table = 'counters';

    protected array $guarded = [];
}

class GeneratedUser extends Eloquent
{
    protected array $refreshes = ['name'];

    public bool $timestamps = false;

    public static ?string $createdName = null;

    public static ?string $updatedName = null;

    protected ?string $table = 'generated_users';

    protected array $guarded = [];

    /**
     * Record the name seen by the created and updated events.
     */
    protected function fireModelEvent(string $event, bool $halt = true): mixed
    {
        if ($event === 'created') {
            static::$createdName = $this->name;
        } elseif ($event === 'updated') {
            static::$updatedName = $this->name;
        }

        return parent::fireModelEvent($event, $halt);
    }
}

class GeneratedTotal extends Eloquent
{
    protected array $refreshes = ['total'];

    public bool $timestamps = false;

    protected ?string $table = 'generated_totals';

    protected array $guarded = [];

    protected array $casts = [
        'options' => AsArrayObject::class,
    ];

    /**
     * Get the cached summary of the total.
     */
    protected function summary(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value, array $attributes): object => (object) ['total' => $attributes['total']],
            set: fn (object $value): array => ['total' => $value->total],
        );
    }
}

class GeneratedTotalWithPosts extends GeneratedTotal
{
    protected array $with = ['posts'];

    /**
     * Get the posts eager loaded with the total.
     */
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class, 'user_id');
    }
}

class IncrementedGeneratedTotal extends GeneratedTotal
{
    protected array $refreshes = ['total', 'note'];

    public static ?int $updatingKey = null;

    /**
     * Change the key once while the model is updating.
     */
    protected function fireModelEvent(string $event, bool $halt = true): mixed
    {
        if ($event === 'updating' && static::$updatingKey !== null) {
            $this->id = static::$updatingKey;
            static::$updatingKey = null;
        }

        return parent::fireModelEvent($event, $halt);
    }
}

class GeneratedMembership extends Pivot
{
    protected array $refreshes = ['total'];

    public bool $timestamps = false;

    protected ?string $table = 'generated_memberships';
}

class FriendPivot extends Pivot
{
    protected ?string $table = 'friends';

    protected array $guarded = [];

    public bool $timestamps = false;

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function friend()
    {
        return $this->belongsTo(User::class);
    }

    public function level()
    {
        return $this->belongsTo(FriendLevel::class, 'friend_level_id');
    }
}

class TouchingUser extends Eloquent
{
    protected ?string $table = 'users';

    protected array $guarded = [];
}

class TouchingPost extends Eloquent
{
    protected ?string $table = 'posts';

    protected array $guarded = [];

    protected array $touches = [
        'user',
    ];

    public function user()
    {
        return $this->belongsTo(TouchingUser::class, 'user_id');
    }
}

class ConditionalTouchingPost extends TouchingPost
{
    protected array $touches = [];

    public function getTouchedRelations(): array
    {
        return $this->user_id ? ['user'] : [];
    }
}

class TouchingComment extends Eloquent
{
    protected ?string $table = 'comments';

    protected array $guarded = [];

    protected array $touches = [
        'post',
    ];

    public function post()
    {
        return $this->belongsTo(TouchingPost::class, 'post_id');
    }
}

class TouchingCategory extends Eloquent
{
    protected ?string $table = 'categories';

    protected array $guarded = [];

    protected array $touches = [
        'parent',
        'children',
    ];

    public function parent()
    {
        return $this->belongsTo(TouchingCategory::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(TouchingCategory::class, 'parent_id')->chaperone();
    }
}

class Achievement extends Eloquent
{
    public bool $timestamps = false;

    protected ?string $table = 'achievements';

    protected array $guarded = [];

    protected array $attributes = ['status' => null];

    public function users()
    {
        return $this->belongsToMany(User::class);
    }
}

class ModelWithUniqueStringIds extends Eloquent
{
    use HasUuids;

    public bool $timestamps = false;

    protected ?string $table = 'users_having_uuids';

    protected array $attributes = [
        'role' => IntBackedRole::User,
        'role_string' => StringBackedRole::User,
    ];

    protected function casts(): array
    {
        return [
            'role' => IntBackedRole::class,
            'role_string' => StringBackedRole::class,
        ];
    }

    public function uniqueIds(): array
    {
        return ['uuid'];
    }
}

enum IntBackedRole: int
{
    case User = 1;
    case Admin = 3;
}

enum StringBackedRole: string
{
    case User = 'user';
    case Admin = 'admin';
}

enum EloquentTestUserId: int
{
    case One = 1;
    case Two = 2;
    case Three = 3;
}
