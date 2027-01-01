<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\Relations\BelongsToManyPivotHydrationTest;

use DateTimeInterface;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Casts\AsBinary;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\MorphPivot;
use Hypervel\Database\Eloquent\Relations\MorphToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Query\Expression;
use Hypervel\Events\Dispatcher;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

use function array_keys;
use function fwrite;
use function hex2bin;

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

        $this->assertSame('local', $first->pivot_position);
        $this->assertArrayNotHasKey('pivot_position', $first->getAttributes());
        $this->assertNotSame($first->pivot, $second->pivot);

        $first->pivot->position = 11;

        $this->assertSame(['position' => 11], $first->pivot->getDirty());
        $this->assertFalse($second->pivot->isDirty());
        $this->assertNull($second->pivot->position);
    }

    public function testPivotDefaultsAndOriginalsSurviveChangesToTheSelectedColumns(): void
    {
        Model::resolveConnection()->table('post_tag')->update(['note' => 'shared']);
        Model::setEventDispatcher(new Dispatcher);
        Tag::retrieved(static function (Tag $tag): void {
            if ($tag->id === 3) {
                $tag->setRawAttributes(['pivot_0' => 'extra', 'pivot_tag_id' => 3] + $tag->getAttributes());
            }
        });

        $tags = Post::find(1)->belongsToMany(Tag::class, relation: 'tags')
            ->withPivotValue('note', 'shared')->withPivot('position')->orderBy('tags.id')->get();

        $second = ['note' => 'shared', 'post_id' => 1, 'tag_id' => 2, 'position' => null];
        $third = ['note' => 'shared', 0 => 'extra', 'tag_id' => 3, 'post_id' => 1, 'position' => 30];
        $this->assertSame($second, $tags[1]->pivot->getAttributes());
        $this->assertSame($second, $tags[1]->pivot->getRawOriginal());
        $this->assertSame($third, $tags[2]->pivot->getAttributes());
        $this->assertSame($third, $tags[2]->pivot->getRawOriginal());
        $this->assertSame(['id' => 3, 'name' => 'third'], $tags[2]->getAttributes());
        $this->assertSame([
            'id' => 3, 'name' => 'third', 'pivot_post_id' => 1, 'pivot_tag_id' => 3, 'pivot_position' => 30,
        ], $tags[2]->getRawOriginal());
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

    #[TestWith(['default'])]
    #[TestWith(['custom'])]
    #[TestWith(['morph'])]
    public function testStoredTimestampIdentifiesTheSamePivotForWritesAndRestoration(string $factory): void
    {
        $connection = Model::resolveConnection();
        $connection->statement('create table snapshots (post_id integer, post_type text, created_at text, updated_at text, note text)');
        $post = Post::find(1);
        $relation = $factory === 'morph'
            ? $post->morphToMany(Tag::class, 'post', 'snapshots', 'post_id', 'created_at', relation: 'snapshots')
            : $post->belongsToMany(Tag::class, 'snapshots', 'post_id', 'created_at', relation: 'snapshots');
        if ($factory === 'custom') {
            $relation->using(CountedPivot::class);
        }

        $second = '2026-01-02 03:04:05';
        $fraction = $second . '.123456';
        $relation->attach([$second, $fraction]);
        $attributes = $relation->newPivotQuery()->where('created_at', $fraction)->first();
        $pivot = $relation->newExistingPivot((array) $attributes);
        $this->assertSame('123456', $pivot->created_at->format('u'));

        $pivot->note = 'changed';
        $pivot->save();
        $id = $pivot->getQueueableId();
        $this->assertSame('changed', $pivot->newQueryForRestoration($id)->value('note'));
        $this->assertSame([$fraction], $pivot->newQueryForRestoration([$id])->toBase()->pluck('created_at')->all());

        $pivot->delete();
        $this->assertSame([$second => null], $relation->newPivotQuery()->pluck('note', 'created_at')->all());
    }

    public function testDelegatingFactoryKeepsTheStoredKeyAndItsOwnChanges(): void
    {
        $relation = Post::find(2)->belongsToMany(PivotBuildingTag::class, 'post_tag', 'post_id', 'updated_at', relation: 'snapshots');
        $stamp = '2026-01-02 03:04:05.123456';
        $relation->newPivotQuery()->update(['updated_at' => $stamp]);

        $pivot = $relation->newExistingPivot(['post_id' => 2, 'updated_at' => $stamp]);

        $this->assertSame($stamp, $pivot->getRawOriginal('updated_at'));
        $this->assertSame(['built' => 'built 1'], $pivot->getDirty());
    }

    public function testFactoryChangingATimestampKeyStillSavesToTheOriginalRow(): void
    {
        $relation = Post::find(2)->belongsToMany(RescheduledTag::class, 'post_tag', 'post_id', 'created_at', relation: 'snapshots');
        $second = '2026-01-02 03:04:05';
        $fraction = $second . '.123456';
        $relation->newPivotQuery()->update(['created_at' => $second]);
        $relation->attach($fraction, ['note' => 'original']);

        $pivot = $relation->newExistingPivot(['post_id' => 2, 'created_at' => $fraction]);
        $pivot->save();

        $this->assertSame('d', $relation->newPivotStatementForId($second)->value('note'));
        $this->assertSame('original', $relation->newPivotStatementForId('2026-01-03 03:04:05')->value('note'));
    }

    public function testBinaryPivotKeysKeepTheirBindingWhenRestoredAndDeleted(): void
    {
        $bytes = hex2bin('019027fe7e3a7000ace33a251e7d32db');
        $row = ['post_id' => 1, 'tag_id' => new BinaryParameter($bytes)];
        Model::resolveConnection()->table('post_tag')->insert($row);
        $stream = fopen('php://memory', 'w+b');
        try {
            fwrite($stream, $bytes);
            $pivot = Pivot::fromRawAttributes(new Post, ['post_id' => 1, 'tag_id' => $stream], 'post_tag', true)
                ->setPivotKeys('post_id', 'tag_id')
                ->mergeCasts(['tag_id' => AsBinary::uuid()]);

            $this->assertSame($bytes, $pivot->newQueryForRestoration($pivot->getQueueableId())->toBase()->value('tag_id'));
            $pivot->delete();
            $this->assertFalse(Model::resolveConnection()->table('post_tag')->where($row)->exists());
        } finally {
            fclose($stream);
        }
    }

    public function testRenamedTimestampsOnNewAndHydratedPivots(): void
    {
        $connection = Model::resolveConnection();
        $connection->statement('alter table post_tag add joined_at text');
        $connection->statement('alter table post_tag add changed_at text');
        $row = $connection->table('post_tag')->where('post_id', 2);
        $row->update(['joined_at' => '2015-09-12', 'created_at' => 'label']);

        $tags = Post::find(2)->tags()->withPivot('created_at')->withTimestamps('joined_at', 'changed_at');
        $new = $tags->newPivot(['joined_at' => '2015-09-12', 'created_at' => 'label']);
        $this->assertSame('2015-09-12 00:00:00', $new->getRawOriginal('joined_at'));
        $this->assertSame('label', $new->created_at);

        $pivot = $tags->first()->pivot;
        $this->assertSame('label', $pivot->created_at);
        $this->assertEquals($pivot->joined_at, $pivot->getOriginal('joined_at'));
        $this->assertSame('2015-09-12', $pivot->getRawOriginal('joined_at'));
        $this->assertSame('2015-09-12T00:00:00.000000Z', $pivot->withoutRelations()->toArray()['joined_at']);

        CarbonImmutable::setTestNow('2026-01-05 10:00:00');
        $pivot->position = 41;
        $pivot->save();

        $this->assertSame('2026-01-05 10:00:00', $row->value('changed_at'));
    }

    public function testSelectingADisabledTimestampLeavesItUntouched(): void
    {
        $tags = Post::find(2)->tags()->withPivot('updated_at')->withTimestamps(updatedAt: false);
        $tags->attach(2);
        $pivot = $tags->find(2)->pivot;
        $this->assertInstanceOf(DateTimeInterface::class, $pivot->created_at);
        $this->assertNull($pivot->updated_at);

        $tags->updateExistingPivot(2, ['note' => 'new']);
        $pivot->position = 20;
        $pivot->save();

        $this->assertNull($tags->find(2)->pivot->updated_at);
    }

    public function testBothDisabledTimestampsAreOrdinaryPivotColumns(): void
    {
        $tags = Post::find(2)->tags()->withPivot('created_at', 'updated_at')->withTimestamps(false, false);
        $tags->attach(2, ['updated_at' => 'manual']);

        $pivot = $tags->find(2)->pivot;
        $this->assertFalse($pivot->usesTimestamps());
        $this->assertNull($pivot->created_at);
        $this->assertSame('manual', $pivot->updated_at);
        $this->assertSame('manual', $pivot->getOriginal()['updated_at']);

        $tags->updateExistingPivot(2, ['note' => 'new']);
        $pivot->position = 20;
        $pivot->save();

        $this->assertSame('manual', $tags->find(2)->pivot->updated_at);
    }

    #[TestWith(['default'])]
    #[TestWith(['using first'])]
    #[TestWith(['using last'])]
    public function testUpdateOnlyPivotsMaintainTheirTimestamp(string $factory): void
    {
        $relation = Post::find(1)->tags();
        $tags = match ($factory) {
            'default' => $relation->withTimestamps(createdAt: false),
            'using first' => $relation->using(UpdateOnlyPivot::class)->withTimestamps(createdAt: false),
            'using last' => $relation->withTimestamps(createdAt: false)->using(UpdateOnlyPivot::class),
        };

        $pivot = $tags->find(1)->pivot;
        $this->assertSame($factory === 'default' ? Pivot::class : UpdateOnlyPivot::class, $pivot::class);
        $this->assertInstanceOf(DateTimeInterface::class, $pivot->updated_at);

        CarbonImmutable::setTestNow('2026-01-05 10:00:00');
        $pivot->note = 'new';
        $pivot->save();
        $this->assertSame('2026-01-05 10:00:00', $pivot->getRawOriginal('updated_at'));

        CarbonImmutable::setTestNow('2026-01-06 10:00:00');
        $tags->updateExistingPivot(1, ['note' => 'changed']);
        $this->assertSame('2026-01-06 10:00:00', $tags->find(1)->pivot->getRawOriginal('updated_at'));
    }

    public function testSelectingOnlyUpdatedAtMaintainsItWithoutInsertingCreatedAt(): void
    {
        $tags = Post::find(2)->tags()->using(CountedPivot::class)->withPivot('updated_at');
        CarbonImmutable::setTestNow('2026-01-04 10:00:00');
        $tags->attach(2);
        $this->assertNull($tags->newPivotStatementForId(2)->value('created_at'));
        $pivot = $tags->find(2)->pivot;

        CarbonImmutable::setTestNow('2026-01-05 10:00:00');
        $pivot->note = 'updated';
        $pivot->save();

        $this->assertSame('2026-01-05 10:00:00', $tags->find(2)->pivot->getRawOriginal('updated_at'));
    }

    public function testOnlyNamedPivotColumnsProvideDefaults(): void
    {
        $tags = Post::find(2)->tags()
            ->withPivotValue('post_tag.note', 'blue')
            ->withPivotValue('tags.name', 'second')
            ->withPivotValue(new Expression('upper(post_tag.note)'), 'BLUE');

        $tags->attach([2, 3]);

        $this->assertSame(['note' => 'blue'], $tags->newPivot()->getAttributes());
        $this->assertSame([2], $tags->get()->modelKeys());
    }

    public function testNumericColumnsRemainDistinctOnThePivotAndRelatedModel(): void
    {
        $connection = Model::resolveConnection();
        $connection->statement('alter table post_tag add "0" text');
        $connection->statement('alter table post_tag add "1" text');
        $tags = Post::find(2)->tags()->withPivotValue(['1' => 'blue'])->withTimestamps('0', false);
        $tags->attach(2);

        $tag = $tags->selectRaw('tags.id, tags.name as "2"')->first();
        $this->assertSame('second', $tag->getAttributes()[2]);
        $this->assertSame('blue', $tag->pivot->getAttributes()[1]);
        $this->assertInstanceOf(DateTimeInterface::class, $tag->pivot->getAttribute('0'));
    }

    public function testMorphPivotDefaultsRespectExplicitValuesAndTimestampNames(): void
    {
        Model::resolveConnection()->statement('alter table taggables add joined_at text');
        $tags = Post::find(1)->morphedTags()->withPivotValue('position', 1)->withTimestamps('joined_at', false);
        $this->assertSame(['taggable_type' => Post::class, 'position' => 1], $tags->newPivot()->getAttributes());
        $this->assertSame(3, $tags->newPivot(['position' => 3])->position);

        $tags->attach(3);
        $this->assertInstanceOf(DateTimeInterface::class, $tags->find(3)->pivot->joined_at);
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

    public function testRelationReadsKeepColumnSelectionsLocal(): void
    {
        $tags = Post::query()->find(1)->tags();
        $tags->lazyById(3)->first();

        $this->assertSame(['id'], array_keys($tags->get(['tags.id'])->first()->getAttributes()));
        $this->assertSame(['name'], array_keys($tags->get(['tags.name'])->first()->getAttributes()));

        $tag = $tags->select('tags.id')->lazyById(3)->first();

        $this->assertSame(['id'], array_keys($tag->getAttributes()));
        $this->assertSame(10, $tag->pivot->position);
    }

    public function testInterleavedLazyReadsKeepIndependentMorphPivots(): void
    {
        $tags = Post::query()->find(1)->morphedTags()->lazyById(1);
        $first = $tags->getIterator();
        $first->current()->pivot->position = 99;

        $this->assertSame(1, $tags->first()->pivot->position);
        $first->next();
        $this->assertInstanceOf(MorphPivot::class, $first->current()->pivot);
        $this->assertSame(2, $first->current()->pivot->position);
    }

    public function testLazyReadsBuildCustomPivotsOnlyForRowsReached(): void
    {
        $tags = Post::query()->find(1)->countedTags()->lazyById(3);

        $this->assertSame(10, $tags->first()->pivot->position);
        $this->assertSame(1, CountedPivot::$built);
    }

    public function testACustomPivotClassIsBuiltForEveryRow(): void
    {
        $tags = Post::query()->find(1)->countedTags()->orderBy('tags.id')->get();

        $this->assertSame(3, CountedPivot::$built);
        $this->assertSame([10, null, 30], $tags->map(fn (Tag $tag) => $tag->pivot->position)->all());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testARelatedModelsOwnPivotFactoryRunsForEveryRow(bool $timestamps): void
    {
        $relation = Post::query()->find(1)->pivotBuildingTags();
        if ($timestamps) {
            $relation->withTimestamps();
        }
        $tags = $relation->orderBy('tags.id')->get();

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
    public string $pivot_position = 'local';
}

class UpdateOnlyPivot extends Pivot
{
    /**
     * Disable the creation timestamp.
     */
    public function getCreatedAtColumn(): ?string
    {
        return null;
    }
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

class RescheduledTag extends Tag
{
    protected ?string $table = 'tags';

    /**
     * Move the snapshot to a different date before saving it.
     */
    public function newPivot(Model $parent, array $attributes, string $table, bool $exists, ?string $using = null): Model
    {
        $pivot = parent::newPivot($parent, $attributes, $table, $exists, $using);
        $pivot->created_at = '2026-01-03 03:04:05';

        return $pivot;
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
