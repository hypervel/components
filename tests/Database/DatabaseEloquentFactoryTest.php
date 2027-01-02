<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseEloquentFactoryTest;

use BadMethodCallException;
use Faker\Factory as FakerFactory;
use Faker\Generator;
use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Capsule\Manager as DB;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Eloquent\Attributes\CollectedBy;
use Hypervel\Database\Eloquent\Attributes\UseEloquentBuilder;
use Hypervel\Database\Eloquent\Attributes\UseFactory;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Casts\AsStringable;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Factories\Attributes\UseModel;
use Hypervel\Database\Eloquent\Factories\CrossJoinSequence;
use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\Factories\Sequence;
use Hypervel\Database\Eloquent\Model as Eloquent;
use Hypervel\Database\Eloquent\ModelWriteCanceledException;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Events\Dispatcher;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\Str;
use Hypervel\Tests\Database\Fixtures\Models\Money\Price;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Database\Factories\PostFactory as BlogPostFactory;
use Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Models\Post as BlogPost;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;

use function array_filter;
use function json_decode;
use function str_starts_with;
use function strtoupper;

class DatabaseEloquentFactoryTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $container = Container::getInstance();
        $container->singleton(Generator::class, function (Container $app, array $parameters): Generator {
            return FakerFactory::create('en_US');
        });
        $app = Double::for(Application::class, override: true)->strict();
        $app->allows('getNamespace')->returns('App\\');
        $container->instance(Application::class, $app->instance());

        $db = new DB;

        $db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $db->bootEloquent();
        $db->setAsGlobal();

        $this->createSchema();
        Factory::expandRelationshipsByDefault();
    }

    public function testIntegerBackedConnectionEnumIsExposedAsAString(): void
    {
        $factory = (new UserFactory)->connection(FactoryConnectionName::Zero);

        $this->assertSame('0', $factory->getConnectionName());
    }

    /**
     * Setup the database schema.
     */
    public function createSchema()
    {
        $this->schema()->create('users', function ($table) {
            $table->increments('id');
            $table->string('name');
            $table->string('options')->nullable();
            $table->timestamps();
        });

        $this->schema()->create('posts', function ($table) {
            $table->increments('id');
            $table->foreignId('user_id');
            $table->string('title');
            $table->softDeletes();
            $table->timestamps();
        });

        $this->schema()->create('comments', function ($table) {
            $table->increments('id');
            $table->foreignId('commentable_id');
            $table->string('commentable_type');
            $table->foreignId('user_id');
            $table->string('body');
            $table->softDeletes();
            $table->timestamps();
        });

        $this->schema()->create('roles', function ($table) {
            $table->increments('id');
            $table->string('name');
            $table->timestamps();
        });

        $this->schema()->create('role_user', function ($table) {
            $table->foreignId('role_id');
            $table->foreignId('user_id');
            $table->string('admin')->default('N');
            $table->json('meta')->nullable();
        });
    }

    /**
     * Tear down the database schema.
     */
    protected function tearDown(): void
    {
        $this->schema()->drop('users');

        parent::tearDown();
    }

    public function testBasicModelCanBeCreated(): void
    {
        $user = UserFactory::new()->create();
        $this->assertInstanceOf(Eloquent::class, $user);

        $user = UserFactory::new()->createOne();
        $this->assertInstanceOf(Eloquent::class, $user);

        $user = UserFactory::new()->create(['name' => 'Taylor Otwell']);
        $this->assertInstanceOf(Eloquent::class, $user);
        $this->assertSame('Taylor Otwell', $user->name);

        $user = UserFactory::new()->set('name', 'Taylor Otwell')->create();
        $this->assertInstanceOf(Eloquent::class, $user);
        $this->assertSame('Taylor Otwell', $user->name);

        $users = UserFactory::new()->createMany([
            ['name' => 'Taylor Otwell'],
            ['name' => 'Jeffrey Way'],
        ]);
        $this->assertInstanceOf(Collection::class, $users);
        $this->assertCount(2, $users);
        $this->assertSame('Taylor Otwell', $users[0]->name);
        $this->assertSame('Jeffrey Way', $users[1]->name);

        $users = UserFactory::new()->createMany(2);
        $this->assertInstanceOf(Collection::class, $users);
        $this->assertCount(2, $users);
        $this->assertInstanceOf(User::class, $users->first());

        $factory = UserFactory::times(2);
        $users = $factory->createMany();
        $this->assertInstanceOf(Collection::class, $users);
        $this->assertCount(2, $users);
        $this->assertInstanceOf(User::class, $users->first());

        $users = $factory->createMany();
        $this->assertInstanceOf(Collection::class, $users);
        $this->assertCount(2, $users);
        $this->assertInstanceOf(User::class, $users->first());

        $users = UserFactory::times(3)->createMany([
            ['name' => 'Taylor Otwell'],
            ['name' => 'Jeffrey Way'],
        ]);
        $this->assertInstanceOf(Collection::class, $users);
        $this->assertCount(2, $users);
        $this->assertInstanceOf(User::class, $users->first());

        $users = UserFactory::new()->createMany();
        $this->assertInstanceOf(Collection::class, $users);
        $this->assertCount(1, $users);
        $this->assertInstanceOf(User::class, $users->first());

        $users = UserFactory::times(10)->create();
        $this->assertCount(10, $users);
    }

    public function testExpandedClosureAttributesAreResolvedAndPassedToClosures(): void
    {
        $user = UserFactory::new()->create([
            'name' => function () {
                return 'taylor';
            },
            'options' => function ($attributes) {
                return $attributes['name'] . '-options';
            },
        ]);

        $this->assertSame('taylor-options', $user->options);
    }

    public function testExpandedClosureAttributeReturningAFactoryIsResolved(): void
    {
        $post = PostFactory::new()->create([
            'title' => 'post',
            'user_id' => fn (array $attributes): UserFactory => UserFactory::new([
                'options' => $attributes['title'] . '-options',
            ]),
        ]);

        $this->assertSame('post-options', $post->user->options);
    }

    public function testMakeCreatesUnpersistedModelInstance(): void
    {
        $user = UserFactory::new()->makeOne();
        $this->assertInstanceOf(Eloquent::class, $user);

        $user = UserFactory::new()->make(['name' => 'Taylor Otwell']);

        $this->assertInstanceOf(Eloquent::class, $user);
        $this->assertSame('Taylor Otwell', $user->name);
        $this->assertCount(0, User::all());
    }

    public function testMakeManyCreatesUnpersistedModelInstances(): void
    {
        $users = UserFactory::new()->makeMany([
            ['name' => 'Taylor Otwell'],
            ['name' => 'Jeffrey Way'],
        ]);

        $this->assertInstanceOf(Collection::class, $users);
        $this->assertCount(2, $users);
        $this->assertSame('Taylor Otwell', $users[0]->name);
        $this->assertSame('Jeffrey Way', $users[1]->name);
        $this->assertCount(0, User::all());

        $factory = UserFactory::times(2);
        $users = $factory->makeMany(3);
        $this->assertInstanceOf(Collection::class, $users);
        $this->assertCount(3, $users);
        $this->assertInstanceOf(User::class, $users->first());
        $this->assertCount(2, $factory->makeMany());
        $this->assertCount(0, User::all());

        $users = UserFactory::new()->makeMany();
        $this->assertInstanceOf(Collection::class, $users);
        $this->assertCount(1, $users);
        $this->assertCount(0, User::all());
    }

    public function testCreateManyAndMakeManyReturnTheModelCollection(): void
    {
        $users = CollectedUserFactory::new()->createMany(2);
        $this->assertInstanceOf(CollectedUserCollection::class, $users);
        $this->assertCount(2, $users);

        $users = CollectedUserFactory::new()->createMany([]);
        $this->assertInstanceOf(CollectedUserCollection::class, $users);
        $this->assertCount(0, $users);

        $users = CollectedUserFactory::new()->makeMany(2);
        $this->assertInstanceOf(CollectedUserCollection::class, $users);
        $this->assertCount(2, $users);

        $users = CollectedUserFactory::new()->makeMany([]);
        $this->assertInstanceOf(CollectedUserCollection::class, $users);
        $this->assertCount(0, $users);

        $this->assertCount(2, CollectedUser::all());
    }

    public function testCreateManyQuietlyReturnsTheModelCollectionWithoutEvents(): void
    {
        Eloquent::setEventDispatcher(new Dispatcher);

        $created = 0;
        CollectedUser::created(function () use (&$created) {
            ++$created;
        });

        $users = CollectedUserFactory::new()->createManyQuietly(2);

        $this->assertInstanceOf(CollectedUserCollection::class, $users);
        $this->assertCount(2, $users);
        $this->assertSame(0, $created);
    }

    public function testCreateManyAndMakeManyDoNotAutomaticallyEagerLoadRelationships(): void
    {
        Eloquent::automaticallyEagerLoadRelationships();

        try {
            foreach ([CollectedUserFactory::new()->createMany(2), CollectedUserFactory::new()->makeMany(2)] as $users) {
                $this->assertInstanceOf(CollectedUserCollection::class, $users);

                foreach ($users as $user) {
                    $this->assertFalse($user->hasRelationAutoloadCallback());
                }
            }

            $this->assertTrue(Eloquent::isAutomaticallyEagerLoadingRelationships());
        } finally {
            Eloquent::automaticallyEagerLoadRelationships(false);
        }
    }

    public function testBasicModelAttributesCanBeCreated(): void
    {
        $user = UserFactory::new()->raw();
        $this->assertIsArray($user);

        $user = UserFactory::new()->raw(['name' => 'Taylor Otwell']);
        $this->assertIsArray($user);
        $this->assertSame('Taylor Otwell', $user['name']);
    }

    public function testExpandedModelAttributesCanBeCreated(): void
    {
        $post = PostFactory::new()->raw();
        $this->assertIsArray($post);

        $post = PostFactory::new()->raw(['title' => 'Test Title']);
        $this->assertIsArray($post);
        $this->assertIsInt($post['user_id']);
        $this->assertSame('Test Title', $post['title']);
    }

    public function testLazyModelAttributesCanBeCreated(): void
    {
        $userFunction = UserFactory::new()->lazy();
        $this->assertIsCallable($userFunction);
        $this->assertInstanceOf(Eloquent::class, $userFunction());

        $userFunction = UserFactory::new()->lazy(['name' => 'Taylor Otwell']);
        $this->assertIsCallable($userFunction);

        $user = $userFunction();
        $this->assertInstanceOf(Eloquent::class, $user);
        $this->assertSame('Taylor Otwell', $user->name);
    }

    public function testMultipleModelAttributesCanBeCreated(): void
    {
        $posts = PostFactory::times(10)->raw();
        $this->assertIsArray($posts);

        $this->assertCount(10, $posts);
    }

    public function testModelAttributesCanBeCreatedWithACountOfZero(): void
    {
        $posts = PostFactory::new()->count(0)->raw();

        $this->assertSame([], $posts);
    }

    public function testAfterCreatingAndMakingCallbacksAreCalled(): void
    {
        $user = UserFactory::new()
            ->afterMaking(function ($user) {
                $_SERVER['__test.user.making'] = $user;
            })
            ->afterCreating(function ($user) {
                $_SERVER['__test.user.creating'] = $user;
            })
            ->create();

        $this->assertSame($user, $_SERVER['__test.user.making']);
        $this->assertSame($user, $_SERVER['__test.user.creating']);

        unset($_SERVER['__test.user.making'], $_SERVER['__test.user.creating']);
    }

    public function testCanceledFactorySaveStopsBeforeChildrenAndCallbacks(): void
    {
        Eloquent::setEventDispatcher(new Dispatcher);
        User::creating(static fn () => false);
        $factory = UserFactory::new()
            ->has(PostFactory::new()->afterMaking(fn () => $this->fail('Created a child for an unsaved user.')), 'posts')
            ->afterCreating(fn () => $this->fail('Ran afterCreating for an unsaved user.'));

        $this->expectException(ModelWriteCanceledException::class);
        $factory->create();
    }

    public function testWithoutAfterMakingRemovesCallbacks(): void
    {
        $user = UserFactory::new()
            ->afterMaking(function ($user) {
                $_SERVER['__test.user.making'] = $user;
            })
            ->withoutAfterMaking()
            ->create();

        $this->assertArrayNotHasKey('__test.user.making', $_SERVER);
    }

    public function testWithoutAfterCreatingRemovesCallbacks(): void
    {
        $user = UserFactory::new()
            ->afterCreating(function ($user) {
                $_SERVER['__test.user.creating'] = $user;
            })
            ->withoutAfterCreating()
            ->create();

        $this->assertArrayNotHasKey('__test.user.creating', $_SERVER);
    }

    public function testWithoutAfterMakingRemovesConfigureCallbacks(): void
    {
        $user = UserWithCallbacksFactory::new()
            ->withoutAfterMaking()
            ->create();

        $this->assertArrayNotHasKey('__test.user.making', $_SERVER);
        $this->assertSame($user, $_SERVER['__test.user.creating']);

        unset($_SERVER['__test.user.creating']);
    }

    public function testWithoutAfterCreatingRemovesConfigureCallbacks(): void
    {
        $user = UserWithCallbacksFactory::new()
            ->withoutAfterCreating()
            ->create();

        $this->assertSame($user, $_SERVER['__test.user.making']);
        $this->assertArrayNotHasKey('__test.user.creating', $_SERVER);

        unset($_SERVER['__test.user.making']);
    }

    public function testPrependingStatePreservesExplicitStateAndTheOriginalFactory(): void
    {
        $factory = UserFactory::new()->state(['name' => 'explicit']);

        $derived = $factory->prependState(['name' => 'prepended', 'options' => 'derived'])->make();
        $original = $factory->make();

        $this->assertSame('explicit', $derived->name);
        $this->assertSame('derived', $derived->options);
        $this->assertSame('explicit', $original->name);
        $this->assertNull($original->options);
    }

    public function testStateAcceptsStaticClosuresAndFirstClassCallables(): void
    {
        $sequence = new Sequence(['name' => 'Taylor']);

        $user = UserFactory::new()
            ->state($sequence(...))
            ->state(static fn (array $attributes) => ['name' => $attributes['name'] . ' Otwell'])
            ->make();

        $this->assertSame('Taylor Otwell', $user->name);
    }

    public function testHasManyRelationship(): void
    {
        $users = UserFactory::times(10)
            ->has(
                PostFactory::times(3)
                    ->state(function ($attributes, $user) {
                        // Test parent is passed to child state mutations...
                        $_SERVER['__test.post.state-user'] = $user;

                        return [];
                    })
                    // Test parents passed to callback...
                    ->afterCreating(function ($post, $user) {
                        $_SERVER['__test.post.creating-post'] = $post;
                        $_SERVER['__test.post.creating-user'] = $user;
                    }),
                'posts'
            )
            ->create();

        $this->assertCount(10, User::all());
        $this->assertCount(30, Post::all());
        $this->assertCount(3, User::latest()->first()->posts);

        $this->assertInstanceOf(Eloquent::class, $_SERVER['__test.post.creating-post']);
        $this->assertInstanceOf(Eloquent::class, $_SERVER['__test.post.creating-user']);
        $this->assertInstanceOf(Eloquent::class, $_SERVER['__test.post.state-user']);

        unset($_SERVER['__test.post.creating-post'], $_SERVER['__test.post.creating-user'], $_SERVER['__test.post.state-user']);
    }

    public function testHasManyRelationshipWithInverseSetsTheParentOnChildren(): void
    {
        $posts = new Collection;

        $user = UserFactory::new()
            ->has(PostFactory::times(2)->afterCreating(fn ($post) => $posts->push($post)), 'postsWithInverse')
            ->create();

        $this->assertCount(2, $posts);

        foreach ($posts as $post) {
            $this->assertTrue($post->relationLoaded('user'));
            $this->assertSame($user, $post->user);
        }
    }

    public function testMorphManyRelationshipWithInverseSetsTheParentOnChildren(): void
    {
        $comments = new Collection;

        $post = PostFactory::new()
            ->has(CommentFactory::times(2)->afterCreating(fn ($comment) => $comments->push($comment)), 'commentsWithInverse')
            ->create();

        $this->assertCount(2, $comments);

        foreach ($comments as $comment) {
            $this->assertTrue($comment->relationLoaded('commentable'));
            $this->assertSame($post, $comment->commentable);
        }
    }

    public function testHasManyRelationshipWithoutInverseDoesNotSetTheParentOnChildren(): void
    {
        $posts = new Collection;

        UserFactory::new()
            ->has(PostFactory::new()->afterCreating(fn ($post) => $posts->push($post)), 'posts')
            ->create();

        $this->assertFalse($posts->sole()->relationLoaded('user'));
    }

    public function testHasManyRelationshipWithInverseDoesNotSetTheParentWhenTheChildBelongsToAnotherModel(): void
    {
        $other = UserFactory::new()->create();
        $posts = new Collection;

        UserFactory::new()
            ->has(
                PostFactory::new()
                    ->afterMaking(fn ($post) => $post->user_id = $other->id)
                    ->afterCreating(fn ($post) => $posts->push($post)),
                'postsWithInverse'
            )
            ->create();

        $this->assertFalse($posts->sole()->relationLoaded('user'));
        $this->assertTrue($posts->sole()->user->is($other));
    }

    public function testHasManyRelationshipWithInverseSetsTheParentBeforeConfiguredAfterMakingCallbacks(): void
    {
        $factory = new class extends PostFactory {
            public static array $users = [];

            public function configure(): static
            {
                return $this->afterMaking(function ($post): void {
                    static::$users[] = $post->user;
                });
            }
        };

        DB::connection()->enableQueryLog();

        // The child factory is shared by both parents...
        $users = UserFactory::times(2)->has($factory::new()->count(2), 'postsWithInverse')->create();

        $this->assertEmpty(array_filter(
            DB::connection()->getQueryLog(),
            fn ($query) => str_starts_with($query['query'], 'select'),
        ));

        $this->assertCount(4, $factory::$users);
        $this->assertSame($users[0], $factory::$users[0]);
        $this->assertSame($users[0], $factory::$users[1]);
        $this->assertSame($users[1], $factory::$users[2]);
        $this->assertSame($users[1], $factory::$users[3]);
    }

    public function testHasManyRelationshipWithInverseKeepsTheParentAssociatedByAnAfterMakingCallback(): void
    {
        $other = UserFactory::new()->create();
        $posts = new Collection;

        UserFactory::new()
            ->has(
                PostFactory::new()
                    ->afterMaking(fn ($post) => $post->user()->associate($other))
                    ->afterCreating(fn ($post) => $posts->push($post)),
                'postsWithInverse'
            )
            ->create();

        $this->assertTrue($posts->sole()->relationLoaded('user'));
        $this->assertSame($other, $posts->sole()->user);
        $this->assertEquals($other->id, $posts->sole()->user_id);
    }

    public function testMorphManyRelationshipWithInverseDoesNotSetTheParentWhenTheMorphTypeChanges(): void
    {
        $comments = new Collection;

        $post = PostFactory::new()
            ->has(
                CommentFactory::new()
                    ->afterMaking(fn ($comment) => $comment->commentable_type = User::class)
                    ->afterCreating(fn ($comment) => $comments->push($comment)),
                'commentsWithInverse'
            )
            ->create();

        $this->assertEquals($post->id, $comments->sole()->commentable_id);
        $this->assertFalse($comments->sole()->relationLoaded('commentable'));
        $this->assertInstanceOf(User::class, $comments->sole()->commentable);
    }

    #[TestWith(['0012', '12'])]
    #[TestWith(['0012', 12])]
    #[TestWith([1.0, 1.000000000000001])]
    #[TestWith(['', null])]
    public function testHasManyRelationshipWithInverseDoesNotSetTheParentWhenTheKeyChangesToALooselyEqualValue(float|string $parentKey, float|int|string|null $childKey): void
    {
        User::resolveRelationUsing('parent', fn (User $user) => $user->belongsTo(User::class, 'options', 'name'));
        User::resolveRelationUsing('children', fn (User $user) => $user->hasMany(User::class, 'options', 'name')->chaperone('parent'));

        $children = new Collection;

        UserFactory::new(['name' => $parentKey])
            ->has(
                UserFactory::new()
                    ->afterMaking(fn ($child) => $child->options = $childKey)
                    ->afterCreating(fn ($child) => $children->push($child)),
                'children'
            )
            ->create();

        $this->assertFalse($children->sole()->relationLoaded('parent'));
        $this->assertNull($children->sole()->parent);
    }

    #[TestWith([[], ['options' => Name::class]])]
    #[TestWith([['name' => Name::class], []])]
    public function testHasManyRelationshipWithInverseSetsTheParentWhenAKeyIsCastToAnEnum(array $parentCasts, array $childCasts): void
    {
        User::resolveRelationUsing('parent', fn (User $user) => $user->belongsTo(User::class, 'options', 'name'));
        User::resolveRelationUsing('children', fn (User $user) => $user->hasMany(User::class, 'options', 'name')->chaperone('parent'));

        $children = new Collection;

        $parent = UserFactory::new(['name' => 'totwell'])
            ->afterMaking(fn ($parent) => $parent->mergeCasts($parentCasts))
            ->has(
                UserFactory::new()
                    ->afterMaking(fn ($child) => $child->mergeCasts($childCasts))
                    ->afterCreating(fn ($child) => $children->push($child)),
                'children'
            )
            ->create();

        $this->assertTrue($children->sole()->relationLoaded('parent'));
        $this->assertSame($parent, $children->sole()->parent);
    }

    public function testBelongsToRelationship(): void
    {
        $posts = PostFactory::times(3)
            ->for(UserFactory::new(['name' => 'Taylor Otwell']), 'user')
            ->create();

        $this->assertCount(3, $posts->filter(function ($post) {
            return $post->user->name === 'Taylor Otwell';
        }));

        $this->assertCount(1, User::all());
        $this->assertCount(3, Post::all());
    }

    public function testPostsShareTheSameParentWhenItsKeyIsZero(): void
    {
        $posts = PostFactory::times(2)->for(UserFactory::new(['id' => 0]))->create();

        $this->assertSame([0, 0], $posts->pluck('user_id')->all());
    }

    public function testBelongsToRelationshipWithExistingModelInstance(): void
    {
        $user = UserFactory::new(['name' => 'Taylor Otwell'])->create();
        $posts = PostFactory::times(3)
            ->for($user, 'user')
            ->create();

        $this->assertCount(3, $posts->filter(function ($post) use ($user) {
            return $post->user->is($user);
        }));

        $this->assertCount(1, User::all());
        $this->assertCount(3, Post::all());
    }

    public function testBelongsToRelationshipWithExistingModelInstanceWithRelationshipNameImpliedFromModel(): void
    {
        $user = UserFactory::new(['name' => 'Taylor Otwell'])->create();
        $posts = PostFactory::times(3)
            ->for($user)
            ->create();

        $this->assertCount(3, $posts->filter(function ($post) use ($user) {
            return $post->factoryTestUser->is($user);
        }));

        $this->assertCount(1, User::all());
        $this->assertCount(3, Post::all());
    }

    public function testMorphToRelationship(): void
    {
        $posts = CommentFactory::times(3)
            ->for(PostFactory::new(['title' => 'Test Title']), 'commentable')
            ->create();

        $this->assertSame('Test Title', Post::first()->title);
        $this->assertCount(3, Post::first()->comments);

        $this->assertCount(1, Post::all());
        $this->assertCount(3, Comment::all());
    }

    public function testMorphToRelationshipWithExistingModelInstance(): void
    {
        $post = PostFactory::new(['title' => 'Test Title'])->create();
        $posts = CommentFactory::times(3)
            ->for($post, 'commentable')
            ->create();

        $this->assertSame('Test Title', Post::first()->title);
        $this->assertCount(3, Post::first()->comments);

        $this->assertCount(1, Post::all());
        $this->assertCount(3, Comment::all());
    }

    public function testBelongsToRelationshipWithExistingModelInstanceSetsTheRelation(): void
    {
        $user = UserFactory::new()->create();
        $posts = PostFactory::times(2)->for($user, 'user')->create();

        DB::connection()->enableQueryLog();

        foreach ($posts as $post) {
            $this->assertTrue($post->relationLoaded('user'));
            $this->assertSame($user, $post->user);
        }

        $this->assertEmpty(DB::connection()->getQueryLog());
    }

    public function testBelongsToRelationshipWithFactorySetsTheCreatedParentAsTheRelation(): void
    {
        $posts = PostFactory::times(2)->for(UserFactory::new(), 'user')->make();

        $this->assertTrue($posts[0]->relationLoaded('user'));
        $this->assertTrue($posts[0]->user->is(User::sole()));
        $this->assertSame($posts[0]->user, $posts[1]->user);
    }

    public function testBelongsToRelationshipSharesTheCreatedParentWhenItsKeyIsZero(): void
    {
        Post::resolveRelationUsing('namesake', fn (Post $post) => $post->belongsTo(User::class, 'title', 'name'));

        $posts = PostFactory::times(2)->for(UserFactory::new()->state(['name' => '0']), 'namesake')->make(['user_id' => 1]);

        $this->assertSame(1, User::count());
        $this->assertSame($posts[0]->namesake, $posts[1]->namesake);
    }

    #[TestWith([Name::class])]
    #[TestWith([AsStringable::class])]
    public function testBelongsToRelationshipSetsTheRelationWhenTheParentKeyIsCastToAnObject(string $cast): void
    {
        Post::resolveRelationUsing('namesake', fn (Post $post) => $post->belongsTo(User::class, 'title', 'name'));

        $user = UserFactory::new()->create(['name' => 'totwell'])->mergeCasts(['name' => $cast]);
        $post = PostFactory::new()->for($user, 'namesake')->make(['user_id' => 1]);

        $this->assertTrue($post->relationLoaded('namesake'));
        $this->assertSame($user, $post->namesake);
        $this->assertEquals($user->name, $post->title);
    }

    public function testMorphToRelationshipWithExistingModelInstanceSetsTheRelation(): void
    {
        $post = PostFactory::new()->create();
        $comment = CommentFactory::new()->for($post, 'commentable')->create();

        $this->assertTrue($comment->relationLoaded('commentable'));
        $this->assertSame($post, $comment->commentable);
    }

    public function testBelongsToRelationshipSetsTheRecycledModelAsTheRelation(): void
    {
        $user = UserFactory::new()->create();
        $post = PostFactory::new()->for(UserFactory::new(), 'user')->recycle($user)->create();

        $this->assertSame($user, $post->user);
        $this->assertSame(1, User::count());
    }

    public function testBelongsToRelationshipIsNotSetWhenAStateChangesTheForeignKey(): void
    {
        [$user, $other] = UserFactory::times(2)->create();
        $post = PostFactory::new()->for($user, 'user')->state(['user_id' => $other->id])->create();

        $this->assertFalse($post->relationLoaded('user'));
        $this->assertTrue($post->user->is($other));
    }

    public function testBelongsToRelationshipIsNotSetWhenAnAfterMakingCallbackChangesTheForeignKey(): void
    {
        [$user, $other] = UserFactory::times(2)->create();
        $post = PostFactory::new()
            ->for($user, 'user')
            ->afterMaking(fn ($post) => $post->user_id = $other->id)
            ->create();

        $this->assertFalse($post->relationLoaded('user'));
        $this->assertTrue($post->user->is($other));
    }

    #[TestWith(['0012', '12'])]
    #[TestWith(['0012', 12])]
    #[TestWith([1.0, 1.000000000000001])]
    #[TestWith(['', null])]
    public function testBelongsToRelationshipIsNotSetWhenAnAfterMakingCallbackChangesTheKeyToALooselyEqualValue(float|string $parentKey, float|int|string|null $childKey): void
    {
        Post::resolveRelationUsing('namesake', fn (Post $post) => $post->belongsTo(User::class, 'title', 'name'));

        $post = PostFactory::new()
            ->for(UserFactory::new()->create(['name' => $parentKey]), 'namesake')
            ->afterMaking(fn ($post) => $post->title = $childKey)
            ->make();

        $this->assertFalse($post->relationLoaded('namesake'));
    }

    public function testBelongsToRelationshipIsNotSetWhenAnAfterMakingCallbackChangesAnUnsavedParentKeyToZero(): void
    {
        $post = PostFactory::new()
            ->for(UserFactory::new()->make(), 'user')
            ->afterMaking(fn ($post) => $post->user_id = 0)
            ->make();

        $this->assertFalse($post->relationLoaded('user'));
    }

    public function testBelongsToRelationshipIsKeptWhenAnAfterMakingCallbackCastsTheForeignKeyToAString(): void
    {
        $user = UserFactory::new()->create();
        $post = PostFactory::new()
            ->for($user, 'user')
            ->afterMaking(fn ($post) => $post->user_id = (string) $post->user_id)
            ->make();

        $this->assertTrue($post->relationLoaded('user'));
        $this->assertSame($user, $post->user);
    }

    public function testParentRelationshipIsSetWhenItsIntegerKeyIsWrittenDifferently(): void
    {
        $posts = new Collection;
        $post = PostFactory::new()
            ->afterMaking(fn ($post) => $post->mergeCasts(['user_id' => 'integer']))
            ->afterCreating(fn ($post) => $posts->push($post));

        $user = UserFactory::new(['id' => '01'])
            ->afterMaking(fn ($user) => $user->setIncrementing(false))
            ->has($post, 'postsWithInverse')
            ->create();

        $post->for($user, 'user')->create();

        $this->assertCount(2, $posts);

        foreach ($posts as $post) {
            $this->assertTrue($post->relationLoaded('user'));
            $this->assertSame($user, $post->user);
        }
    }

    public function testBelongsToRelationshipIsSetBeforeConfiguredAfterMakingCallbacks(): void
    {
        $factory = new class extends PostFactory {
            public function configure(): static
            {
                return $this->afterMaking(fn ($post) => $post->title = $post->user->name);
            }
        };

        $user = UserFactory::new()->create();

        DB::connection()->enableQueryLog();

        $posts = $factory::new()->count(2)->for($user, 'user')->make();

        $this->assertEmpty(DB::connection()->getQueryLog());

        foreach ($posts as $post) {
            $this->assertSame($user, $post->user);
            $this->assertSame($user->name, $post->title);
        }
    }

    public function testBelongsToRelationshipKeepsTheParentAssociatedByAnAfterMakingCallback(): void
    {
        [$user, $other] = UserFactory::times(2)->create();
        $post = PostFactory::new()
            ->for($user, 'user')
            ->afterMaking(fn ($post) => $post->user()->associate($other))
            ->create();

        $this->assertTrue($post->relationLoaded('user'));
        $this->assertSame($other, $post->user);
        $this->assertEquals($other->id, $post->user_id);
    }

    public function testBelongsToRelationshipSetsAnUnsavedParentSavedByAnAfterMakingCallback(): void
    {
        $user = UserFactory::new()->make();
        $post = PostFactory::new()
            ->for($user, 'user')
            ->afterMaking(function ($post) {
                $post->user->save();
                $post->user()->associate($post->user);
            })
            ->create();

        $this->assertTrue($post->relationLoaded('user'));
        $this->assertSame($user, $post->user);
    }

    public function testMultipleBelongsToRelationshipsAreCheckedIndependentlyAfterMaking(): void
    {
        [$user, $other] = UserFactory::times(2)->create();
        $post = PostFactory::new()->for($user, 'user')->create();

        $comment = CommentFactory::new()
            ->for($post, 'commentable')
            ->for($user, 'user')
            ->afterMaking(fn ($comment) => $comment->user_id = $other->id)
            ->create();

        $this->assertSame($post, $comment->commentable);
        $this->assertFalse($comment->relationLoaded('user'));
        $this->assertTrue($comment->user->is($other));
    }

    public function testMorphToRelationshipIsNotSetWhenAnAfterMakingCallbackChangesTheMorphType(): void
    {
        $user = UserFactory::new()->create();
        $post = PostFactory::new()->for($user, 'user')->create();
        $this->assertEquals($user->id, $post->id);

        $comment = CommentFactory::new()
            ->for($post, 'commentable')
            ->afterMaking(fn ($comment) => $comment->commentable_type = $user->getMorphClass())
            ->create();

        $this->assertFalse($comment->relationLoaded('commentable'));
        $this->assertTrue($comment->commentable->is($user));
    }

    public function testBelongsToRelationshipDoesNotAffectRawAttributes(): void
    {
        $user = UserFactory::new()->create();
        $attributes = PostFactory::new()->for($user, 'user')->raw();

        $this->assertSame($user->id, $attributes['user_id']);
        $this->assertArrayNotHasKey('user', $attributes);
    }

    public function testBelongsToManyRelationship(): void
    {
        $users = UserFactory::times(3)
            ->hasAttached(
                RoleFactory::times(3)->afterCreating(function ($role, $user) {
                    $_SERVER['__test.role.creating-role'] = $role;
                    $_SERVER['__test.role.creating-user'] = $user;
                }),
                ['admin' => 'Y'],
                'roles'
            )
            ->create();

        $this->assertCount(9, Role::all());

        $user = User::latest()->first();

        $this->assertCount(3, $user->roles);
        $this->assertSame('Y', $user->roles->first()->pivot->admin);

        $this->assertInstanceOf(Role::class, $_SERVER['__test.role.creating-role']);
        $this->assertInstanceOf(User::class, $_SERVER['__test.role.creating-user']);

        unset($_SERVER['__test.role.creating-role'], $_SERVER['__test.role.creating-user']);
    }

    public function testBelongsToManyRelationshipRelatedModelsSetOnInstanceWhenTouchingOwner(): void
    {
        $user = UserFactory::new()->create();
        $role = RoleFactory::new()->hasAttached($user, [], 'users')->create();

        $this->assertCount(1, $role->users);
    }

    public function testRelationCanBeLoadedBeforeModelIsCreated(): void
    {
        $user = UserFactory::new(['name' => 'Taylor Otwell'])->createOne();

        $post = PostFactory::new()
            ->for($user, 'user')
            ->afterMaking(function (Post $post) {
                $post->load('user');
            })
            ->createOne();

        $this->assertTrue($post->relationLoaded('user'));
        $this->assertTrue($post->user->is($user));

        $this->assertCount(1, User::all());
        $this->assertCount(1, Post::all());
    }

    public function testStoreClearsAnEmptyRelationWithANumericName(): void
    {
        $user = UserFactory::new()
            ->afterMaking(static fn (User $user) => $user->setRelation('2024', new Collection))
            ->createOne();

        $this->assertFalse($user->relationLoaded('2024'));
    }

    public function testBelongsToManyRelationshipWithExistingModelInstances(): void
    {
        $roles = RoleFactory::times(3)
            ->afterCreating(function ($role) {
                $_SERVER['__test.role.creating-role'] = $role;
            })
            ->create();
        UserFactory::times(3)
            ->hasAttached($roles, ['admin' => 'Y'], 'roles')
            ->create();

        $this->assertCount(3, Role::all());

        $user = User::latest()->first();

        $this->assertCount(3, $user->roles);
        $this->assertSame('Y', $user->roles->first()->pivot->admin);

        $this->assertInstanceOf(Role::class, $_SERVER['__test.role.creating-role']);

        unset($_SERVER['__test.role.creating-role']);
    }

    public function testBelongsToManyRelationshipWithExistingModelInstancesUsingArray(): void
    {
        $roles = RoleFactory::times(3)
            ->afterCreating(function ($role) {
                $_SERVER['__test.role.creating-role'] = $role;
            })
            ->create();
        UserFactory::times(3)
            ->hasAttached($roles->toArray(), ['admin' => 'Y'], 'roles')
            ->create();

        $this->assertCount(3, Role::all());

        $user = User::latest()->first();

        $this->assertCount(3, $user->roles);
        $this->assertSame('Y', $user->roles->first()->pivot->admin);

        $this->assertInstanceOf(Role::class, $_SERVER['__test.role.creating-role']);

        unset($_SERVER['__test.role.creating-role']);
    }

    public function testBelongsToManyRelationshipWithExistingModelKeys(): void
    {
        $scope = [];

        $roles = RoleFactory::times(3)
            ->afterCreating(function (Role $role) use (&$scope): void {
                $scope['__test.role.creating-role'] = $role;
            })
            ->create();
        UserFactory::times(3)
            ->hasAttached($roles->modelKeys(), ['admin' => 'Y'], 'roles')
            ->create();

        $this->assertCount(3, Role::all());

        $user = User::latest()->first();

        $this->assertCount(3, $user->roles);
        $this->assertSame('Y', $user->roles->first()->pivot->admin);

        $this->assertInstanceOf(Role::class, $scope['__test.role.creating-role']);
    }

    public function testBelongsToManyRelationshipWithExistingModelInstancesWithRelationshipNameImpliedFromModel(): void
    {
        $roles = RoleFactory::times(3)
            ->afterCreating(function ($role) {
                $_SERVER['__test.role.creating-role'] = $role;
            })
            ->create();
        UserFactory::times(3)
            ->hasAttached($roles, ['admin' => 'Y'])
            ->create();

        $this->assertCount(3, Role::all());

        $user = User::latest()->first();

        $this->assertCount(3, $user->factoryTestRoles);
        $this->assertSame('Y', $user->factoryTestRoles->first()->pivot->admin);

        $this->assertInstanceOf(Role::class, $_SERVER['__test.role.creating-role']);

        unset($_SERVER['__test.role.creating-role']);
    }

    public function testBelongsToManyRelationshipWithPivotJsonColumn(): void
    {
        $user = UserFactory::new()
            ->hasAttached(RoleFactory::new(), ['meta' => ['foo' => 'bar']], 'factoryTestRoles')
            ->create();

        $this->assertCount(1, $user->factoryTestRoles);
        $this->assertSame(['foo' => 'bar'], $user->factoryTestRoles[0]->pivot->meta);
    }

    public function testBelongsToManyRelationshipWithPivotArrays(): void
    {
        $user = UserFactory::new()
            ->hasAttached(RoleFactory::new(), [['admin' => 'Y'], ['admin' => 'N', 'meta' => ['foo' => 'bar']]], 'factoryTestRoles')
            ->create();

        $this->assertCount(2, $user->factoryTestRoles);
        $this->assertSame('Y', $user->factoryTestRoles[0]->pivot->admin);
        $this->assertSame('N', $user->factoryTestRoles[1]->pivot->admin);
        $this->assertSame(['foo' => 'bar'], $user->factoryTestRoles[1]->pivot->meta);
    }

    public function testSequences(): void
    {
        $users = UserFactory::times(2)->sequence(
            ['name' => 'Taylor Otwell'],
            ['name' => 'Abigail Otwell'],
        )->create();

        $this->assertSame('Taylor Otwell', $users[0]->name);
        $this->assertSame('Abigail Otwell', $users[1]->name);

        $user = UserFactory::new()
            ->hasAttached(
                RoleFactory::times(4),
                new Sequence(['admin' => 'Y'], ['admin' => 'N']),
                'roles'
            )
            ->create();

        $this->assertCount(4, $user->roles);

        $this->assertCount(2, $user->roles->filter(function ($role) {
            return $role->pivot->admin === 'Y';
        }));

        $this->assertCount(2, $user->roles->filter(function ($role) {
            return $role->pivot->admin === 'N';
        }));

        $users = UserFactory::times(2)->sequence(function ($sequence) {
            return ['name' => 'index: ' . $sequence->index];
        })->create();

        $this->assertSame('index: 0', $users[0]->name);
        $this->assertSame('index: 1', $users[1]->name);
    }

    public function testCountedSequence(): void
    {
        $factory = UserFactory::new()->forEachSequence(
            ['name' => 'Taylor Otwell'],
            ['name' => 'Abigail Otwell'],
            ['name' => 'Dayle Rees']
        );

        $class = new ReflectionClass($factory);
        $prop = $class->getProperty('count');
        $value = $prop->getValue($factory);

        $this->assertSame(3, $value);
    }

    public function testSequenceWithHasManyRelationship(): void
    {
        $users = UserFactory::times(2)
            ->sequence(
                ['name' => 'Abigail Otwell'],
                ['name' => 'Taylor Otwell'],
            )
            ->has(
                PostFactory::times(3)
                    ->state(['title' => 'Post'])
                    ->sequence(function ($sequence, $attributes, $user) {
                        return ['title' => $user->name . ' ' . $attributes['title'] . ' ' . ($sequence->index % 3 + 1)];
                    }),
                'posts'
            )
            ->create();

        $this->assertCount(2, User::all());
        $this->assertCount(6, Post::all());
        $this->assertCount(3, User::latest()->first()->posts);
        $this->assertEquals(
            [
                'Abigail Otwell Post 1',
                'Abigail Otwell Post 2',
                'Abigail Otwell Post 3',
                'Taylor Otwell Post 1',
                'Taylor Otwell Post 2',
                'Taylor Otwell Post 3',
            ],
            Post::orderBy('title')->pluck('title')->all()
        );
    }

    public function testCrossJoinSequences(): void
    {
        $assert = function ($users) {
            $assertions = [
                ['first_name' => 'Thomas', 'last_name' => 'Anderson'],
                ['first_name' => 'Thomas', 'last_name' => 'Smith'],
                ['first_name' => 'Agent', 'last_name' => 'Anderson'],
                ['first_name' => 'Agent', 'last_name' => 'Smith'],
            ];

            foreach ($assertions as $key => $assertion) {
                $this->assertSame(
                    $assertion,
                    $users[$key]->only('first_name', 'last_name'),
                );
            }
        };

        $usersByClass = UserFactory::times(4)
            ->state(
                new CrossJoinSequence(
                    [['first_name' => 'Thomas'], ['first_name' => 'Agent']],
                    [['last_name' => 'Anderson'], ['last_name' => 'Smith']],
                ),
            )
            ->make();

        $assert($usersByClass);

        $usersByMethod = UserFactory::times(4)
            ->crossJoinSequence(
                [['first_name' => 'Thomas'], ['first_name' => 'Agent']],
                [['last_name' => 'Anderson'], ['last_name' => 'Smith']],
            )
            ->make();

        $assert($usersByMethod);
    }

    public function testCrossJoinSequencePreservesNumericAttributeNames(): void
    {
        $sequence = new CrossJoinSequence([['2024' => 1]], [['2024' => 2, '0' => 3]]);

        $this->assertSame(['2024' => 2, '0' => 3], $sequence());
    }

    public function testResolveNestedModelFactories(): void
    {
        Factory::useNamespace('Factories\\');

        $resolves = [
            'App\Foo' => 'Factories\FooFactory',
            'App\Models\Foo' => 'Factories\FooFactory',
            'App\Models\Nested\Foo' => 'Factories\Nested\FooFactory',
            'App\Models\Really\Nested\Foo' => 'Factories\Really\Nested\FooFactory',
        ];

        foreach ($resolves as $model => $factory) {
            $this->assertEquals($factory, Factory::resolveFactoryName($model));
        }
    }

    public function testResolveNestedModelNameFromFactory(): void
    {
        $app = Double::for(Application::class, override: true)->strict();
        $app->expects('getNamespace')->returns('Hypervel\Tests\Database\Fixtures\\');
        Container::getInstance()->instance(Application::class, $app->instance());

        Factory::useNamespace('Hypervel\Tests\Database\Fixtures\Factories\\');

        $factory = Price::factory();

        $this->assertSame(Price::class, $factory->modelName());
    }

    public function testResolveNonAppNestedModelFactories(): void
    {
        $app = Double::for(Application::class, override: true)->strict();
        $app->allows('getNamespace')->returns('Foo\\');
        Container::getInstance()->instance(Application::class, $app->instance());

        Factory::useNamespace('Factories\\');

        $resolves = [
            'Foo\Bar' => 'Factories\BarFactory',
            'Foo\Models\Bar' => 'Factories\BarFactory',
            'Foo\Models\Nested\Bar' => 'Factories\Nested\BarFactory',
            'Foo\Models\Really\Nested\Bar' => 'Factories\Really\Nested\BarFactory',
        ];

        foreach ($resolves as $model => $factory) {
            $this->assertEquals($factory, Factory::resolveFactoryName($model));
        }
    }

    public function testResolveModuleModelFactories(): void
    {
        Container::getInstance()->instance(ModuleRegistry::class, ModuleFixtures::registry());

        $namespace = 'Hypervel\Tests\Foundation\Fixtures\Modules\Blog\\';

        $resolves = [
            $namespace . 'Post' => $namespace . 'Database\Factories\PostFactory',
            $namespace . 'Models\Post' => $namespace . 'Database\Factories\PostFactory',
            $namespace . 'Models\Nested\Post' => $namespace . 'Database\Factories\Nested\PostFactory',
        ];

        foreach ($resolves as $model => $factory) {
            $this->assertEquals($factory, Factory::resolveFactoryName($model));
        }
    }

    public function testResolveModuleModelNameFromFactory(): void
    {
        Container::getInstance()->instance(ModuleRegistry::class, ModuleFixtures::registry());

        $factory = BlogPost::factory();

        $this->assertInstanceOf(BlogPostFactory::class, $factory);
        $this->assertSame(BlogPost::class, $factory->modelName());
    }

    public function testNameGuessingCallbacksTakePrecedenceInsideModules(): void
    {
        Container::getInstance()->instance(ModuleRegistry::class, ModuleFixtures::registry());

        Factory::guessFactoryNamesUsing(fn (): string => UserFactory::class);
        Factory::guessModelNamesUsing(fn (): string => User::class);

        $this->assertSame(UserFactory::class, Factory::resolveFactoryName(BlogPost::class));
        $this->assertSame(User::class, BlogPostFactory::new()->modelName());
    }

    public function testModelHasFactory(): void
    {
        $this->assertInstanceOf(UserFactory::class, User::factory());
    }

    public function testDynamicHasAndForMethods(): void
    {
        Factory::guessFactoryNamesUsing(function ($model) {
            return $model . 'Factory';
        });

        $user = UserFactory::new()->hasPosts(3)->create();

        $this->assertCount(3, $user->posts);
        $this->assertCount(2, UserFactory::new()->hasPosts('2')->create()->posts);

        $post = PostFactory::new()
            ->forAuthor(['name' => 'Taylor Otwell'])
            ->hasComments(2)
            ->create();

        $this->assertInstanceOf(User::class, $post->author);
        $this->assertSame('Taylor Otwell', $post->author->name);
        $this->assertCount(2, $post->comments);
    }

    public function testDynamicHasMethodsWithMultipleArrays(): void
    {
        Factory::guessFactoryNamesUsing(function ($model) {
            return $model . 'Factory';
        });

        $user = UserFactory::new()
            ->hasPosts(['title' => 'First Post'], ['title' => 'Second Post'], ['title' => 'Third Post'])
            ->create();

        $this->assertCount(3, $user->posts);
        $this->assertSame('First Post', $user->posts[0]->title);
        $this->assertSame('Second Post', $user->posts[1]->title);
        $this->assertSame('Third Post', $user->posts[2]->title);
    }

    public function testCanBeMacroable(): void
    {
        $factory = UserFactory::new();
        $factory->macro('getFoo', function () {
            return 'Hello World';
        });

        $this->assertSame('Hello World', $factory->getFoo());
    }

    public function testFactoryCanConditionallyExecuteCode(): void
    {
        $factory = UserFactory::new();
        $callback = static fn () => 'called';

        $this->assertSame('called', $factory->when(true, $callback));
        $this->assertSame($factory, $factory->when(false, $callback));
        $this->assertSame('called', $factory->unless(false, $callback));
        $this->assertSame($factory, $factory->unless(true, $callback));
    }

    public function testDynamicTrashedStateForSoftdeletesModels(): void
    {
        $now = CarbonImmutable::create(2020, 6, 7, 8, 9);
        CarbonImmutable::setTestNow($now);
        $post = PostFactory::new()->trashed()->create();

        $this->assertTrue($post->deleted_at->equalTo($now->subDay()));

        $deleted_at = CarbonImmutable::create(2020, 1, 2, 3, 4, 5);
        $post = PostFactory::new()->trashed($deleted_at)->create();

        $this->assertTrue($deleted_at->equalTo($post->deleted_at));
    }

    public function testDynamicTrashedStateRespectsExistingState(): void
    {
        $now = CarbonImmutable::create(2020, 6, 7, 8, 9);
        CarbonImmutable::setTestNow($now);
        $comment = CommentFactory::new()->trashed()->create();

        $this->assertTrue($comment->deleted_at->equalTo($now->subWeek()));
    }

    public function testDynamicTrashedStateThrowsExceptionWhenNotASoftdeletesModel(): void
    {
        $this->expectException(BadMethodCallException::class);
        UserFactory::new()->trashed()->create();
    }

    public function testModelInstancesCanBeUsedInPlaceOfNestedFactories(): void
    {
        Factory::guessFactoryNamesUsing(function ($model) {
            return $model . 'Factory';
        });

        $user = UserFactory::new()->create();
        $post = PostFactory::new()
            ->recycle($user)
            ->hasComments(2)
            ->create();

        $this->assertSame(1, User::count());
        $this->assertEquals($user->id, $post->user_id);
        $this->assertEquals($user->id, $post->comments[0]->user_id);
        $this->assertEquals($user->id, $post->comments[1]->user_id);
    }

    public function testForMethodRecyclesModels(): void
    {
        Factory::guessFactoryNamesUsing(function ($model) {
            return $model . 'Factory';
        });

        $user = UserFactory::new()->create();
        $post = PostFactory::new()
            ->recycle($user)
            ->for(UserFactory::new())
            ->create();

        $this->assertSame(1, User::count());
    }

    public function testHasMethodDoesNotReassignTheParent(): void
    {
        Factory::guessFactoryNamesUsing(function ($model) {
            return $model . 'Factory';
        });

        $post = PostFactory::new()->create();
        $user = UserFactory::new()
            ->recycle($post)
            // The recycled post already belongs to a user, so it shouldn't be recycled here.
            ->has(PostFactory::new(), 'posts')
            ->create();

        $this->assertSame(2, Post::count());
    }

    public function testMultipleModelsCanBeProvidedToRecycle(): void
    {
        Factory::guessFactoryNamesUsing(function ($model) {
            return $model . 'Factory';
        });

        $users = UserFactory::new()->count(3)->create();

        $posts = PostFactory::new()
            ->recycle($users)
            ->for(UserFactory::new())
            ->has(CommentFactory::new()->count(5), 'comments')
            ->count(2)
            ->create();

        $this->assertSame(3, User::count());
    }

    public function testRecycledModelsCanBeCombinedWithMultipleCalls(): void
    {
        Factory::guessFactoryNamesUsing(function ($model) {
            return $model . 'Factory';
        });

        $users = UserFactory::new()
            ->count(2)
            ->create();
        $posts = PostFactory::new()
            ->recycle($users)
            ->count(2)
            ->create();
        $additionalUser = UserFactory::new()
            ->create();
        $additionalPost = PostFactory::new()
            ->recycle($additionalUser)
            ->create();

        $this->assertSame(3, User::count());
        $this->assertSame(3, Post::count());

        $comments = CommentFactory::new()
            ->recycle($users)
            ->recycle($posts)
            ->recycle([$additionalUser, $additionalPost])
            ->count(5)
            ->create();

        $this->assertSame(3, User::count());
        $this->assertSame(3, Post::count());
    }

    public function testRecycledModelsDoNotLeakIntoLaterCallsOnTheSameFactory(): void
    {
        Factory::guessFactoryNamesUsing(function (string $model): string {
            return $model . 'Factory';
        });

        $user = UserFactory::new()->create();

        $factory = PostFactory::new()
            ->has(CommentFactory::new()->count(2), 'comments');

        $factory->recycle($user)->create();
        $post = $factory->create();

        $this->assertCount(2, $post->comments);
        $this->assertNotContains($user->id, $post->comments->pluck('user_id'));
    }

    public function testRecyclingKeepsParentAndChildDefinitionsOnTheDerivedFactory(): void
    {
        $first = UserFactory::new()->create();
        $second = UserFactory::new()->create();
        $factory = PostFactory::new()
            ->for(UserFactory::new(), 'user')
            ->has(CommentFactory::new()->count(2), 'comments')
            ->count(2);

        foreach ([$first, $second] as $user) {
            $posts = $factory->recycle($user)->create();

            $this->assertSame([$user->id, $user->id], $posts->pluck('user_id')->all());
            foreach ($posts as $post) {
                $this->assertSame([$user->id, $user->id], $post->comments->pluck('user_id')->all());
            }
        }

        $posts = $factory->create();
        $userIds = $posts->pluck('user_id')
            ->merge($posts->flatMap(fn (Post $post): Collection => $post->comments)->pluck('user_id'));

        $this->assertNotContains($first->id, $userIds);
        $this->assertNotContains($second->id, $userIds);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testNestedFactoriesShareTheirExplicitParentAcrossTheGroup(bool $recycle): void
    {
        $factory = PostFactory::new()->count(3)->has(
            CommentFactory::new()->count(2)->for(UserFactory::new(), 'user'),
            'comments'
        );

        if ($recycle) {
            $factory = $factory->recycle(RoleFactory::new()->create());
        }

        $posts = $factory->create();
        $comments = $posts->flatMap(fn (Post $post): Collection => $post->comments);

        $this->assertCount(6, $comments);
        $this->assertCount(1, $comments->pluck('user_id')->unique());
    }

    public function testNoModelsCanBeProvidedToRecycle(): void
    {
        Factory::guessFactoryNamesUsing(function ($model) {
            return $model . 'Factory';
        });

        $posts = PostFactory::new()
            ->recycle([])
            ->count(2)
            ->create();

        $this->assertSame(2, Post::count());
        $this->assertSame(2, User::count());
    }

    public function testCanDisableRelationships(): void
    {
        $post = PostFactory::new()
            ->withoutParents()
            ->make();

        $this->assertNull($post->user_id);
    }

    public function testCanDisableRelationshipsExplicitlyByModelName(): void
    {
        $comment = CommentFactory::new()
            ->withoutParents([User::class])
            ->make();

        $this->assertNull($comment->user_id);
        $this->assertNotNull($comment->commentable->id);
    }

    public function testCanDisableRelationshipsExplicitlyByAttributeName(): void
    {
        $comment = CommentFactory::new()
            ->withoutParents(['user_id'])
            ->make();

        $this->assertNull($comment->user_id);
        $this->assertNotNull($comment->commentable->id);
    }

    public function testCanDisableRelationshipsExplicitlyByBothAttributeNameAndModelName(): void
    {
        $comment = CommentFactory::new()
            ->withoutParents(['user_id', Post::class])
            ->make();

        $this->assertNull($comment->user_id);
        $this->assertNull($comment->commentable_id);
        $this->assertNull($comment->commentable);
        $this->assertNull($comment->commentable?->id);
    }

    public function testCanDefaultToWithoutParents(): void
    {
        PostFactory::dontExpandRelationshipsByDefault();

        $post = PostFactory::new()->make();
        $this->assertNull($post->user_id);

        PostFactory::expandRelationshipsByDefault();
        $postWithParents = PostFactory::new()->create();
        $this->assertNotNull($postWithParents->user_id);
    }

    public function testFactoryModelNamesCorrect(): void
    {
        $factory = UseFactoryAttribute::factory();

        $this->assertInstanceOf(UseFactoryAttributeFactory::class, $factory);
        $this->assertSame(UseFactoryAttribute::class, $factory->modelName());
        $this->assertEquals(GuessModel::class, GuessModel::factory()->modelName());
    }

    public function testUseFactoryAttributeWorksWithCount(): void
    {
        $models = UseFactoryAttribute::factory(3)->make();

        $this->assertCount(3, $models);
        $this->assertInstanceOf(UseFactoryAttribute::class, $models->first());
    }

    public function testUseModelAttributePointsToTheFactoryModelProperty(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('$model property');

        UseModelAttributeFactory::new()->modelName();
    }

    public function testStaticFactoryPropertyIsRejectedEvenWithAUseFactoryAttribute(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('#[UseFactory] or override newFactory()');

        StaticFactoryWithAttribute::factory();
    }

    public function testUseFactoryModelBindingIsIsolatedPerFactoryInstance(): void
    {
        $first = SharedUseFactoryModelA::factory();
        $second = SharedUseFactoryModelB::factory();

        $this->assertSame(SharedUseFactoryModelA::class, $first->modelName());
        $this->assertSame(SharedUseFactoryModelB::class, $second->modelName());
        $this->assertInstanceOf(SharedUseFactoryModelA::class, $first->make());
    }

    public function testFactoryModelCanBeSelectedPerInstance(): void
    {
        $factory = SharedUseFactoryFactory::new()->useModel(SharedUseFactoryModelA::class);

        $this->assertSame(SharedUseFactoryModelA::class, $factory->modelName());
    }

    public function testUseFactoryModelBindingSurvivesFluentFactoryClones(): void
    {
        $factory = SharedUseFactoryModelA::factory();

        $this->assertSame(SharedUseFactoryModelA::class, $factory->count(2)->modelName());
        $this->assertSame(SharedUseFactoryModelA::class, $factory->state([])->modelName());
    }

    public function testUseFactoryModelBindingTakesPrecedenceOverFactoryModelProperty(): void
    {
        $this->assertSame(
            DeclaredModelUseFactoryModel::class,
            DeclaredModelUseFactoryModel::factory()->modelName(),
        );

        // Preserve the factory's declared model when no instance override is supplied.
        $this->assertSame(User::class, DeclaredModelUseFactoryFactory::new()->modelName());
    }

    public function testFactoryGlobalModelResolver(): void
    {
        Factory::guessModelNamesUsing(function ($factory) {
            return __NAMESPACE__ . '\\' . Str::replaceLast('Factory', '', class_basename($factory::class));
        });

        $this->assertEquals(GuessModel::class, GuessModel::factory()->modelName());
        $this->assertEquals(UseFactoryAttribute::class, UseFactoryAttribute::factory()->modelName());

        $this->assertEquals(UseFactoryAttribute::class, UseFactoryAttributeFactory::new()->modelName());
        $this->assertEquals(GuessModel::class, GuessModelFactory::new()->modelName());
    }

    public function testPerClassModelNameResolverIsolation(): void
    {
        SharedUseFactoryFactory::guessModelNamesUsing(fn (): string => User::class);
        UseFactoryAttributeFactory::guessModelNamesUsing(fn (): string => Post::class);

        $this->assertSame(User::class, SharedUseFactoryFactory::new()->modelName());
        $this->assertSame(Post::class, UseFactoryAttributeFactory::new()->modelName());
    }

    public function testFlushStateResetsAllResolvers(): void
    {
        $factory = SharedUseFactoryFactory::new();
        $defaultModel = $factory->modelName();

        SharedUseFactoryFactory::guessModelNamesUsing(fn (): string => User::class);
        Factory::useNamespace('Custom\Namespace\\');

        $this->assertSame(User::class, $factory->modelName());
        $this->assertSame('Custom\Namespace\\', Factory::$namespace);

        Factory::flushState();

        $this->assertSame($defaultModel, $factory->modelName());
        $this->assertSame('Database\Factories\\', Factory::$namespace);
    }

    public function testFactoryModelHasManyRelationshipHasPendingAttributes(): void
    {
        User::factory()->has(new PostFactory, 'postsWithFooBarBazAsTitle')->create();

        $this->assertSame('foo bar baz', Post::first()->title);
    }

    public function testFactoryModelHasManyRelationshipHasPendingAttributesOverride(): void
    {
        User::factory()->has((new PostFactory)->state(['title' => 'other title']), 'postsWithFooBarBazAsTitle')->create();

        $this->assertSame('other title', Post::first()->title);
    }

    public function testFactoryModelHasOneRelationshipHasPendingAttributes(): void
    {
        User::factory()->has(new PostFactory, 'postWithFooBarBazAsTitle')->create();

        $this->assertSame('foo bar baz', Post::first()->title);
    }

    public function testFactoryModelHasOneRelationshipHasPendingAttributesOverride(): void
    {
        User::factory()->has((new PostFactory)->state(['title' => 'other title']), 'postWithFooBarBazAsTitle')->create();

        $this->assertSame('other title', Post::first()->title);
    }

    public function testFactoryModelBelongsToManyRelationshipHasPendingAttributes(): void
    {
        User::factory()->has(new RoleFactory, 'rolesWithFooBarBazAsName')->create();

        $this->assertSame('foo bar baz', Role::first()->name);
    }

    public function testFactoryModelBelongsToManyRelationshipHasPendingAttributesOverride(): void
    {
        User::factory()->has((new RoleFactory)->state(['name' => 'other name']), 'rolesWithFooBarBazAsName')->create();

        $this->assertSame('other name', Role::first()->name);
    }

    public function testFactoryModelMorphManyRelationshipHasPendingAttributes(): void
    {
        (new PostFactory)->has(new CommentFactory, 'commentsWithFooBarBazAsBody')->create();

        $this->assertSame('foo bar baz', Comment::first()->body);
    }

    public function testFactoryModelMorphManyRelationshipHasPendingAttributesOverride(): void
    {
        (new PostFactory)->has((new CommentFactory)->state(['body' => 'other body']), 'commentsWithFooBarBazAsBody')->create();

        $this->assertSame('other body', Comment::first()->body);
    }

    public function testFactoryCanInsert(): void
    {
        (new PostFactory)
            ->count(5)
            ->recycle([
                (new UserFactory)->create(['name' => Name::Taylor]),
                (new UserFactory)->create(['name' => Name::Shad, 'created_at' => now()]),
            ])
            ->state(['title' => 'hello'])
            ->insert();
        $this->assertCount(5, $posts = Post::query()->where('title', 'hello')->get());
        $this->assertEquals(strtoupper($posts[0]->user->name), $posts[0]->upper_case_name);
        $this->assertCount(
            2,
            $users = User::query()->get()
        );
        $this->assertCount(1, $users->where('name', 'totwell'));
        $this->assertCount(1, $users->where('name', 'shaedrich'));
    }

    public function testFactoryCanInsertZeroModels(): void
    {
        (new PostFactory)->count(0)->insert();

        $this->assertCount(0, Post::all());
    }

    public function testFactoryCanInsertWithHidden(): void
    {
        (new UserFactory)->forEachSequence(['name' => Name::Taylor, 'options' => 'abc'])->insert();
        $user = DB::table('users')->sole();
        $this->assertSame('abc', $user->options);
        $userModel = User::query()->sole();
        $this->assertSame('abc', $userModel->options);
    }

    public function testFactoryCanInsertWithArrayCasts(): void
    {
        (new UserWithArrayFactory)->count(2)->insert();
        $users = DB::table('users')->get();
        foreach ($users as $user) {
            $this->assertEquals(['rtj'], json_decode($user->options, true));
            $createdAt = CarbonImmutable::parse($user->created_at);
            $updatedAt = CarbonImmutable::parse($user->updated_at);
            $this->assertEquals($updatedAt, $createdAt);
        }
    }

    public function testFactoryInsertDoesNotApplyMutatorsTwice(): void
    {
        (new UserFactory)->useModel(UserWithMutator::class)->insert(['name' => 'Taylor']);

        $user = DB::table('users')->sole();

        $this->assertSame('prefix:Taylor', $user->name);
        $this->assertNull($user->created_at);
        $this->assertNull($user->updated_at);
    }

    public function testFactoryInsertPreservesAttributesExcludedFromSerialization(): void
    {
        (new UserFactory)
            ->afterMaking(fn (User $user) => $user->setVisible(['options']))
            ->insert(['name' => 'Taylor', 'options' => 'abc']);

        $user = DB::table('users')->sole();

        $this->assertSame('Taylor', $user->name);
        $this->assertSame('abc', $user->options);
    }

    public function testFactoryInsertGeneratesUniqueIdsAndPreservesTimestampValues(): void
    {
        $this->schema()->table('users', function (Blueprint $table): void {
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('changed_at')->nullable();
        });

        CarbonImmutable::setTestNow('2026-09-06 12:00:00');
        $suppliedId = '11111111-0000-7000-8000-000000000000';
        $factory = (new UserFactory)->useModel(UserWithUniqueIds::class);

        $factory->forEachSequence(
            ['name' => 'generated'],
            ['name' => 'supplied', 'options' => $suppliedId, 'joined_at' => '2020-01-01 00:00:00', 'changed_at' => null],
            ['name' => 'another generated'],
        )->insert();

        $users = DB::table('users')->get()->keyBy('name');

        $this->assertCount(3, $users);
        foreach (['generated', 'another generated'] as $name) {
            $this->assertTrue(Str::isUuid($users[$name]->options));
            $this->assertSame('2026-09-06 12:00:00', $users[$name]->joined_at);
            $this->assertSame($users[$name]->joined_at, $users[$name]->changed_at);
        }
        $this->assertNotSame($users['generated']->options, $users['another generated']->options);
        $this->assertSame($suppliedId, $users['supplied']->options);
        $this->assertSame('2020-01-01 00:00:00', $users['supplied']->joined_at);
        $this->assertNull($users['supplied']->changed_at);

        // Values equal to model defaults are clean, but bulk insertion must retain them.
        $factory->useModel(UserWithTimestampDefaults::class)->insert([
            'name' => 'defaults', 'joined_at' => null, 'changed_at' => '2020-01-01 00:00:00',
        ]);

        $defaults = DB::table('users')->where('name', 'defaults')->sole();

        $this->assertNull($defaults->joined_at);
        $this->assertSame('2020-01-01 00:00:00', $defaults->changed_at);
    }

    public function testFactoryInsertUsesTheCustomEloquentBuilder(): void
    {
        DB::enableQueryLog();

        (new UserFactory)->useModel(UserWithInsertBuilder::class)->count(2)->insert();

        $this->assertCount(1, DB::getQueryLog());
        $this->assertSame(['custom builder', 'custom builder'], DB::table('users')->pluck('options')->all());
    }

    /**
     * Get a database connection instance.
     *
     * @return ConnectionInterface
     */
    protected function connection()
    {
        return Eloquent::getConnectionResolver()->connection();
    }

    /**
     * Get a schema builder instance.
     *
     * @return SchemaBuilder
     */
    protected function schema()
    {
        return $this->connection()->getSchemaBuilder();
    }
}

class UserFactory extends Factory
{
    protected ?string $model = User::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->name(),
            'options' => null,
        ];
    }
}

enum FactoryConnectionName: int
{
    case Zero = 0;
}

class User extends Eloquent
{
    use HasFactory;

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    protected ?string $table = 'users';

    protected array $hidden = ['options'];

    protected array $withCount = ['posts'];

    protected array $with = ['posts'];

    public function posts()
    {
        return $this->hasMany(Post::class, 'user_id');
    }

    public function postsWithInverse()
    {
        return $this->hasMany(Post::class, 'user_id')->chaperone('user');
    }

    public function postsWithFooBarBazAsTitle()
    {
        return $this->hasMany(Post::class, 'user_id')->withAttributes(['title' => 'foo bar baz']);
    }

    public function postWithFooBarBazAsTitle()
    {
        return $this->hasOne(Post::class, 'user_id')->withAttributes(['title' => 'foo bar baz']);
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class, 'role_user', 'user_id', 'role_id')->withPivot('admin');
    }

    public function rolesWithFooBarBazAsName()
    {
        return $this->belongsToMany(Role::class, 'role_user', 'user_id', 'role_id')->withPivot('admin')->withAttributes(['name' => 'foo bar baz']);
    }

    public function factoryTestRoles()
    {
        return $this->belongsToMany(Role::class, 'role_user', 'user_id', 'role_id')->using(UserRolePivot::class)->withPivot(['admin', 'meta']);
    }
}

class PostFactory extends Factory
{
    protected ?string $model = Post::class;

    public function definition(): array
    {
        return [
            'user_id' => UserFactory::new(),
            'title' => $this->faker->name(),
        ];
    }
}

class Post extends Eloquent
{
    use SoftDeletes;

    protected ?string $table = 'posts';

    protected array $appends = ['upper_case_name'];

    public function upperCaseName(): Attribute
    {
        return Attribute::get(fn ($attr) => Str::upper($this->user->name));
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function factoryTestUser()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function author()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function comments()
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    public function commentsWithInverse()
    {
        return $this->morphMany(Comment::class, 'commentable')->chaperone('commentable');
    }

    public function commentsWithFooBarBazAsBody()
    {
        return $this->morphMany(Comment::class, 'commentable')->withAttributes(['body' => 'foo bar baz']);
    }
}

class CommentFactory extends Factory
{
    protected ?string $model = Comment::class;

    public function definition(): array
    {
        return [
            'commentable_id' => PostFactory::new(),
            'commentable_type' => Post::class,
            'user_id' => fn () => UserFactory::new(),
            'body' => $this->faker->name(),
        ];
    }

    public function trashed()
    {
        return $this->state([
            'deleted_at' => CarbonImmutable::now()->subWeek(),
        ]);
    }
}

class Comment extends Eloquent
{
    use SoftDeletes;

    protected ?string $table = 'comments';

    public function commentable()
    {
        return $this->morphTo();
    }

    /**
     * Get the comment's author.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

class RoleFactory extends Factory
{
    protected ?string $model = Role::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->name(),
        ];
    }
}

class Role extends Eloquent
{
    protected ?string $table = 'roles';

    protected array $touches = ['users'];

    public function users()
    {
        return $this->belongsToMany(User::class, 'role_user', 'role_id', 'user_id')->withPivot('admin');
    }
}

class UserRolePivot extends Pivot
{
    protected ?string $table = 'role_user';

    public bool $timestamps = false;

    protected array $casts = ['meta' => 'array'];
}

class GuessModelFactory extends Factory
{
    protected static function appNamespace(): string
    {
        return __NAMESPACE__ . '\\';
    }

    public function definition(): array
    {
        return [
            'name' => $this->faker->name(),
        ];
    }
}

class GuessModel extends Eloquent
{
    use HasFactory;

    /**
     * Let the factory resolve its model by convention.
     */
    protected static function newFactory(): GuessModelFactory
    {
        return GuessModelFactory::new();
    }
}

class UseFactoryAttributeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => $this->faker->name(),
        ];
    }
}

#[UseFactory(UseFactoryAttributeFactory::class)]
class UseFactoryAttribute extends Eloquent
{
    use HasFactory;
}

class SharedUseFactoryFactory extends Factory
{
    public function definition(): array
    {
        return [];
    }
}

#[UseFactory(SharedUseFactoryFactory::class)]
class SharedUseFactoryModelA extends Eloquent
{
    use HasFactory;
}

#[UseFactory(SharedUseFactoryFactory::class)]
class SharedUseFactoryModelB extends Eloquent
{
    use HasFactory;
}

class DeclaredModelUseFactoryFactory extends Factory
{
    protected ?string $model = User::class;

    public function definition(): array
    {
        return [];
    }
}

#[UseFactory(DeclaredModelUseFactoryFactory::class)]
class DeclaredModelUseFactoryModel extends Eloquent
{
    use HasFactory;
}

#[UseModel(User::class)]
class UseModelAttributeFactory extends Factory
{
    public function definition(): array
    {
        return [];
    }
}

#[UseFactory(UseFactoryAttributeFactory::class)]
class StaticFactoryWithAttribute extends Eloquent
{
    use HasFactory;

    protected static string $factory = GuessModelFactory::class;
}

class UserWithArray extends Eloquent
{
    protected ?string $table = 'users';

    protected function casts(): array
    {
        return ['options' => 'array'];
    }
}

class UserWithArrayFactory extends Factory
{
    protected ?string $model = UserWithArray::class;

    public function definition(): array
    {
        return [
            'name' => 'killer mike',
            'options' => ['rtj'],
        ];
    }
}

#[CollectedBy(CollectedUserCollection::class)]
class CollectedUser extends Eloquent
{
    protected ?string $table = 'users';
}

/** @extends Collection<int, CollectedUser> */
class CollectedUserCollection extends Collection
{
}

class CollectedUserFactory extends Factory
{
    protected ?string $model = CollectedUser::class;

    public function definition(): array
    {
        return [
            'name' => 'Taylor Otwell',
        ];
    }
}

class UserWithMutator extends User
{
    public bool $timestamps = false;

    /**
     * Prefix the stored name.
     */
    protected function name(): Attribute
    {
        return Attribute::set(fn (string $value): string => 'prefix:' . $value);
    }
}

class UserWithUniqueIds extends User
{
    use HasUuids;

    public const ?string CREATED_AT = 'joined_at';

    public const ?string UPDATED_AT = 'changed_at';

    /**
     * Get the columns that should receive a unique identifier.
     */
    public function uniqueIds(): array
    {
        return ['options'];
    }
}

class UserWithTimestampDefaults extends UserWithUniqueIds
{
    protected array $attributes = ['joined_at' => null, 'changed_at' => '2020-01-01 00:00:00'];
}

#[UseEloquentBuilder(FactoryInsertBuilder::class)]
class UserWithInsertBuilder extends User
{
}

class FactoryInsertBuilder extends Builder
{
    /**
     * Apply custom attributes to the inserted rows.
     */
    public function insert(array $values): bool
    {
        foreach ($values as &$row) {
            $row['options'] = 'custom builder';
        }

        return $this->toBase()->insert($values);
    }
}

class UserWithCallbacksFactory extends Factory
{
    protected ?string $model = User::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->name(),
            'options' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function ($user) {
            $_SERVER['__test.user.making'] = $user;
        })->afterCreating(function ($user) {
            $_SERVER['__test.user.creating'] = $user;
        });
    }
}

enum Name: string
{
    case Taylor = 'totwell';
    case Shad = 'shaedrich';
}
