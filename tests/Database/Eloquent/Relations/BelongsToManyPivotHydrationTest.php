<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\Relations\BelongsToManyPivotHydrationTest;

use DateTimeInterface;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\MorphPivot;
use Hypervel\Database\Eloquent\Relations\MorphToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class BelongsToManyPivotHydrationTest extends TestCase
{
    use InteractsWithInMemoryConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->useInMemoryConnection();
        $connection->statement('create table posts (id integer primary key)');
        $connection->statement('create table tags (id integer primary key, name text)');
        $connection->statement('create table post_tag (post_id integer, tag_id integer, position integer, note text, created_at text, updated_at text)');
        $connection->statement('create table taggables (tag_id integer, taggable_id integer, taggable_type text, position integer)');
        $connection->table('posts')->insert([['id' => 1], ['id' => 2]]);
        $connection->table('tags')->insert([['id' => 1, 'name' => 'first'], ['id' => 2, 'name' => 'second'], ['id' => 3, 'name' => 'third']]);
        $connection->table('post_tag')->insert([
            ['post_id' => 1, 'tag_id' => 1, 'position' => 10, 'note' => 'a', 'created_at' => '2026-01-02 03:04:05', 'updated_at' => '2026-01-02 03:04:05'],
            ['post_id' => 1, 'tag_id' => 2, 'position' => null, 'note' => 'b', 'created_at' => '2026-01-03 03:04:05', 'updated_at' => null],
            ['post_id' => 1, 'tag_id' => 3, 'position' => 30, 'note' => null, 'created_at' => '2026-01-04 03:04:05', 'updated_at' => '2026-01-04 03:04:05'],
            ['post_id' => 2, 'tag_id' => 1, 'position' => 40, 'note' => 'd', 'created_at' => null, 'updated_at' => null],
        ]);
        $connection->table('taggables')->insert([
            ['tag_id' => 1, 'taggable_id' => 1, 'taggable_type' => Post::class, 'position' => 1],
            ['tag_id' => 2, 'taggable_id' => 1, 'taggable_type' => Post::class, 'position' => 2],
        ]);

        CountedPivot::$built = 0;
        PivotBuildingTag::$built = 0;
        PivotCountingRelation::$built = 0;
    }

    public function testEachRelatedModelGetsItsOwnPivot(): void
    {
        $post = Post::query()->find(1);
        [$first, $second, $third] = $post->tags()->orderBy('tags.id')->get()->all();

        $this->assertSame(['post_id' => 1, 'tag_id' => 1, 'position' => 10, 'note' => 'a'], $first->pivot->getAttributes());
        $this->assertSame(['post_id' => 1, 'tag_id' => 2, 'position' => null, 'note' => 'b'], $second->pivot->getAttributes());
        $this->assertSame(['post_id' => 1, 'tag_id' => 3, 'position' => 30, 'note' => null], $third->pivot->getAttributes());

        foreach ([$first, $second, $third] as $tag) {
            $this->assertSame(Pivot::class, $tag->pivot::class);
            $this->assertSame($tag->pivot->getAttributes(), $tag->pivot->getRawOriginal());
            $this->assertTrue($tag->pivot->exists);
            $this->assertFalse($tag->pivot->isDirty());
            $this->assertSame('post_tag', $tag->pivot->getTable());
            $this->assertSame('post_id', $tag->pivot->getForeignKey());
            $this->assertSame('tag_id', $tag->pivot->getRelatedKey());
            $this->assertSame($post, $tag->pivot->pivotParent);
            $this->assertSame([], $tag->pivot->getRelations());
        }

        $this->assertNotSame($first->pivot, $second->pivot);

        $first->pivot->position = 11;

        $this->assertSame(['position' => 11], $first->pivot->getDirty());
        $this->assertFalse($second->pivot->isDirty());
        $this->assertNull($second->pivot->position);
    }

    public function testEagerLoadedModelsGetThePivotOfTheirOwnParent(): void
    {
        $posts = Post::query()->with(['tags' => fn (BelongsToMany $tags) => $tags->orderBy('tags.id')])->orderBy('id')->get();

        $this->assertSame([1, 2, 3], $posts[0]->tags->map(fn (Tag $tag) => $tag->pivot->tag_id)->all());
        $this->assertSame([10, null, 30], $posts[0]->tags->map(fn (Tag $tag) => $tag->pivot->position)->all());
        $this->assertSame([['post_id' => 2, 'tag_id' => 1, 'position' => 40, 'note' => 'd']], $posts[1]->tags->map(fn (Tag $tag) => $tag->pivot->getAttributes())->all());
    }

    public function testPivotsOfARenamedRelationKeepTheirName(): void
    {
        $tags = Post::query()->find(1)->labels()->orderBy('tags.id')->get();

        $this->assertSame(['a', 'b', null], $tags->map(fn (Tag $tag) => $tag->label->note)->all());
        $this->assertFalse($tags[1]->relationLoaded('pivot'));
    }

    public function testPivotsWithTimestampsReadThemAsDates(): void
    {
        [$first, $second] = Post::query()->find(1)->datedTags()->orderBy('tags.id')->get()->all();

        $this->assertInstanceOf(DateTimeInterface::class, $first->pivot->created_at);
        $this->assertSame('2026-01-03 03:04:05', $second->pivot->created_at->format('Y-m-d H:i:s'));
        $this->assertNull($second->pivot->updated_at);
        $this->assertTrue($second->pivot->usesTimestamps());
    }

    public function testMorphPivotsKeepTheirTypeOnEveryRow(): void
    {
        $post = Post::query()->find(1);

        foreach ($post->morphedTags()->orderBy('tags.id')->get() as $index => $tag) {
            $this->assertSame(MorphPivot::class, $tag->pivot::class);
            $this->assertSame(['taggable_type' => Post::class, 'taggable_id' => 1, 'tag_id' => $index + 1, 'position' => $index + 1], $tag->pivot->getAttributes());
            $this->assertSame($post, $tag->pivot->pivotParent);
        }
    }

    public function testACustomPivotClassIsBuiltForEveryRow(): void
    {
        $tags = Post::query()->find(1)->countedTags()->orderBy('tags.id')->get();

        $this->assertSame(3, CountedPivot::$built);
        $this->assertSame([10, null, 30], $tags->map(fn (Tag $tag) => $tag->pivot->position)->all());
    }

    public function testARelatedModelsOwnPivotFactoryRunsForEveryRow(): void
    {
        $tags = Post::query()->find(1)->pivotBuildingTags()->orderBy('tags.id')->get();

        $this->assertSame(3, PivotBuildingTag::$built);
        $this->assertSame(['built 1', 'built 2', 'built 3'], $tags->map(fn (Tag $tag) => $tag->pivot->built)->all());
    }

    /**
     * @param class-string<PivotCountingPost> $post
     */
    #[TestWith([PivotCountingPost::class], 'custom relation')]
    #[TestWith([DirectKeyPivotCountingPost::class], 'custom relation that reads pivot keys directly')]
    public function testACustomRelationBuildsThePivotOfEveryRow(string $post): void
    {
        $tags = $post::query()->find(1)->tags()->orderBy('tags.id')->get();

        $this->assertSame(3, PivotCountingRelation::$built);
        $this->assertSame([10, null, 30], $tags->map(fn (Tag $tag) => $tag->pivot->position)->all());
    }
}

class Post extends Model
{
    /**
     * Get the post's tags with their pivot columns.
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withPivot('position', 'note');
    }

    /**
     * Get the post's tags with the pivot under another name.
     */
    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->as('label')->withPivot('note');
    }

    /**
     * Get the post's tags with the pivot timestamps.
     */
    public function datedTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withTimestamps();
    }

    /**
     * Get the post's tags through the polymorphic table.
     */
    public function morphedTags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable')->withPivot('position');
    }

    /**
     * Get the post's tags with a custom pivot class.
     */
    public function countedTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->using(CountedPivot::class)->withPivot('position');
    }

    /**
     * Get the post's tags as models that create their own pivots.
     */
    public function pivotBuildingTags(): BelongsToMany
    {
        return $this->belongsToMany(PivotBuildingTag::class, 'post_tag', 'post_id', 'tag_id');
    }
}

class PivotCountingPost extends Post
{
    protected ?string $table = 'posts';

    /**
     * The relation class the post's tags are read through.
     *
     * @var class-string<BelongsToMany>
     */
    protected string $relation = PivotCountingRelation::class;

    /**
     * Get the post's tags through a relation that creates its own pivots.
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'post_tag', 'post_id', 'tag_id')->withPivot('position');
    }

    /**
     * Instantiate a new BelongsToMany relationship.
     */
    protected function newBelongsToMany(
        Builder $query,
        Model $parent,
        string $table,
        string $foreignPivotKey,
        string $relatedPivotKey,
        string $parentKey,
        string $relatedKey,
        ?string $relationName = null,
    ): BelongsToMany {
        return new $this->relation($query, $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName);
    }
}

class DirectKeyPivotCountingPost extends PivotCountingPost
{
    protected string $relation = DirectKeyPivotCountingRelation::class;
}

class PivotCountingRelation extends BelongsToMany
{
    public static int $built = 0;

    /**
     * Create a new existing pivot model instance.
     */
    public function newExistingPivot(array $attributes = []): Model
    {
        ++static::$built;

        return parent::newExistingPivot($attributes);
    }
}

class DirectKeyPivotCountingRelation extends PivotCountingRelation
{
    /**
     * Determine whether the relation can read pivot keys without custom hydration.
     */
    protected function canReadPivotKeysDirectly(): bool
    {
        return true;
    }
}

class Tag extends Model
{
}

class CountedPivot extends Pivot
{
    public static int $built = 0;

    /**
     * Create a new pivot model from raw values returned from a query.
     */
    public static function fromRawAttributes(Model $parent, array $attributes, string $table, bool $exists = false): static
    {
        ++static::$built;

        return parent::fromRawAttributes($parent, $attributes, $table, $exists);
    }
}

class PivotBuildingTag extends Tag
{
    public static int $built = 0;

    protected ?string $table = 'tags';

    /**
     * Create a new pivot model instance.
     */
    public function newPivot(Model $parent, array $attributes, string $table, bool $exists, ?string $using = null): Model
    {
        $pivot = parent::newPivot($parent, $attributes, $table, $exists, $using);
        $pivot->setAttribute('built', 'built ' . ++static::$built);

        return $pivot;
    }
}
