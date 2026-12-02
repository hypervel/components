<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\ModelHydrationTest;

use Hypervel\Database\Eloquent\Attributes\Initialize;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Events\Dispatcher;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\TestCase;
use LogicException;
use stdClass;
use UnitEnum;

class ModelHydrationTest extends TestCase
{
    use InteractsWithInMemoryConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useInMemoryConnection();

        Post::$initializations = 0;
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

    public function testInitializersRunOncePerResultInsteadOfOncePerRow(): void
    {
        Post::hydrate($this->rows(2));
        $forTwoRows = Post::$initializations;

        Post::$initializations = 0;
        Post::hydrate($this->rows(5));

        $this->assertSame($forTwoRows, Post::$initializations);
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
    public static int $initializations = 0;

    /**
     * Count each constructed model.
     */
    #[Initialize]
    protected function countInitialization(): void
    {
        ++static::$initializations;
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
    #[Initialize]
    protected function createState(): void
    {
        $this->state = new stdClass;
    }
}

class PrivateObjectPost extends Model
{
    private stdClass $state;

    /**
     * Give each constructed model its own state object.
     */
    #[Initialize]
    protected function createState(): void
    {
        $this->state = new stdClass;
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
    #[Initialize]
    protected function aliasAttributes(): void
    {
        $this->row = &$this->attributes;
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
