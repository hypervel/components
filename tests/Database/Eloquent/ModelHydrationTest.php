<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\ModelHydrationTest;

use Hypervel\Database\Eloquent\Attributes\Initialize;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Events\Dispatcher;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\TestCase;
use LogicException;
use stdClass;
use UnitEnum;

use function array_key_exists;
use function array_map;
use function range;
use function spl_object_id;

class ModelHydrationTest extends TestCase
{
    use InteractsWithInMemoryConnection;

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
        [$first, $second] = PrivateObjectPost::hydrate($this->rows(2))->all();

        $this->assertNotSame($first->state(), $second->state());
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

    public function testQueriesWithPendingAttributesHydrateGuardedModels(): void
    {
        $this->createPosts();

        $posts = GuardedPost::query()->withAttributes('title', 'first')->get();

        $this->assertSame([1, 2], $posts->modelKeys());
    }

    public function testQueriesHydrateThroughTheModelsOwnHydrateMethod(): void
    {
        $this->createPosts();

        $this->assertCount(0, SelfHydratingPost::query()->get());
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
     * Give each constructed model its own state object.
     */
    public function setTable(string $table): static
    {
        $this->state = new stdClass;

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
