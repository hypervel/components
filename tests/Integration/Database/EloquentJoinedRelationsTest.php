<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\EloquentJoinedRelationsTest;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;
use InvalidArgumentException;

use function array_keys;

class EloquentJoinedRelationsTest extends DatabaseTestCase
{
    /**
     * Exercise prefixed table names and unprefixed result columns together.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $config->set('database.connections.' . $config->string('database.default') . '.prefix', 'library_');
    }

    /**
     * Create books with shared, deleted, missing and null authors.
     */
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('authors', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->softDeletes();
        });
        Schema::create('books', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('author_id')->nullable();
            $table->foreignId('editor_id')->nullable();
        });

        Author::insert([
            ['id' => 1, 'name' => 'Jane', 'deleted_at' => null],
            ['id' => 2, 'name' => 'Ben', 'deleted_at' => '2025-01-01 00:00:00'],
        ]);
        Book::insert([
            ['id' => 1, 'author_id' => 1, 'editor_id' => 2],
            ['id' => 2, 'author_id' => 1, 'editor_id' => null],
            ['id' => 3, 'author_id' => 2, 'editor_id' => 1],
            ['id' => 4, 'author_id' => 3, 'editor_id' => null],
            ['id' => 5, 'author_id' => null, 'editor_id' => null],
        ]);
    }

    public function testJoinedLoadsMatchOrdinaryEagerLoadingWithSharedOwnersScopesAndDefaults(): void
    {
        $query = Book::where('id', '>', 0)->orderBy('id');
        $expected = (clone $query)->with(['author:id,name', 'editor' => fn ($relation) => $relation->withTrashed()->select('id', 'name')->where('name', 'Ben')])->get();
        $retrieved = [];
        Author::retrieved(function (Author $author) use (&$retrieved): void {
            $retrieved[] = $author->name;
        });

        DB::enableQueryLog();
        $books = $query->withJoined([
            'author:id,name,id',
            'editor:id,name' => fn (BelongsTo $relation) => $relation->withTrashed()->where('name', 'Ben'),
        ])->get();

        $this->assertCount(1, DB::getQueryLog());
        $this->assertSame(['Jane', 'Ben'], $retrieved);
        $this->assertSame($expected->toArray(), $books->toArray());
        $this->assertSame($books[0]->author, $books[1]->author);
        $this->assertSame('Guest', $books[2]->author->name);
        $this->assertNull($books[2]->editor);
    }

    public function testNestedLoadsAndCallbacksRunOnHydratedModels(): void
    {
        $seen = [];
        DB::enableQueryLog();
        $book = Book::with('author.books', 'editor')->withJoined('author:id,name', function (BelongsTo $relation) use (&$seen): void {
            $relation->afterQuery(function (Collection $authors) use (&$seen): void {
                $seen = $authors->first()->getRelation('books')->modelKeys();
            });
        })->select('id', 'author_id', 'editor_id')->findOrFail(1);

        $this->assertCount(3, DB::getQueryLog());
        $this->assertNull($book->getRelation('editor'));
        $this->assertEqualsCanonicalizing([1, 2], $seen);
        $this->assertSame(['id', 'author_id', 'editor_id'], array_keys($book->getAttributes()));
        $this->assertSame('Jane', $book->author->name);
    }

    public function testUnselectedForeignKeyDoesNotHydrateAnOwner(): void
    {
        Author::retrieved(fn () => $this->fail('The foreign key was not selected.'));

        $this->expectException(MissingAttributeException::class);
        $this->expectExceptionMessage('[author_id]');
        Book::withJoined('author:id,name')->findOrFail(1, ['id']);
    }

    public function testCheckingARelationRequiresItsForeignKey(): void
    {
        $book = Book::findOrFail(1, ['id']);

        $this->assertSame(['id' => 1], $book->getAttributes());
        try {
            isset($book->author);
            $this->fail('The missing foreign key was ignored.');
        } catch (MissingAttributeException $exception) {
            $this->assertStringContainsString('[author_id]', $exception->getMessage());
        }

        $this->assertFalse($book->relationLoaded('author'));
    }

    public function testCountAndLaterPagesUseTheOriginalQueryAndRunConstraintsOncePerPage(): void
    {
        $calls = 0;
        $query = Book::withJoined('author:id,name', function (BelongsTo $relation) use (&$calls): void {
            ++$calls;
            $relation->withTrashed();
        })->orderBy('id');

        DB::enableQueryLog();
        $first = (clone $query)->paginate(2, page: 1);
        $this->assertSame(5, $first->total());
        $this->assertCount(2, DB::getQueryLog());
        $this->assertSame('Jane', $first[0]->author->name);

        $second = $query->paginate(2, page: 2);
        $this->assertCount(5, DB::getQueryLog());
        $this->assertSame('Ben', $second[0]->author->name);
        $this->assertSame(2, $calls);
    }

    public function testReplacingOrRemovingAnEagerLoadDiscardsItsJoin(): void
    {
        $query = Book::withJoined('author:id,name')->whereKey(1);
        $this->assertFalse((clone $query)->without('author')->first()->relationLoaded('author'));
        $this->assertFalse((clone $query)->withOnly('editor')->first()->relationLoaded('author'));
        $this->assertFalse((clone $query)->setEagerLoads([])->first()->relationLoaded('author'));
        $this->assertSame(['id' => 1], (clone $query)->with('author:id')->first()->author->getAttributes());

        $book = $query->where(fn (Builder $nested) => $nested->with(['author' => fn ($relation) => $relation->where('name', 'Ben')]))->first();
        $this->assertFalse($book->author->exists);
    }

    public function testRelatedQueryHooksUseOrdinaryEagerLoadingWithoutRepeatingTheFactoryOrConstraint(): void
    {
        $calls = [];
        Book::resolveRelationUsing('writer', function (Book $book) use (&$calls): BelongsTo {
            $calls[] = 'factory';
            $relation = $book->author();
            $relation->beforeQuery(function () use (&$calls): void {
                $calls[] = 'query';
            });

            return $relation;
        });

        DB::enableQueryLog();
        $book = Book::withJoined('writer:id,name', function (BelongsTo $relation) use (&$calls): void {
            $calls[] = 'constraint';
            $relation->withTrashed();
        })->findOrFail(3);

        $this->assertSame('Ben', $book->writer->name);
        $this->assertSame(['factory', 'constraint', 'query'], $calls);
        $this->assertCount(2, DB::getQueryLog());
    }

    public function testInvalidColumnSelectionLeavesEarlierEagerLoadsIntact(): void
    {
        $query = Book::with('author:id');

        try {
            $query->withJoined(['author:id,name', 'editor:*']);
            $this->fail('A wildcard is not a valid joined column selection.');
        } catch (InvalidArgumentException) {
            $this->assertSame(['id' => 1], $query->findOrFail(1)->author->getAttributes());
        }
    }

    public function testJoinedLoadsRequireTheOwnerKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Book::withJoined('author:name')->get();
    }

    public function testJoinedLoadsRejectRelationsThatCanMultiplyParentRows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Author::withJoined('books:id,author_id')->get();
    }

    public function testJoinedLoadsRejectConstraintsThatLimitTheWholeSubquery(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Book::withJoined('author:id,name', fn ($relation) => $relation->limit(1))->get();
    }

    public function testJoinedLoadsRejectOrderingTheRelatedTable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Book::withJoined('author:id,name', fn ($relation) => $relation->orderBy('name'))->get();
    }
}

class Author extends Model
{
    use SoftDeletes;

    /**
     * Get the author's books.
     */
    public function books(): HasMany
    {
        return $this->hasMany(Book::class);
    }
}

class Book extends Model
{
    /**
     * Get the book's author.
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class)->withDefault(['name' => 'Guest']);
    }

    /**
     * Get the book's editor.
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(Author::class, 'editor_id');
    }
}
