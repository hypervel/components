<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Feature;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\HasOne;
use Hypervel\Scout\Attributes\SearchUsing;
use Hypervel\Scout\Attributes\SearchUsingPrefix;
use Hypervel\Scout\Searchable;
use Hypervel\Tests\Scout\Fixtures\Models\BookmarkWithSearchUsing;
use Hypervel\Tests\Scout\Fixtures\Models\ChirpWithSearchUsing;
use Hypervel\Tests\Scout\Fixtures\Models\NoteWithSearchUsing;
use Hypervel\Tests\Scout\Fixtures\Models\SearchableModel;
use Hypervel\Tests\Scout\ScoutTestCase;

class SearchUsingTest extends ScoutTestCase
{
    /**
     * Configure Scout to use the database engine.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('scout.driver', 'database');
    }

    public function testTheDatabaseEngineSearchesTheColumnsOfARelatedModel(): void
    {
        $laravel = ChirpWithSearchUsing::create(['content' => 'Hypervel 0.4 is out']);
        $other = ChirpWithSearchUsing::create(['content' => 'Lunch time']);
        $bookmark = BookmarkWithSearchUsing::create(['chirp_id' => $laravel->id, 'label' => 'news']);
        BookmarkWithSearchUsing::create(['chirp_id' => $other->id, 'label' => 'food']);

        $this->assertSame([$bookmark->id], BookmarkWithSearchUsing::search('hypervel')->get()->modelKeys());
        $this->assertSame([$bookmark->id], BookmarkWithSearchUsing::search('news')->get()->modelKeys());
    }

    public function testTheDatabaseEngineSearchesARelatedModelWithoutSearchableTrait(): void
    {
        $chirp = NonSearchableChirp::create(['content' => 'Plain related model']);
        $other = NonSearchableChirp::create(['content' => 'Unrelated content']);
        $bookmark = BookmarkWithNonSearchableChirp::create(['chirp_id' => $chirp->id, 'label' => 'news']);
        BookmarkWithNonSearchableChirp::create(['chirp_id' => $other->id, 'label' => 'food']);

        $this->assertSame([$bookmark->id], BookmarkWithNonSearchableChirp::search('plain')->get()->modelKeys());
        $this->assertSame([], BookmarkWithNonSearchableChirp::search('related')->get()->modelKeys());
    }

    public function testTheDatabaseEngineSearchesThroughAHasManyRelationship(): void
    {
        $chirp = ChirpWithSearchUsing::create(['content' => 'Hello']);
        ChirpWithSearchUsing::create(['content' => 'Goodbye']);
        BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'favorite']);

        $this->assertSame([$chirp->id], ChirpWithSearchUsing::search('favor')->get()->modelKeys());
    }

    public function testTheDatabaseEngineTakesItsColumnsFromTheAttribute(): void
    {
        $model = new BookmarkWithSearchUsing;
        $grammar = $model->getConnection()->getQueryGrammar();
        $like = $model->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
        $bookmarks = $grammar->wrapTable('bookmarks');
        $chirps = $grammar->wrapTable('chirps');
        $label = $grammar->wrap('bookmarks.label');
        $chirpId = $grammar->wrap('bookmarks.chirp_id');
        $id = $grammar->wrap('chirps.id');
        $content = $grammar->wrap('chirps.content');

        BookmarkWithSearchUsing::search('hypervel')->query(function ($builder) use ($bookmarks, $chirps, $label, $chirpId, $id, $content, $like): void {
            $this->assertSame(
                "select * from {$bookmarks} where ({$label} {$like} ? or exists (select * from {$chirps} where ({$chirpId} = {$id}) and (({$content} {$like} ?))))",
                $builder->toSql(),
            );
        })->get();
    }

    public function testTheSearchableArrayHoldsTheValuesOfTheSearchableFields(): void
    {
        $chirp = ChirpWithSearchUsing::create(['content' => 'Hello']);
        $bookmark = BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'greeting']);
        BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'saved']);

        $this->assertSame(
            ['label' => 'greeting', 'chirp' => ['content' => 'Hello']],
            BookmarkWithSearchUsing::find($bookmark->id)->toSearchableArray(),
        );
        $this->assertSame(
            ['content' => 'Hello', 'bookmarks' => ['label' => ['greeting', 'saved']]],
            ChirpWithSearchUsing::find($chirp->id)->toSearchableArray(),
        );
    }

    public function testTheRelatedModelsAreLoadedBeforeIndexing(): void
    {
        $chirp = ChirpWithSearchUsing::create(['content' => 'First']);
        BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'one']);
        BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'two']);

        $bookmarks = BookmarkWithSearchUsing::all();
        $bookmarks->first()->makeSearchableUsing($bookmarks);

        $this->assertSame(['chirp'], (new BookmarkWithSearchUsing)->searchableRelations());
        $this->assertTrue($bookmarks->every(fn (BookmarkWithSearchUsing $bookmark): bool => $bookmark->relationLoaded('chirp')));
    }

    public function testAModelWithoutTheAttributeIsIndexedAsBefore(): void
    {
        $this->assertNull((new SearchableModel)->searchableFields());
    }

    public function testThePrefixAttributeCanBePlacedOnTheClass(): void
    {
        $chirp = ChirpWithSearchUsing::create(['content' => 'Hypervel 0.4 is out']);
        $bookmark = BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'news']);

        $this->assertSame([$bookmark->id], BookmarkWithClassPrefix::search('new')->get()->modelKeys());
        $this->assertSame([$bookmark->id], BookmarkWithClassPrefix::search('hypervel')->get()->modelKeys());
        $this->assertSame([], BookmarkWithClassPrefix::search('ews')->get()->modelKeys());
        $this->assertSame([], BookmarkWithClassPrefix::search('0.4')->get()->modelKeys());
    }

    public function testThePrefixAttributeIsInheritedFromAParentClass(): void
    {
        $chirp = ChirpWithSearchUsing::create(['content' => 'Hypervel 0.4 is out']);
        BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'news']);

        $this->assertSame([], BookmarkInheritingClassPrefix::search('ews')->get()->modelKeys());
        $this->assertCount(1, BookmarkInheritingClassPrefix::search('new')->get());
    }

    public function testTheClassAttributesAreResolvedOncePerModel(): void
    {
        $attribute = BookmarkInheritingClassPrefix::resolveSearchAttribute(SearchUsing::class);

        $this->assertSame(['label', 'chirp.content'], $attribute->fields);
        $this->assertSame($attribute, BookmarkInheritingClassPrefix::resolveSearchAttribute(SearchUsing::class));
        $this->assertNull(SearchableModel::resolveSearchAttribute(SearchUsing::class));
    }

    public function testTheCollectionEngineSearchesTheRelatedValues(): void
    {
        config(['scout.driver' => 'collection']);

        $chirp = ChirpWithSearchUsing::create(['content' => 'Hypervel 0.4 is out']);
        $other = ChirpWithSearchUsing::create(['content' => 'Other']);
        $bookmark = BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'news']);
        BookmarkWithSearchUsing::create(['chirp_id' => $other->id, 'label' => 'food']);

        $this->assertSame([$bookmark->id], BookmarkWithSearchUsing::search('hypervel')->get()->modelKeys());
    }

    public function testFieldsMayReachThroughNestedRelationships(): void
    {
        $chirp = ChirpWithSearchUsing::create(['content' => 'Thread']);
        $other = ChirpWithSearchUsing::create(['content' => 'Other']);
        $news = BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'news']);
        $saved = BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'saved']);
        BookmarkWithSearchUsing::create(['chirp_id' => $other->id, 'label' => 'food']);

        $this->assertEqualsCanonicalizing([$news->id, $saved->id], BookmarkWithNestedSearchUsing::search('saved')->get()->modelKeys());
        $this->assertSame(
            ['label' => 'news', 'chirp' => ['bookmarks' => ['label' => ['news', 'saved']]]],
            BookmarkWithNestedSearchUsing::find($news->id)->toSearchableArray(),
        );
        $this->assertSame(['chirp.bookmarks'], (new BookmarkWithNestedSearchUsing)->searchableRelations());
    }

    public function testFieldsMayReadAValueInsideAJsonColumn(): void
    {
        $note = NoteWithSearchUsing::create(['meta' => ['title' => 'Release notes']]);
        NoteWithSearchUsing::create(['meta' => ['title' => 'Groceries']]);

        $this->assertSame([$note->id], NoteWithSearchUsing::search('release')->get()->modelKeys());
        $this->assertSame(['meta' => ['title' => 'Release notes'], 'chirp' => ['content' => null]], $note->toSearchableArray());
        $this->assertSame('Release notes', NoteWithoutCast::find($note->id)->toSearchableArray()['meta']['title']);
    }

    public function testFieldsMayReadAJsonValueOnARelatedModel(): void
    {
        $chirp = ChirpWithSearchUsing::create(['content' => 'Thread']);
        $other = ChirpWithSearchUsing::create(['content' => 'Other']);
        $bookmark = BookmarkWithSearchUsing::create(['chirp_id' => $chirp->id, 'label' => 'news']);
        BookmarkWithSearchUsing::create(['chirp_id' => $other->id, 'label' => 'food']);
        NoteWithSearchUsing::create(['chirp_id' => $chirp->id, 'meta' => ['author' => ['name' => 'Taylor']]]);

        $this->assertSame([$bookmark->id], BookmarkWithRelatedJson::search('taylor')->get()->modelKeys());
        $this->assertSame(
            ['label' => 'news', 'note' => ['meta' => ['author' => ['name' => 'Taylor']]]],
            BookmarkWithRelatedJson::find($bookmark->id)->toSearchableArray(),
        );
        $this->assertSame(['note'], (new BookmarkWithRelatedJson)->searchableRelations());
    }

    public function testTheCollectionEngineSearchesJsonValues(): void
    {
        config(['scout.driver' => 'collection']);

        $note = NoteWithSearchUsing::create(['meta' => ['title' => 'Release notes']]);
        NoteWithSearchUsing::create(['meta' => ['title' => 'Groceries']]);

        $this->assertSame([$note->id], NoteWithSearchUsing::search('release')->get()->modelKeys());
    }
}

#[SearchUsing(['label', 'chirp.content'])]
#[SearchUsingPrefix(['label', 'chirp.content'])]
class BookmarkWithClassPrefix extends BookmarkWithSearchUsing
{
}

class BookmarkInheritingClassPrefix extends BookmarkWithClassPrefix
{
}

#[SearchUsing(['label', 'chirp.bookmarks.label'])]
class BookmarkWithNestedSearchUsing extends BookmarkWithSearchUsing
{
}

#[SearchUsing(['label', 'note.meta->author->name'])]
class BookmarkWithRelatedJson extends BookmarkWithSearchUsing
{
    /**
     * Get the note associated with the bookmark's chirp.
     *
     * @return HasOne<NoteWithSearchUsing, $this>
     */
    public function note(): HasOne
    {
        return $this->hasOne(NoteWithSearchUsing::class, 'chirp_id', 'chirp_id');
    }
}

class NoteWithoutCast extends NoteWithSearchUsing
{
    protected array $casts = [];
}

#[SearchUsingPrefix(['content'])]
class NonSearchableChirp extends Model
{
    protected ?string $table = 'chirps';

    protected array $guarded = [];
}

#[SearchUsing(['label', 'chirp.content'])]
class BookmarkWithNonSearchableChirp extends Model
{
    use Searchable;

    protected ?string $table = 'bookmarks';

    protected array $guarded = [];

    /**
     * Get the non-searchable chirp this bookmark belongs to.
     *
     * @return BelongsTo<NonSearchableChirp, $this>
     */
    public function chirp(): BelongsTo
    {
        return $this->belongsTo(NonSearchableChirp::class, 'chirp_id');
    }
}
