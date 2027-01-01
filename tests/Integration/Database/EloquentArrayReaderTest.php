<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\EloquentArrayReaderTest;

use Hypervel\Database\Eloquent\ArrayBatch;
use Hypervel\Database\Eloquent\Attributes\CollectedBy;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\HasManyThrough;
use Hypervel\Database\Iteration;
use Hypervel\Database\MultipleRecordsFoundException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;

use function array_column;
use function array_keys;
use function array_map;
use function array_push;
use function strtolower;

class EloquentArrayReaderTest extends DatabaseTestCase
{
    /**
     * Create books with shared, missing and null owners.
     */
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('authors', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('books', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('author_id')->nullable();
            $table->string('title');
            $table->timestamps();
        });
        Schema::create('reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('book_id');
            $table->foreignId('author_id');
        });

        Author::insert([['id' => 1, 'name' => 'Ann'], ['id' => 2, 'name' => 'Sam']]);
        Book::insert([
            ['id' => 1, 'author_id' => 1, 'title' => 'A', 'created_at' => '2025-02-01 12:34:56'],
            ['id' => 2, 'author_id' => 1, 'title' => 'B', 'created_at' => null],
            ['id' => 3, 'author_id' => 2, 'title' => 'C', 'created_at' => null],
            ['id' => 4, 'author_id' => null, 'title' => 'D', 'created_at' => null],
            ['id' => 5, 'author_id' => 9, 'title' => 'E', 'created_at' => null],
        ]);
        Review::insert([['id' => 1, 'book_id' => 1, 'author_id' => 2], ['id' => 2, 'book_id' => 2, 'author_id' => 2]]);
    }

    public function testReadsMatchModelsAndReuseTheSnapshot(): void
    {
        $query = Book::with('primaryAuthor')->orderBy('id');
        $reader = $query->asArray();
        $expected = $query->get();
        $query->whereKey(5);

        $this->assertSame($expected[0]->toArray(), $reader->first());
        $this->assertSame($expected[1]->toArray(), $reader->find(2));
        $this->assertSame($expected[2]->toArray(), $reader->findOrFail(3));
        $this->assertNull($reader->find(100));
        $this->assertSame([], $reader->findMany([])->all());
        $this->assertSame([$expected[1]->toArray()], $reader->findMany($expected[1])->all());
        $this->assertSame($expected->take(2)->toArray(), $reader->findMany($expected->take(2))->all());
        $this->assertSame($expected->take(2)->toArray(), $reader->find([1, 2])->all());
        $this->assertSame($expected->take(2)->toArray(), $reader->findOrFail([1, 2])->all());
        $this->assertSame($expected[4]->toArray(), $query->asArray()->sole());

        $records = $reader->get();
        $this->assertSame(BaseCollection::class, $records::class);
        $this->assertSame($expected->toArray(), $records->all());
        $this->assertSame('Ann', $records[0]['primary_author']['name']);
        $this->assertNull($records[3]['primary_author']);
        $this->assertNull($records[4]['primary_author']);
        $this->assertArrayNotHasKey('id', $records[0]);
        $this->assertArrayNotHasKey('author_id', $records[0]);
    }

    public function testMissingRecordsAndMultipleMatchesKeepTheirExceptions(): void
    {
        $empty = Book::whereKey(100)->asArray();
        $this->assertNull($empty->first());

        foreach ([$empty->firstOrFail(...), $empty->sole(...), fn () => Book::query()->asArray()->findOrFail([1, 100])] as $read) {
            try {
                $read();
                $this->fail('Expected a missing model.');
            } catch (ModelNotFoundException $exception) {
                $this->assertSame(Book::class, $exception->getModel());
            }
        }

        $this->expectException(MultipleRecordsFoundException::class);
        Book::query()->asArray()->sole();
    }

    public function testCastsVisibilityAndDatesUseTheEffectiveQuerySettings(): void
    {
        $query = Book::withCount('reviews')->withCasts(['created_at' => 'immutable_datetime', 'reviews_count' => 'bool', 'author_id' => 'string'])
            ->with('primaryAuthor')->orderBy('id');
        $this->assertSame($query->get()->toArray(), $query->asArray()->get()->all());
        $this->assertTrue($query->asArray()->get()[0]['reviews_count']);

        $plain = Book::orderBy('id');
        $this->assertSame($plain->get()->toArray(), $plain->asArray()->get()->all());
        Book::withoutTimestamps(function () use ($plain): void {
            $this->assertSame($plain->get()->toArray(), $plain->asArray()->get()->all());
        });

        $numeric = Book::select('title as 42')->orderBy('id');
        $this->assertSame([['A'], ['B'], ['C'], ['D'], ['E']], $numeric->asArray()->get()->all());
    }

    public function testWarmBatchesFilterRelationsByTheirOriginalNames(): void
    {
        $query = VisibleBook::with('primaryAuthor', 'editor')->orderBy('id');
        $reader = $query->asArray();
        $expected = $reader->get()->all();

        $this->assertInstanceOf(ArrayBatch::class, (clone $query)->getForArrayReader());
        $this->assertSame(['title' => 'A', 'primaryAuthor' => ['id' => 1, 'name' => 'Ann']], $expected[0]);
        $this->assertSame($expected, $reader->get()->all());
    }

    public function testWarmReadsRequireTheForeignKey(): void
    {
        Book::query()->asArray()->get();

        foreach ([
            fn () => Book::with('primaryAuthor')->select('title')->get(),
            fn () => Book::with('primaryAuthor')->select('title')->asArray()->get(),
            fn () => Book::with('primaryAuthor')->asArray()->firstOrFail('title'),
        ] as $read) {
            try {
                $read();
                $this->fail('The missing foreign key was ignored.');
            } catch (MissingAttributeException $exception) {
                $this->assertStringContainsString('[author_id]', $exception->getMessage());
            }
        }
    }

    public function testEagerLoadsRunInOrderAndOnlyOnceWhenAConstraintAddsDefaults(): void
    {
        $events = [];
        $query = Book::with([
            'primaryAuthor' => function (BelongsTo $relation) use (&$events): void {
                $events[] = 'first';
                $relation->orderBy('id')->afterQuery(function (Collection $authors) use (&$events): void {
                    $events[] = $authors->modelKeys();
                });
            },
            'editor' => function (BelongsTo $relation) use (&$events): void {
                $events[] = 'second';
                $relation->whereIn('id', $events[1])->withDefault(function (Author $author, Book $book): void {
                    $author->name = $book->title;
                });
            },
            'reviews',
        ])->orderBy('id');

        DB::enableQueryLog();
        $expected = $query->get()->toArray();
        $queries = DB::getQueryLog();
        $events = [];
        DB::flushQueryLog();
        $records = $query->asArray()->get()->all();
        $this->assertSame($expected, $records);
        $this->assertSame('E', $records[4]['editor']['name']);
        $this->assertSame(['first', [1, 2], 'second'], $events);
        $this->assertSame(array_column($queries, 'query'), array_column(DB::getQueryLog(), 'query'));
        $this->assertSame(array_column($queries, 'bindings'), array_column(DB::getQueryLog(), 'bindings'));
    }

    public function testNumericDynamicRelationsKeepTheirNamesAcrossEagerLoads(): void
    {
        Book::resolveRelationUsing('0', static fn (Book $book) => $book->primaryAuthor());
        Book::resolveRelationUsing('123', static fn (Book $book) => $book->editor());

        $book = Book::query()->with('0')->with(['123' => ['books']])->findOrFail(1);
        $this->assertSame('Ann', $book->getRelation('0')->name);
        $this->assertCount(2, $book->getRelation('123')->getRelation('books'));
        $loads = $book->newQuery()->withoutEagerLoad(['0'])->getEagerLoads();
        $this->assertSame([123], array_keys($loads));

        $author = $book->getRelation('0');
        $book->loadMissing('0.books');
        $this->assertSame($author, $book->getRelation('0'));
        $this->assertCount(2, $author->getRelation('books'));

        $book->setRelation('123', null)->setRelation('456', 'local')->refresh();
        $this->assertSame('Ann', $book->getRelation('123')->name);
        $this->assertSame('local', $book->getRelation('456'));

        $joined = Book::withJoined('primaryAuthor:id,name')->with('123', null)->findOrFail(1);
        $this->assertSame('Ann', $joined->getRelation('123')->name);

        $query = Book::with('123', 'reviews')->orderBy('id');
        $expected = $query->get()->toArray();
        $this->assertSame('Ann', $expected[0][0]['name']);
        $this->assertSame($expected, $query->asArray()->get()->all());
    }

    public function testNestedJoinedAndNonBelongsToRelationsKeepTheirOutput(): void
    {
        foreach ([
            Book::with('primaryAuthor.books', 'editor'),
            Book::with('primaryAuthor', 'reviews'),
            Book::withJoined('primaryAuthor:id,name'),
            Book::with('reviewers'),
        ] as $query) {
            $query->orderBy('id');
            $this->assertSame($query->get()->toArray(), $query->asArray()->get()->all());
        }

        $book = Book::findOrFail(1);
        $author = Author::findOrFail(1);

        foreach ([$book->primaryAuthor(), $book->reviewers(), $author->books(), $author->reviews()] as $relation) {
            $this->assertSame((clone $relation)->get()->toArray(), $relation->asArray()->get()->all());
            $this->assertSame((clone $relation)->first()->toArray(), $relation->asArray()->first());
        }

        $this->assertSame(1, (int) $book->reviewers()->asArray()->findOrFail(2)['pivot']['book_id']);
        $reviews = $author->reviews()->orderBy('reviews.id');
        foreach ([$book->reviewers(), $reviews] as $relation) {
            $page = $relation->asArray()->paginate(fn (int $total): int => $total);
            $this->assertSame((clone $relation)->paginate($page->total())->toArray(), $page->toArray());
        }

        $this->assertSame((clone $reviews)->simplePaginate(1)->toArray(), $reviews->asArray()->simplePaginate(1)->toArray());
        $this->assertFalse($reviews->asArray()->chunk(1, function (BaseCollection $rows): Iteration {
            $this->assertSame(1, (int) $rows[0]['hypervel_through_key']);

            return Iteration::Stop;
        }));
    }

    public function testHooksReceiveModelsAndScopesApplyOnce(): void
    {
        $events = [];
        $reader = Book::query()->withGlobalScope('recent', function (Builder $query) use (&$events): void {
            $events[] = 'scope';
            $query->whereKey([1, 2])->orderBy('id');
        })->asArray();
        $this->assertCount(2, $reader->get());

        Book::retrieved(function (Book $book) use (&$events): void {
            $events[] = $book->id;
            $book->title .= '!';
        });

        $this->assertSame(['A!', 'B!'], $reader->get()->pluck('title')->all());
        $this->assertSame(['scope', 'scope', 1, 2], $events);

        $records = Book::orderBy('id')->afterQuery(fn (Collection $books) => $books->take(2)->makeVisible('id'))->asArray()->get();
        $this->assertSame([1, 2], $records->pluck('id')->all());
    }

    public function testTheFirstReadDiscoversAccessorsOnAStoredModel(): void
    {
        $reader = LabeledBook::orderBy('id')->limit(2)->asArray();

        $this->assertSame(['a', 'b'], $reader->get()->pluck('title')->all());
        $this->assertSame(['a', 'b'], $reader->get()->pluck('title')->all());
    }

    public function testCollectionAndModelCustomizationsArePreserved(): void
    {
        foreach ([CollectedBook::query(), FormattedBook::query(), Book::withCasts(['created_at' => 'datetime:Y'])] as $query) {
            $query->orderBy('id');
            $this->assertSame($query->get()->toArray(), $query->asArray()->get()->all());
            $this->assertSame($query->get()->take(2)->toArray(), $query->asArray()->simplePaginate(2)->items());
        }
    }

    public function testPaginationPreservesHiddenCursorKeysAndPageBoundaries(): void
    {
        $query = Book::with('primaryAuthor')->orderBy('id');
        $reader = $query->asArray();

        $this->assertSame((clone $query)->paginate(2, page: 2)->toArray(), $reader->paginate(fn (int $total) => $total - 3, page: 2)->toArray());
        $this->assertSame((clone $query)->simplePaginate(2)->toArray(), $reader->simplePaginate(2)->toArray());
        $this->assertSame([], $reader->paginate(total: 0)->items());

        $first = $reader->cursorPaginate(2);
        $second = $reader->cursorPaginate(2, cursor: $first->nextCursor());
        $this->assertSame(['C', 'D'], $second->getCollection()->pluck('title')->all());
        $this->assertSame((clone $query)->cursorPaginate(2, cursor: $first->nextCursor())->toArray(), $second->toArray());
        $this->assertSame($first->items(), $reader->cursorPaginate(2, cursor: $second->previousCursor())->items());
    }

    public function testChunkAndLazyReadsPageByTheHiddenId(): void
    {
        $reader = Book::orderBy('id')->offset(1)->limit(3)->asArray();
        $pages = [];
        $this->assertTrue($reader->chunk(2, function (BaseCollection $records, int $page) use (&$pages): void {
            $pages[$page] = $records->pluck('title')->all();
        }));
        $this->assertSame([1 => ['B', 'C'], 2 => ['D']], $pages);
        $this->assertFalse($reader->chunk(1, fn () => Iteration::Stop));

        $reader = Book::query()->asArray();
        foreach (['chunkById' => 'lazyById', 'chunkByIdDesc' => 'lazyByIdDesc'] as $chunk => $lazy) {
            $titles = [];
            $reader->{$chunk}(2, function (BaseCollection $records) use (&$titles): void {
                array_push($titles, ...$records->pluck('title')->all());
            });
            $this->assertSame($chunk === 'chunkById' ? ['A', 'B', 'C', 'D', 'E'] : ['E', 'D', 'C', 'B', 'A'], $titles);
            $this->assertSame($titles, $reader->{$lazy}(2)->pluck('title')->all());
        }

        FormattedBook::$conversions = 0;
        $this->assertSame('A!', FormattedBook::orderBy('id')->asArray()->lazy(3)->first()['label']);
        $this->assertSame(1, FormattedBook::$conversions);
        FormattedBook::$conversions = 0;
        $this->assertTrue(FormattedBook::orderBy('id')->asArray()->simplePaginate(2)->hasMorePages());
        $this->assertSame(2, FormattedBook::$conversions);
    }
}

class Book extends Model
{
    protected array $hidden = ['id', 'author_id'];

    /**
     * Get the book's author.
     */
    public function primaryAuthor(): BelongsTo
    {
        return $this->belongsTo(Author::class, 'author_id');
    }

    /**
     * Get the editor from the same author list.
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(Author::class, 'author_id');
    }

    /**
     * Get the book's reviews.
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /**
     * Get the authors who reviewed the book.
     */
    public function reviewers(): BelongsToMany
    {
        return $this->belongsToMany(Author::class, 'reviews');
    }
}

class Author extends Model
{
    public bool $timestamps = false;

    /**
     * Get the author's books.
     */
    public function books(): HasMany
    {
        return $this->hasMany(Book::class);
    }

    /**
     * Get the reviews of the author's books.
     */
    public function reviews(): HasManyThrough
    {
        return $this->hasManyThrough(Review::class, Book::class);
    }
}

class Review extends Model
{
    public bool $timestamps = false;
}

class VisibleBook extends Book
{
    public static bool $snakeAttributes = false;

    protected ?string $table = 'books';

    protected array $visible = ['title', 'primaryAuthor'];
}

class LabeledBook extends Book
{
    protected ?string $table = 'books';

    /**
     * Build the accessor from the stored title.
     */
    protected function title(): Attribute
    {
        $title = strtolower($this->getRawOriginal('title'));

        return Attribute::get(static fn (): string => $title);
    }
}

class FormattedBook extends Book
{
    public static int $conversions = 0;

    protected ?string $table = 'books';

    protected array $appends = ['label'];

    /**
     * Format a visible label.
     */
    public function getLabelAttribute(): string
    {
        ++self::$conversions;

        return $this->title . '!';
    }
}

#[CollectedBy(BookCollection::class)]
class CollectedBook extends Book
{
    protected ?string $table = 'books';
}

class BookCollection extends Collection
{
    /**
     * Include the page position in each record.
     */
    public function toArray(): array
    {
        return array_map(static fn (int $index, Book $book) => ['position' => $index, 'title' => $book->title], array_keys($this->all()), $this->all());
    }
}
