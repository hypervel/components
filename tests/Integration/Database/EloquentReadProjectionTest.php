<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\EloquentReadProjectionTest;

use Hypervel\Database\Eloquent\Attributes\Scope;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Eloquent\MorphProjection;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\HasManyThrough;
use Hypervel\Database\Eloquent\Relations\HasOne;
use Hypervel\Database\Eloquent\Relations\HasOneThrough;
use Hypervel\Database\Eloquent\Relations\MorphMany;
use Hypervel\Database\Eloquent\Relations\MorphOne;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Eloquent\Relations\MorphToMany;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\MultipleRecordsFoundException;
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

        Schema::create('comments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('post_id');
        });
        Schema::create('labels', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
        });
        Schema::create('label_post', function (Blueprint $table) {
            $table->unsignedInteger('label_id');
            $table->unsignedInteger('post_id');
            $table->integer('weight');
        });
        Schema::create('activities', function (Blueprint $table) {
            $table->increments('id');
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
        });
        Schema::create('labelables', function (Blueprint $table) {
            $table->unsignedInteger('label_id');
            $table->string('labelable_id');
            $table->string('labelable_type');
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

    public function testAnExplicitSelectDoesNotProveModelSerializationCanBeReplaced(): void
    {
        $query = Post::query()->select('id', 'author_code')->whereKey(1);
        $projection = $query->project(['id', 'author_code']);
        $this->assertSame($query->get()->toArray(), $projection->get()->all());

        Post::retrieved(static fn (Post $post) => $post->makeHidden('author_code'));

        $this->assertSame([['id' => 1]], $query->get()->toArray());
        $this->assertSame([['id' => 1, 'author_code' => 'a']], $projection->get()->all());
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
            'wildcard' => [['*'], []],
            'qualified wildcard' => [['posts.*'], []],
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

    public function testCursorUsesTheDatabaseBoundaryWhenFormattingOrOmittingOrderedFields(): void
    {
        $query = Post::query()->orderBy('id')->project(['id' => static fn ($id) => "post-{$id}"], ['author' => ['name']]);
        $first = $query->cursorPaginate(2);
        $this->assertSame(['post-1', 'post-2'], array_column($first->items(), 'id'));
        $this->assertSame(2, $first->nextCursor()->parameter('id'));
        $second = $query->cursorPaginate(2, cursor: $first->nextCursor()->encode());
        $this->assertSame(['post-3', 'post-4'], array_column($second->items(), 'id'));
        $this->assertSame($first->items(), $query->cursorPaginate(2, cursor: $second->previousCursor())->items());

        $hiddenKey = Post::query()->project(['author_code']);
        $next = $hiddenKey->cursorPaginate(2)->nextCursor();
        $this->assertSame([['author_code' => 'b'], ['author_code' => null]], $hiddenKey->cursorPaginate(2, cursor: $next)->items());
    }

    public function testPaginationRespectsScopedOrderAliasesAndSimplePagesDoNotCount(): void
    {
        $query = Post::query()->select('id as ordinal', 'author_code')->orderByDesc('ordinal')
            ->project(['author_code']);
        $first = $query->cursorPaginate(2);
        $this->assertSame(4, $first->nextCursor()->parameter('ordinal'));
        $this->assertSame([['author_code' => 'b'], ['author_code' => 'a']], $query->cursorPaginate(2, cursor: $first->nextCursor())->items());

        DB::enableQueryLog();
        $simple = $query->simplePaginate(3, page: 2);
        $this->assertSame([['author_code' => 'a'], ['author_code' => 'a']], $simple->items());
        $this->assertFalse($simple->hasMorePages());
        $this->assertCount(1, DB::getQueryLog());
        $page = $query->paginate(static fn (int $total) => $total > 5 ? 3 : null, total: 5);
        $this->assertSame(5, $page->total());
        $this->assertSame((new Post)->getPerPage(), $page->perPage());
        $this->assertCount(2, DB::getQueryLog());
    }

    public function testCursorRejectsUnaddressableRawOrderExpressions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('named order columns');
        Post::query()->orderByRaw('id desc')->project(['id'])->cursorPaginate(1);
    }

    public function testChunkingAndLazyIterationUseFreshRelationsAndRawKeys(): void
    {
        $projection = Post::query()->project(['id' => static fn ($id) => "p{$id}"], ['author' => ['name']]);
        foreach (['chunk', 'chunkById', 'chunkByIdDesc'] as $method) {
            $pages = [];
            $result = $projection->{$method}(2, function ($rows, $page) use (&$pages) {
                $pages[] = $rows->all();

                return $page < 2;
            });
            $expected = $method === 'chunkByIdDesc' ? [['p5', 'p4'], ['p3', 'p2']] : [['p1', 'p2'], ['p3', 'p4']];
            $this->assertFalse($result);
            $this->assertSame($expected, array_map(fn ($rows) => array_column($rows, 'id'), $pages));
            $this->assertSame($method === 'chunkByIdDesc' ? ['name' => 'Ada'] : null, $pages[1][1]['author']);
        }
        $expected = $projection->get()->all();
        $this->assertSame($expected, $projection->lazy(2)->all());
        $this->assertSame($expected, $projection->lazyById(2)->all());
        $this->assertSame(array_reverse($expected), $projection->lazyByIdDesc(2)->all());
        $this->assertSame(['c', null, 'b', 'a', 'a'], Post::query()->project(['author_code'])->lazyByIdDesc(1)->pluck('author_code')->all());
    }

    public function testSingleResultTerminalsPreserveEloquentExceptions(): void
    {
        $this->assertSame(['id' => 1], Post::whereKey(1)->project(['id'])->sole());
        $this->assertSame(['id' => 1], Post::whereKey(1)->project(['id'])->firstOrFail());
        try {
            Post::whereKey(99)->project(['id'])->firstOrFail();
            $this->fail('Expected a missing model.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Post::class, $exception->getModel());
        }

        $this->expectException(MultipleRecordsFoundException::class);
        Post::query()->project(['id'])->sole();
    }

    public function testNamedScopesAndSqlComputedAttributesWorkBeforeProjecting(): void
    {
        $row = Author::query()->named('Ada')->withCount('posts')->project(['name', 'posts_count'])->firstOrFail();

        $this->assertSame(['name' => 'Ada', 'posts_count' => 2], $row);
    }

    public function testCustomRelationClassesFailBeforeAnyRowsAreRead(): void
    {
        DB::enableQueryLog();
        try {
            Author::query()->project(['name'], ['customPosts' => ['id']])->get();
            $this->fail('Expected an unsupported relation exception.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('customPosts', $exception->getMessage());
            $this->assertStringContainsString(CustomPosts::class, $exception->getMessage());
        }
        $this->assertCount(0, DB::getQueryLog());
    }

    public function testTypeSpecificFieldsRequireAPolymorphicTarget(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('morph-to relationship [author]');
        Post::query()->project(['id'], ['author' => new MorphProjection([Author::class => ['name']])])->get();
    }

    public function testNestedManyOneAndPerParentLimitsRespectScopesAndKeepOrder(): void
    {
        $query = Author::query()->where('code', '!=', 'b')->orderBy('code')
            ->with(['posts' => fn ($posts) => $posts->orderByDesc('id')->limit(1),
                'posts.author' => fn ($author) => $author->where('name', '!=', 'Cam')]);
        DB::enableQueryLog();
        $rows = $query->project(['name'], ['posts' => ['id', 'author' => ['name']], 'latestPost' => ['id']])->get();
        $this->assertSame([
            ['name' => 'Ada', 'posts' => [['id' => 2, 'author' => ['name' => 'Ada']]], 'latestPost' => ['id' => 2]],
            ['name' => 'Cam', 'posts' => [['id' => 5, 'author' => null]], 'latestPost' => ['id' => 5]],
        ], $rows->all());
        $this->assertCount(4, DB::getQueryLog());
    }

    public function testManyToManyKeepsEachParentsPivotAndItsConstraints(): void
    {
        DB::table('labels')->insert([['id' => 1, 'name' => 'x'], ['id' => 2, 'name' => 'y']]);
        DB::table('label_post')->insert([
            ['post_id' => 1, 'label_id' => 1, 'weight' => 3],
            ['post_id' => 2, 'label_id' => 1, 'weight' => 4],
            ['post_id' => 1, 'label_id' => 2, 'weight' => 2],
        ]);
        $query = Post::query()->where('id', '<=', 3)->orderBy('id')
            ->with('labels', fn ($labels) => $labels->wherePivot('weight', '>=', 3));
        $rows = $query->project(['id'], ['labels' => [
            'name', 'assignment' => ['weight' => static fn ($value) => "w{$value}"],
        ]])->get();
        $this->assertSame([
            ['id' => 1, 'labels' => [['name' => 'x', 'assignment' => ['weight' => 'w3']]]],
            ['id' => 2, 'labels' => [['name' => 'x', 'assignment' => ['weight' => 'w4']]]],
            ['id' => 3, 'labels' => []],
        ], $rows->all());
        $this->assertSame(['name' => 'x'], $query->project(['id'], ['labels' => ['name']])->first()['labels'][0]);
    }

    public function testProjectsThroughRelationshipsUsingTheIntermediateMatchingKey(): void
    {
        DB::table('comments')->insert([['id' => 1, 'post_id' => 1], ['id' => 2, 'post_id' => 2]]);
        $rows = Author::query()->orderBy('code')->project(['name'], ['comments' => ['id'], 'firstComment' => ['id']])->get();
        $this->assertSame([
            ['name' => 'Ada', 'comments' => [['id' => 1], ['id' => 2]], 'firstComment' => ['id' => 1]],
            ['name' => 'Cam', 'comments' => [], 'firstComment' => null],
        ], $rows->all());
    }

    public function testMorphToBatchesByTypeAndHonorsTypeConstraintsAndAllowedFields(): void
    {
        Relation::morphMap(['post' => Post::class, 'label' => Label::class]);
        DB::table('labels')->insert(['id' => 1, 'name' => 'php']);
        DB::table('activities')->insert([
            ['id' => 1, 'subject_type' => 'post', 'subject_id' => 1],
            ['id' => 2, 'subject_type' => 'label', 'subject_id' => 1],
            ['id' => 3, 'subject_type' => 'post', 'subject_id' => 2],
            ['id' => 4, 'subject_type' => null, 'subject_id' => null],
        ]);
        $query = Activity::query()->orderBy('id')->with('subject', fn (MorphTo $subject) => $subject
            ->constrain([Post::class => fn ($posts) => $posts->whereKey(1)]));
        DB::enableQueryLog();
        $rows = $query->project(['id'], ['subject' => new MorphProjection([
            Post::class => ['id', 'author' => ['name']],
            Label::class => ['name'],
        ])])->get()->all();
        $this->assertCount(4, DB::getQueryLog());
        $this->assertSame([
            ['id' => 1, 'subject' => ['id' => 1, 'author' => ['name' => 'Ada']]],
            ['id' => 2, 'subject' => ['name' => 'php']],
            ['id' => 3, 'subject' => null],
            ['id' => 4, 'subject' => null],
        ], $rows);
        $this->assertNull($query->project(['id'], ['subject' => new MorphProjection([Label::class => ['name']])])->first()['subject']);
        $this->assertSame(['id' => 1], $query->project(['id'], ['subject' => ['id']])->first()['subject']);
    }

    public function testEmptyMorphDiscriminatorMatchesHydratedReads(): void
    {
        DB::table('activities')->insert(['id' => 1, 'subject_id' => '1', 'subject_type' => '']);
        $query = Activity::query()->whereKey(1);

        $this->assertNull((clone $query)->with('subject')->firstOrFail()->subject);
        DB::enableQueryLog();
        $this->assertSame(['subject' => null], $query->project([], ['subject' => ['id']])->first());
        $this->assertCount(1, DB::getQueryLog());
    }

    public function testMorphOneManyAndPivotRelationsKeepTheTypePredicate(): void
    {
        Relation::morphMap(['post' => Post::class, 'label' => Label::class]);
        DB::table('labels')->insert([['id' => 1, 'name' => 'php'], ['id' => 2, 'name' => 'db']]);
        DB::table('activities')->insert([
            ['id' => 1, 'subject_type' => 'label', 'subject_id' => 1],
            ['id' => 2, 'subject_type' => 'post', 'subject_id' => 1],
        ]);
        DB::table('labelables')->insert([
            ['label_id' => 1, 'labelable_type' => 'label', 'labelable_id' => 1],
            ['label_id' => 2, 'labelable_type' => 'post', 'labelable_id' => 1],
        ]);
        $this->assertSame([
            'id' => 1, 'activity' => ['id' => 2], 'activities' => [['id' => 2]], 'topics' => [['name' => 'db']],
        ], Post::whereKey(1)->project(['id'], ['activity' => ['id'], 'activities' => ['id'], 'topics' => ['name']])->first());
        $this->assertSame([], Label::whereKey(1)->project(['id'], ['posts' => ['id']])->first()['posts']);
        $this->assertSame([['id' => 1]], Label::whereKey(2)->project(['id'], ['posts' => ['id']])->first()['posts']);
    }
}

class Post extends Model
{
    protected static function booted(): void
    {
        static::addGlobalScope('visible', fn (Builder $query) => $query->where($query->qualifyColumn('id'), '<', 6));
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class, 'author_code', 'code');
    }

    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(Label::class)->as('assignment')->withPivot('weight');
    }

    public function topics(): MorphToMany
    {
        return $this->morphToMany(Label::class, 'labelable');
    }

    public function activities(): MorphMany
    {
        return $this->morphMany(Activity::class, 'subject');
    }

    public function activity(): MorphOne
    {
        return $this->morphOne(Activity::class, 'subject');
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

    #[Scope]
    protected function named(Builder $query, string $name): void
    {
        $query->where('name', $name);
    }

    public function customPosts(): HasMany
    {
        return new CustomPosts(Post::query(), $this, 'posts.author_code', 'code');
    }

    public function latestPost(): HasOne
    {
        return $this->hasOne(Post::class, 'author_code', 'code')->latestOfMany();
    }

    public function comments(): HasManyThrough
    {
        return $this->hasManyThrough(Comment::class, Post::class, 'author_code', 'post_id', 'code', 'id')->orderBy('comments.id');
    }

    public function firstComment(): HasOneThrough
    {
        return $this->hasOneThrough(Comment::class, Post::class, 'author_code', 'post_id', 'code', 'id')->orderBy('comments.id');
    }
}

class Label extends Model
{
    public function posts(): MorphToMany
    {
        return $this->morphedByMany(Post::class, 'labelable');
    }
}

class Activity extends Model
{
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}

class Comment extends Model
{
}

class CustomPosts extends HasMany
{
    public function addEagerConstraints(array $models): void
    {
        parent::addEagerConstraints($models);
        $this->whereKey(1);
    }
}
