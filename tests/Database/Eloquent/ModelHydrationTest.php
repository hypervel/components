<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\ModelHydrationTest;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Broadcasting\Factory as BroadcastFactory;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Database\Eloquent\Attributes\Initialize;
use Hypervel\Database\Eloquent\Attributes\UseEloquentBuilder;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Events\StatementPrepared;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Database\QueryException;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Events\Dispatcher;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\Testing\Fakes\EventFake;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use stdClass;
use UnitEnum;

use function array_key_exists;
use function array_map;
use function range;
use function spl_object_id;

class ModelHydrationTest extends TestCase
{
    use InteractsWithInMemoryConnection;
    use VerifiesDoubles;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useInMemoryConnection();

        ConstructedPost::$constructions = 0;
    }

    public function testRowsAreHydratedAsSeparateStoredModels(): void
    {
        [$first, $second] = Post::hydrate([
            ['id' => 1, 'title' => 'first'],
            ['id' => 2, 'title' => 'second'],
        ])->all();

        $this->assertNotSame($first, $second);
        $this->assertSame(['id' => 1, 'title' => 'first'], $first->getAttributes());
        $this->assertSame(['id' => 2, 'title' => 'second'], $second->getAttributes());
        $this->assertTrue($first->exists);
        $this->assertFalse($first->isDirty());
        $this->assertSame('default', $first->getConnectionName());

        $first->title = 'changed';

        $this->assertTrue($first->isDirty('title'));
        $this->assertFalse($second->isDirty());
        $this->assertSame('second', $second->title);
    }

    /**
     * @param class-string<Model> $model
     */
    #[TestWith([Post::class])]
    #[TestWith([SoftDeletingUuidPost::class])]
    #[TestWith([ConfiguredPost::class])]
    #[TestWith([LabelledPost::class])]
    #[TestWith([RawAttributesPost::class])]
    public function testRowsCopiedFromOneInstanceMatchRowsBuiltOneByOne(string $model): void
    {
        $rows = [['id' => 1, 'title' => 'first'], (object) ['id' => 2, 'title' => 'second']];
        $source = new $model;

        foreach ([null, 'reports'] as $connection) {
            $copied = $source->newManyFromBuilder($rows, connection: $connection);
            $built = array_map(fn (array|object $row): Model => $source->newFromBuilder($row, $connection), $rows);

            $this->assertNotNull($copied);
            $this->assertSame(
                array_map(fn (Model $model): array => (array) $model, $built),
                array_map(fn (Model $model): array => (array) $model, $copied),
            );
        }
    }

    public function testRowsAreHydratedWithoutBuildingAModelThatHoldsNoRow(): void
    {
        $query = ConstructedPost::query();
        ConstructedPost::$constructions = 0;

        $query->hydrate($this->rows(2));

        $this->assertSame(2, ConstructedPost::$constructions);
    }

    public function testABuildersOwnNewModelInstanceIsCalledToHydrate(): void
    {
        $posts = FactoryBuiltPost::hydrate($this->rows(2));

        $this->assertSame(['factory', 'factory'], $posts->map->getConnectionName()->all());
    }

    public function testCustomInitializersRunOnEachHydratedInstance(): void
    {
        foreach (InitializedPost::hydrate($this->rows(2)) as $post) {
            $this->assertSame(spl_object_id($post), $post->initializedId);
        }
    }

    public function testStandardSoftDeleteAndUuidInitializersAllowCopying(): void
    {
        $posts = (new SoftDeletingUuidPost)->newManyFromBuilder($this->rows(2));

        $this->assertNotNull($posts);
        $this->assertTrue($posts[0]->usesUniqueIds());
        $this->assertSame('datetime', $posts[0]->getCasts()['deleted_at']);
    }

    public function testOverriddenSoftDeleteInitializerRunsOnEachHydratedInstance(): void
    {
        foreach (CustomSoftDeletingPost::hydrate($this->rows(2)) as $post) {
            $this->assertSame(spl_object_id($post), $post->initializedId);
        }
    }

    public function testRetrievedFiresForEveryRow(): void
    {
        Model::setEventDispatcher(new Dispatcher);

        $retrieved = [];
        Post::retrieved(function (Post $post) use (&$retrieved) {
            $retrieved[] = $post->id;
        });

        Post::hydrate($this->rows(3));

        $this->assertSame([1, 2, 3], $retrieved);
    }

    public function testAModelsOwnRetrievedEventIsDispatchedForEveryRow(): void
    {
        Model::setEventDispatcher($events = new Dispatcher);

        $retrieved = [];
        $events->listen(PostRetrieved::class, function (PostRetrieved $event) use (&$retrieved) {
            $retrieved[] = $event->post->id;
        });

        AnnouncingPost::hydrate($this->rows(3));

        $this->assertSame([1, 2, 3], $retrieved);
    }

    public function testAModelsOwnFireModelEventRunsForEveryRowEvenWithoutADispatcher(): void
    {
        FiringPost::$fired = [];

        FiringPost::hydrate($this->rows(3));

        $this->assertSame(['retrieved', 'retrieved', 'retrieved'], FiringPost::$fired);
    }

    public function testAModelsOwnFireCustomModelEventRunsForEveryRow(): void
    {
        Model::setEventDispatcher(new Dispatcher);
        CustomFiringPost::$fired = [];

        CustomFiringPost::hydrate($this->rows(3));

        $this->assertSame(['retrieved', 'retrieved', 'retrieved'], CustomFiringPost::$fired);
    }

    public function testAFakedDispatcherRecordsRetrievedForEveryRow(): void
    {
        Model::setEventDispatcher($events = new EventFake(new Dispatcher));

        Post::hydrate($this->rows(3));

        $events->assertDispatchedTimes('eloquent.retrieved: ' . Post::class, 3);
    }

    public function testAModelThatBroadcastsIsDispatchedForEveryRow(): void
    {
        // Boot the model first, so its boot events are not counted.
        new BroadcastingPost;

        $broadcast = Double::for(BroadcastFactory::class)->strict();
        $broadcast->expects('queue')->times(2);
        $container = new Container;
        $container->instance(BroadcastFactory::class, $broadcast->instance());
        Model::setEventDispatcher(new Dispatcher($container));

        BroadcastingPost::hydrate($this->rows(2));
    }

    public function testModelsWithTheirOwnConstructorAreConstructedPerRow(): void
    {
        ConstructedPost::hydrate($this->rows(2));
        $forTwoRows = ConstructedPost::$constructions;

        ConstructedPost::$constructions = 0;
        ConstructedPost::hydrate($this->rows(5));

        $this->assertSame($forTwoRows + 3, ConstructedPost::$constructions);
    }

    public function testModelsHoldingObjectsAreConstructedPerRow(): void
    {
        [$first, $second] = ObjectHoldingPost::hydrate($this->rows(2))->all();

        $this->assertNotSame($first->state, $second->state);
    }

    public function testModelsHoldingPrivateObjectsAreConstructedPerRow(): void
    {
        $source = (new PrivateObjectPost)->setTable('plain_posts');
        $source->newManyFromBuilder($this->rows(2));
        $this->assertNotNull($source->newManyFromBuilder($this->rows(2)));

        [$first, $second] = PrivateObjectPost::hydrate($this->rows(2))->all();

        $this->assertNotSame($first->state(), $second->state());
    }

    public function testVerifiedPrototypesStillCheckRuntimeCastsForReferences(): void
    {
        $rows = $this->rows(2);
        $source = new Post;
        $source->newManyFromBuilder($rows);
        $source->newManyFromBuilder($rows);

        $verified = new ReflectionProperty(Model::class, 'verifiedPrototypes');
        $this->assertTrue($verified->getValue()[Post::class]);

        $type = 'string';
        $source->mergeCasts(['title' => &$type]);
        $this->assertNull($source->newManyFromBuilder($rows));
        $this->assertNotNull((new Post)->newManyFromBuilder($rows));

        Model::clearBootedModels();
        $this->assertSame([], $verified->getValue());
    }

    public function testModelsHoldingReferencesAreConstructedPerRow(): void
    {
        $posts = ReferenceHoldingPost::hydrate($this->rows(2));

        $this->assertSame([1, 2], $posts->modelKeys());
    }

    public function testEachRowGoesThroughTheModelsOwnHydrationSteps(): void
    {
        [$first, $second] = HookedPost::hydrate([
            ['id' => 1, 'tenant' => 'a'],
            ['id' => 2, 'tenant' => 'b'],
        ])->all();

        $this->assertSame(['id' => 1, 'tenant' => 'a', 'slug' => 'post-1'], $first->getRawOriginal());
        $this->assertSame('a', $first->getConnectionName());
        $this->assertSame('b', $second->getConnectionName());
    }

    /**
     * @param class-string<Post> $model
     */
    #[TestWith([RawAttributesPost::class])]
    #[TestWith([SyncingPost::class])]
    public function testAModelThatCustomizesSettingARowRunsItsStepForEveryRow(string $model): void
    {
        // Building the models that hold no row runs some of these steps too, so two batch sizes are compared.
        $model::$steps = 0;
        $model::hydrate($this->rows(2));
        $forTwoRows = $model::$steps;

        $model::$steps = 0;
        $model::hydrate($this->rows(5));

        $this->assertSame($forTwoRows + 3, $model::$steps);
    }

    public function testRowsDoNotKeepAnAccessorValueCachedWhileTheirCopySourceWasBuilt(): void
    {
        [$first, $second] = LabelledPost::hydrate([['id' => 1, 'title' => 'first'], ['id' => 2, 'title' => 'second']])->all();

        $this->assertSame('label of first', $first->label);
        $this->assertSame('label of second', $second->label);
    }

    public function testLazyLoadingIsPreventedOnEveryRowWhenNothingReceivesRetrieved(): void
    {
        Model::setEventDispatcher(new Dispatcher);
        Model::preventLazyLoading();

        [$first, $second] = Post::hydrate($this->rows(2))->all();

        $this->assertTrue($first->preventsLazyLoading);
        $this->assertTrue($second->preventsLazyLoading);
    }

    public function testLazyLoadingIsPreventedOnEachRowAfterItsRetrievedEvent(): void
    {
        Model::setEventDispatcher(new Dispatcher);
        Model::preventLazyLoading();

        $flags = [];
        $previous = null;
        Post::retrieved(function (Post $post) use (&$flags, &$previous) {
            $flags[] = [$post->preventsLazyLoading, $previous?->preventsLazyLoading];
            $previous = $post;
        });

        $posts = Post::hydrate($this->rows(2));

        $this->assertSame([[false, null], [false, true]], $flags);
        $this->assertTrue($posts[1]->preventsLazyLoading);
    }

    public function testLazyLoadingIsPreventedOnEachRowAfterTheModelsOwnHydrationSteps(): void
    {
        Model::preventLazyLoading();
        FlagObservingPost::$flags = [];

        [$first, $second] = FlagObservingPost::hydrate($this->rows(2))->all();

        $this->assertSame([false, false], FlagObservingPost::$flags);
        $this->assertTrue($first->preventsLazyLoading);
        $this->assertTrue($second->preventsLazyLoading);
    }

    /**
     * @param class-string<Model> $model
     */
    #[TestWith([GuardedPost::class])]
    #[TestWith([GuardedFactoryBuiltPost::class])]
    public function testQueriesWithPendingAttributesHydrateGuardedModels(string $model): void
    {
        $this->createPosts();

        $posts = $model::query()->withAttributes('title', 'first')->get();

        $this->assertSame([1, 2], $posts->modelKeys());
    }

    public function testQueriesHydrateThroughTheModelsOwnHydrateMethod(): void
    {
        $this->createPosts();

        $this->assertCount(0, SelfHydratingPost::query()->get());
    }

    public function testQueriesHydrateThroughTheModelsCallOverride(): void
    {
        $this->createPosts();

        $this->assertCount(0, CallHydratingPost::query()->get());
    }

    public function testModelReadsLeaveTheBaseQueryInObjectModeEvenAfterFailure(): void
    {
        $this->createPosts();
        $query = Post::query()->orderBy('id');

        try {
            $query->getModels(['posts.missing']);
            $this->fail('Expected the missing column to fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('missing', $exception->getSql());
        }

        $this->assertNull($query->getQuery()->columns);
        $post = $query->getModels(['id as 0', 'title as 0', 'id as 01'])[0];
        $this->assertSame([0 => 'first', '01' => 1], $post->getAttributes());
        $this->assertEquals((object) ['id' => 1, 'title' => 'first'], $query->toBase()->first());
    }

    public function testGroupLimitedModelRowsExcludeTheRowNumber(): void
    {
        $this->createPosts();
        $query = Post::query()->orderBy('id')->groupLimit(1, 'title');

        $this->assertSame([['id' => 1, 'title' => 'first']], $query->getQuery()->getForModels());
    }

    public function testBeforeQueryCanChooseTheRowFormatOrRegisterAnObjectCallback(): void
    {
        $this->createPosts();
        $query = Post::query()->orderBy('id');
        $query->getQuery()->beforeQuery(fn (QueryBuilder $query) => $query->fetchUsing(PDO::FETCH_NUM));
        $this->assertSame([1, 'first'], $query->first()->getAttributes());

        $query = Post::query()->orderBy('id');
        $query->getQuery()->beforeQuery(fn (QueryBuilder $query) => $query->afterQuery(function (BaseCollection $rows): void {
            $rows[0]->title = 'changed';
        }));
        $this->assertSame('changed', $query->first()->title);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testStatementListenersCanChooseTheFetchMode(bool $registerDuringExecution): void
    {
        $this->createPosts();
        $connection = Model::resolveConnection();
        $connection->setEventDispatcher($events = new Dispatcher);
        $register = static fn () => $events->listen(
            StatementPrepared::class,
            static fn (StatementPrepared $event) => $event->statement->setFetchMode(PDO::FETCH_NUM)
        );

        if ($registerDuringExecution) {
            $connection->beforeExecuting($register);
        } else {
            $register();
        }

        $this->assertSame([1, 'first'], Post::query()->orderBy('id')->first()->getAttributes());
    }

    public function testCustomStatementRunnersCanChooseTheFetchMode(): void
    {
        $this->createPosts();
        $connection = new class(Model::resolveConnection()->getPdo()) extends SQLiteConnection {
            /**
             * Select numeric rows just before execution.
             */
            protected function runQueryCallback(string $query, array $bindings, Closure $callback): mixed
            {
                $this->fetchMode = PDO::FETCH_NUM;

                return parent::runQueryCallback($query, $bindings, $callback);
            }
        };

        $query = (new Builder($connection->query()))->setModel(new Post);
        $this->assertSame([1, 'first'], $query->orderBy('id')->first()->getAttributes());
    }

    public function testCustomProcessorsStillReceiveObjects(): void
    {
        $this->createPosts();
        $query = Post::query();
        $query->getQuery()->processor = new class extends Processor {
            /**
             * Update the first row before hydration.
             */
            public function processSelect(QueryBuilder $query, array $results): array
            {
                $results[0]->title = 'processed';

                return $results;
            }
        };

        $this->assertSame('processed', $query->first()->title);
    }

    public function testCustomBaseBuildersStillFetchThroughGet(): void
    {
        $base = Double::for(QueryBuilder::class)->strict();
        $base->expects('get')->with(['id'])->returns(new BaseCollection([(object) ['id' => 7]]));
        $base->allows('getConnection')->returns(Model::resolveConnection());

        $posts = Post::query()->setQuery($base)->getModels(['id']);

        $this->assertSame(7, $posts[0]->id);
    }

    public function testCustomBuilderHydrationStillReceivesObjects(): void
    {
        $this->createPosts();
        $builder = new class(Model::resolveConnection()->query()) extends Builder {
            /**
             * Update the first row during builder hydration.
             */
            public function hydrate(array $items): Collection
            {
                $items[0]->title = 'hydrated';

                return parent::hydrate($items);
            }
        };

        $this->assertSame('hydrated', $builder->setModel(new Post)->first()->title);
    }

    public function testCustomModelHydrationStillReceivesObjects(): void
    {
        $this->createPosts();
        $model = new class extends Post {
            /**
             * Update a single row before creating the model.
             */
            public function newFromBuilder(array|object $attributes = [], UnitEnum|string|null $connection = null): static
            {
                $attributes->title = 'one';

                return parent::newFromBuilder($attributes, $connection);
            }
        };
        $this->assertSame('one', $model->setTable('posts')->newQuery()->first()->title);

        $model = new class extends Post {
            /**
             * Update the first row before creating the models.
             */
            public function newManyFromBuilder(array $records, bool $preventsLazyLoading = false, UnitEnum|string|null $connection = null): ?array
            {
                $records[0]->title = 'many';

                return parent::newManyFromBuilder($records, $preventsLazyLoading, $connection);
            }
        };
        $this->assertSame('many', $model->setTable('posts')->newQuery()->get()->first()->title);
    }

    /**
     * Create the posts table with two rows.
     */
    protected function createPosts(): void
    {
        $connection = Model::resolveConnection();
        $connection->statement('create table posts (id integer primary key, title text)');
        $connection->table('posts')->insert([['id' => 1, 'title' => 'first'], ['id' => 2, 'title' => 'first']]);
    }

    public function testModelsWithACloneHookAreConstructedPerRow(): void
    {
        [$first, $second] = CloneAwarePost::hydrate($this->rows(2))->all();

        $this->assertFalse($first->copied);
        $this->assertFalse($second->copied);
    }

    /**
     * @return list<array{id: int}>
     */
    protected function rows(int $count): array
    {
        return array_map(fn (int $id) => ['id' => $id], range(1, $count));
    }
}

class Post extends Model
{
}

class PostRetrieved
{
    /**
     * Create a new event instance.
     */
    public function __construct(public AnnouncingPost $post)
    {
    }
}

class AnnouncingPost extends Post
{
    protected array $dispatchesEvents = ['retrieved' => PostRetrieved::class];
}

class FiringPost extends Post
{
    /** @var list<string> */
    public static array $fired = [];

    /**
     * Fire the given event for the model.
     */
    protected function fireModelEvent(string $event, bool $halt = true): mixed
    {
        if ($event === 'retrieved') {
            static::$fired[] = $event;
        }

        return parent::fireModelEvent($event, $halt);
    }
}

class CustomFiringPost extends Post
{
    /** @var list<string> */
    public static array $fired = [];

    /**
     * Fire a custom model event for the given event.
     */
    protected function fireCustomModelEvent(string $event, string $method): mixed
    {
        if ($event === 'retrieved') {
            static::$fired[] = $event;
        }

        return parent::fireCustomModelEvent($event, $method);
    }
}

class BroadcastingPost extends Post implements ShouldBroadcast
{
    /**
     * Get the channels the event should broadcast on.
     */
    public function broadcastOn(): string
    {
        return 'posts';
    }
}

class RawAttributesPost extends Post
{
    public static int $steps = 0;

    /**
     * Set the array of model attributes. No checking is done.
     */
    public function setRawAttributes(array $attributes, bool $sync = false): static
    {
        ++static::$steps;

        return parent::setRawAttributes($attributes, $sync);
    }
}

class SyncingPost extends Post
{
    public static int $steps = 0;

    /**
     * Sync the original attributes with the current.
     */
    public function syncOriginal(): static
    {
        ++static::$steps;

        return parent::syncOriginal();
    }
}

class ConfiguredPost extends Model
{
    protected UnitEnum|string|null $connection = 'archive';

    protected ?string $table = 'articles';

    protected array $attributes = ['status' => 'draft'];

    protected array $hidden = ['secret'];

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return ['published_at' => 'datetime', 'options' => 'array'];
    }
}

class LabelledPost extends Post
{
    protected array $attributes = ['title' => 'untitled'];

    /**
     * Fill the model with an array of attributes.
     */
    public function fill(array $attributes): static
    {
        parent::fill($attributes);

        // Reads a cached accessor, which has no column of its own, on a model that holds no row yet.
        $this->getAttribute('label');

        return $this;
    }

    /**
     * Get the post's label.
     */
    protected function label(): Attribute
    {
        return Attribute::make(get: fn (): string => 'label of ' . $this->attributes['title'])->shouldCache();
    }
}

class FlagObservingPost extends Post
{
    /** @var list<bool> */
    public static array $flags = [];

    /**
     * Set the array of model attributes. No checking is done.
     */
    public function setRawAttributes(array $attributes, bool $sync = false): static
    {
        static::$flags[] = $this->preventsLazyLoading;

        return parent::setRawAttributes($attributes, $sync);
    }
}

class InitializedPost extends Model
{
    public int $initializedId;

    /**
     * Record which instance was initialized.
     */
    #[Initialize]
    protected function recordIdentity(): void
    {
        $this->initializedId = spl_object_id($this);
    }
}

class SoftDeletingUuidPost extends Model
{
    use SoftDeletes;
    use HasUuids;
}

class CustomSoftDeletingPost extends SoftDeletingUuidPost
{
    public int $initializedId;

    /**
     * Record which instance received its soft-delete configuration.
     */
    public function initializeSoftDeletes(): void
    {
        parent::initializeSoftDeletes();

        $this->initializedId = spl_object_id($this);
    }
}

class ConstructedPost extends Model
{
    public static int $constructions = 0;

    /**
     * Create a new model instance.
     */
    public function __construct(array $attributes = [])
    {
        ++static::$constructions;

        parent::__construct($attributes);
    }
}

class ObjectHoldingPost extends Model
{
    public stdClass $state;

    /**
     * Give each constructed model its own state object.
     */
    public function setTable(string $table): static
    {
        $this->state = new stdClass;

        return parent::setTable($table);
    }
}

class PrivateObjectPost extends Model
{
    private stdClass $state;

    /**
     * Add private state only on tables that need it.
     */
    public function setTable(string $table): static
    {
        if ($table !== 'plain_posts') {
            $this->state = new stdClass;
        }

        return parent::setTable($table);
    }

    /**
     * Get the state object only this class can see.
     */
    public function state(): stdClass
    {
        return $this->state;
    }
}

class ReferenceHoldingPost extends Model
{
    private array $row;

    /**
     * Keep a second name for the model's attributes.
     */
    public function setTable(string $table): static
    {
        $this->row = &$this->attributes;

        return parent::setTable($table);
    }
}

class HookedPost extends Model
{
    /**
     * Get all of the current attributes on the model.
     */
    public function getAttributes(): array
    {
        $attributes = parent::getAttributes();

        return isset($attributes['id']) ? $attributes + ['slug' => 'post-' . $attributes['id']] : $attributes;
    }

    /**
     * Get the attributes that should be cast.
     */
    public function getCasts(): array
    {
        if ($this->exists && ! array_key_exists('tenant', $this->attributes)) {
            throw new LogicException('The casts were read before the row was set.');
        }

        return parent::getCasts();
    }

    /**
     * Set the connection associated with the model.
     */
    public function setConnection(UnitEnum|string|null $name): static
    {
        return parent::setConnection($this->attributes['tenant'] ?? $name);
    }
}

class GuardedPost extends Model
{
    protected ?string $table = 'posts';

    protected array $guarded = ['*'];
}

class SelfHydratingPost extends Model
{
    protected ?string $table = 'posts';

    /**
     * Create a collection of models from the given rows.
     */
    public function hydrate(array $items): Collection
    {
        return $this->newCollection();
    }
}

class CallHydratingPost extends Model
{
    protected ?string $table = 'posts';

    /**
     * Handle dynamic method calls into the model.
     */
    public function __call(string $method, array $parameters): mixed
    {
        if ($method === 'hydrate') {
            return $this->newCollection();
        }

        return parent::__call($method, $parameters);
    }
}

class FactoryBuilder extends Builder
{
    /**
     * Create a new instance of the model being queried, on the factory connection.
     */
    public function newModelInstance(array $attributes = []): Model
    {
        return parent::newModelInstance($attributes)->setConnection('factory');
    }
}

#[UseEloquentBuilder(FactoryBuilder::class)]
class FactoryBuiltPost extends Model
{
}

#[UseEloquentBuilder(FactoryBuilder::class)]
class GuardedFactoryBuiltPost extends GuardedPost
{
}

class CloneAwarePost extends Model
{
    public bool $copied = false;

    /**
     * Record that the model was copied.
     */
    public function __clone()
    {
        $this->copied = true;
    }
}
