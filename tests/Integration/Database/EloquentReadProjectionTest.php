<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\EloquentReadProjectionTest;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use UnexpectedValueException;

class EloquentReadProjectionTest extends DatabaseTestCase
{
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('authors', function (Blueprint $table) {
            $table->string('code')->primary();
            $table->string('name');
        });
        Schema::create('posts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('author_code')->nullable();
        });

        DB::table('authors')->insert([
            ['code' => 'a', 'name' => 'Ada'],
            ['code' => 'b', 'name' => 'Bea'],
            ['code' => 'c', 'name' => 'Cam'],
        ]);
        DB::table('posts')->insert([
            ['id' => 1, 'author_code' => 'a'],
            ['id' => 2, 'author_code' => 'a'],
            ['id' => 3, 'author_code' => 'b'],
            ['id' => 4, 'author_code' => null],
            ['id' => 5, 'author_code' => 'c'],
            ['id' => 6, 'author_code' => 'a'],
        ]);
    }

    public function testProjectsScopedPagesWithoutHydratingOrExposingMatchingKeys(): void
    {
        $formatted = 0;
        Post::retrieved(fn () => $this->fail('Hydrated a post.'));
        Author::retrieved(fn () => $this->fail('Hydrated an author.'));
        $query = Post::query()->with('author', fn ($relation) => $relation->where('name', '!=', 'Cam'))
            ->orderBy('id')
            ->project(['id'], ['author' => ['name' => function (string $name) use (&$formatted) {
                ++$formatted;

                return strtoupper($name);
            }]]);

        DB::enableQueryLog();
        $page = $query->paginate(5);

        $this->assertCount(3, DB::getQueryLog());
        $this->assertSame(5, $page->total());
        $this->assertSame([
            ['id' => 1, 'author' => ['name' => 'ADA']],
            ['id' => 2, 'author' => ['name' => 'ADA']],
            ['id' => 3, 'author' => null],
            ['id' => 4, 'author' => null],
            ['id' => 5, 'author' => null],
        ], $page->toArray()['data']);
        $this->assertSame(1, $formatted);
        $this->assertSame($page->items()[0], $query->first());
        $this->assertSame($page->items(), $query->get()->toArray());
    }

    public function testEmptyResultsAndNullForeignKeysSkipTheRelatedQuery(): void
    {
        $empty = Post::whereKey(99)->project(['id'], ['author' => ['name']]);
        DB::enableQueryLog();
        $this->assertNull($empty->first());
        $this->assertSame([], $empty->paginate()->items());
        $this->assertSame(['id' => 4, 'author' => null], Post::whereKey(4)->project(['id'], ['author' => ['name']])->first());
        $this->assertCount(3, DB::getQueryLog());
    }

    public function testParentScopeCanConstrainTheProjectedRelation(): void
    {
        $query = Post::query()->withGlobalScope('author visibility', fn (Builder $builder) => $builder
            ->with('author', fn ($author) => $author->where('name', '!=', 'Ada')));

        $this->assertSame(['id' => 1, 'author' => null], $query->whereKey(1)->project(['id'], ['author' => ['name']])->first());
    }

    public function testFormatsNullableSelectedAliasesWithoutARelationship(): void
    {
        $projection = Post::whereKey(4)->select('author_code as code')->project([
            'code' => static fn (?string $code) => $code ?? 'anonymous',
        ]);

        $this->assertSame([['code' => 'anonymous']], $projection->get()->all());
    }

    #[DataProvider('invalidFields')]
    public function testRejectsAmbiguousFieldDeclarations(array $fields, array $relations): void
    {
        $this->expectException(InvalidArgumentException::class);
        Post::query()->project($fields, $relations);
    }

    public static function invalidFields(): array
    {
        return [
            'empty projection' => [[], []],
            'unnamed formatter' => [[static fn ($value) => $value], []],
            'field and relation share an output name' => [['author'], ['author' => ['name']]],
        ];
    }

    public function testExplicitSelectCannotSilentlyOmitAMatchingKey(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('author_code');
        Post::query()->select('id')->project(['id'], ['author' => ['name']])->get();
    }

    public function testRejectsModelCallbacksOnTheScopedParentQuery(): void
    {
        $query = Post::query()->withGlobalScope('model filter', fn (Builder $builder) => $builder
            ->afterQuery(fn ($posts) => $posts->take(1)));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('afterQuery');
        $query->project(['id'])->get();
    }

    public function testRejectsModelCallbacksOnTheRelatedQuery(): void
    {
        $query = Post::query()->with('author', fn ($author) => $author->afterQuery(fn ($authors) => $authors->take(1)));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('afterQuery');
        $query->project(['id'], ['author' => ['code']])->first();
    }

    public function testRejectsUnsupportedRelationshipTypes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Author::query()->project(['name'], ['posts' => ['id']])->get();
    }
}

class Post extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope('visible', fn (Builder $query) => $query->where('id', '<', 6));
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class, 'author_code', 'code');
    }
}

class Author extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope('visible', fn (Builder $query) => $query->where('code', '!=', 'b'));
    }

    public function posts(): HasMany
    {
        return $this->hasMany(Post::class, 'author_code', 'code');
    }
}
