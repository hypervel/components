<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseEloquentBelongsToManySyncReturnValueTypeTest;

use Hypervel\Database\Capsule\Manager as DB;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Eloquent\Model as Eloquent;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Builder;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

use function array_column;
use function gettype;

class DatabaseEloquentBelongsToManySyncReturnValueTypeTest extends TestCase
{
    /**
     * Set up the database schema.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $db = new DB;

        $db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $db->bootEloquent();
        $db->setAsGlobal();

        $this->createSchema();
    }

    /**
     * Setup the database schema.
     */
    public function createSchema()
    {
        $this->schema()->create('users', function ($table) {
            $table->increments('id');
            $table->string('email')->unique();
        });

        $this->schema()->create('articles', function ($table) {
            $table->string('id');
            $table->string('title');

            $table->primary('id');
        });

        $this->schema()->create('article_user', function ($table) {
            $table->string('article_id');
            $table->foreign('article_id')->references('id')->on('articles');
            $table->integer('user_id')->unsigned();
            $table->foreign('user_id')->references('id')->on('users');
            $table->boolean('visible')->default(false);
        });
    }

    /**
     * Tear down the database schema.
     */
    protected function tearDown(): void
    {
        $this->schema()->drop('users');
        $this->schema()->drop('articles');
        $this->schema()->drop('article_user');

        parent::tearDown();
    }

    /**
     * Helpers...
     */
    protected function seedData()
    {
        User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        Article::insert([
            ['id' => '7b7306ae-5a02-46fa-a84c-9538f45c7dd4', 'title' => 'uuid title'],
            ['id' => (string) (PHP_INT_MAX + 1), 'title' => 'Another title'],
            ['id' => '1', 'title' => 'Another title'],
        ]);
    }

    public function testSyncReturnValueType(): void
    {
        $this->seedData();

        $user = User::query()->first();
        $articleIDs = Article::all()->pluck('id')->toArray();

        $changes = $user->articles()->sync($articleIDs);

        collect($changes['attached'])->map(function ($id) {
            $this->assertSame(gettype($id), (new Article)->getKeyType());
        });

        $user->articles->each(function (Article $article) {
            $this->assertSame('0', (string) $article->pivot->visible);
        });
    }

    public function testSyncSelectsOnlyKeysForOrdinaryPivots(): void
    {
        $this->seedData();
        $relation = User::firstOrFail()->articles();
        $relation->attach('1');

        $connection = DB::connection();
        $connection->enableQueryLog();

        $this->assertSame(['attached' => [], 'detached' => [], 'updated' => []], $relation->sync(['1']));
        $this->assertSame(['select "article_id" from "article_user" where "article_user"."user_id" = ?'], array_column($connection->getQueryLog(), 'query'));
    }

    #[TestWith([CustomArticleRelation::class, '*'])]
    #[TestWith([DirectArticleKeyRelation::class, '"article_id"'])]
    public function testCustomRelationCanOptIntoDirectKeyReads(string $class, string $columns): void
    {
        $this->seedData();
        $relation = new $class(Article::query(), User::firstOrFail(), 'article_user', 'user_id', 'article_id', 'id', 'id', 'articles');
        $relation->attach('1');
        $connection = DB::connection();
        $connection->enableQueryLog();

        $relation->sync(['1']);
        $this->assertSame(['select ' . $columns . ' from "article_user" where "article_user"."user_id" = ?'], array_column($connection->getQueryLog(), 'query'));
    }

    public function testNumericTextKeysAreAttachedSeparately(): void
    {
        $this->seedData();
        Article::create(['id' => '01', 'title' => 'Another numeric key']);
        $relation = User::firstOrFail()->articles();
        $attached = fn (): array => DB::table('article_user')->orderBy('article_id')->pluck('article_id')->all();
        $relation->attach('01');

        $this->assertSame(['attached' => ['1'], 'detached' => [], 'updated' => []], $relation->syncWithoutDetaching(['1']));
        $this->assertSame(['01', '1'], $attached());

        $relation->detach('1');

        $this->assertSame(['attached' => ['1'], 'detached' => ['01'], 'updated' => []], $relation->sync(['1']));
        $this->assertSame(['1'], $attached());

        $this->assertSame(['attached' => ['01'], 'detached' => []], $relation->toggle(['01']));
    }

    public function testSyncCombinesNumericStringsThatNameTheSameIntegerKey(): void
    {
        $this->seedData();
        $relation = Article::findOrFail('1')->belongsToMany(User::class, 'article_user', 'article_id', 'user_id');

        $relation->sync([1, '01']);

        $this->assertSame([1], DB::table('article_user')->pluck('user_id')->all());
    }

    #[TestWith([User::class])]
    #[TestWith([UserKeyedByEmail::class])]
    public function testNumericStringsMatchAttachedIntegerKeys(string $related): void
    {
        $this->seedData();
        $relation = Article::findOrFail('1')->belongsToMany($related, 'article_user', 'article_id', 'user_id', 'id', 'id');
        $attached = fn (): array => DB::table('article_user')->pluck('visible', 'user_id')->all();
        $relation->attach(1, ['visible' => true]);

        foreach (['01', '1.0', '1e0'] as $id) {
            $this->assertSame(['attached' => [], 'detached' => [], 'updated' => []], $relation->sync([$id]));
            $this->assertSame(['attached' => [], 'detached' => [], 'updated' => []], $relation->syncWithoutDetaching([$id]));
            $this->assertEquals([1 => true], $attached());
        }

        $this->assertSame(['attached' => [], 'detached' => [1]], $relation->toggle(['01']));
        $this->assertSame([], $attached());
    }

    public function testChangesKeepTheValuesOfAnotherRelatedKey(): void
    {
        $this->seedData();
        User::where('id', 1)->update(['email' => '0012']);
        User::create(['id' => 2, 'email' => 'east']);
        $relation = Article::findOrFail('1')->belongsToMany(User::class, 'user_codes', 'article_id', 'user_code', 'id', 'email');
        $this->schema()->create('user_codes', static function (Blueprint $table): void {
            $table->string('article_id');
            $table->string('user_code');
        });

        $this->assertSame(['0012', 'east'], $relation->sync(['0012', 'east'])['attached']);
        $this->assertSame(['0012', 'east'], $relation->toggle(['0012', 'east'])['detached']);
    }

    public function testFloatKeysKeepTheirFractions(): void
    {
        $this->seedData();
        $this->schema()->create('article_ratings', static function (Blueprint $table): void {
            $table->string('article_id');
            $table->float('rating');
        });
        $relation = Article::findOrFail('1')->belongsToMany(Rating::class, 'article_ratings', 'article_id', 'rating');

        $this->assertSame(['1.5'], $relation->sync([new Rating(['id' => 1.5])])['attached']);
        $this->assertSame(['attached' => [], 'detached' => [], 'updated' => []], $relation->syncWithoutDetaching(['1.5']));
        $this->assertSame([1.5], DB::table('article_ratings')->pluck('rating')->all());
        $this->assertSame(['attached' => [], 'detached' => ['1.5']], $relation->toggle(['1.5']));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSyncUsesTheKeyAccessorOfACustomPivot(bool $modelProvidesPivot): void
    {
        $this->seedData();
        $user = User::firstOrFail();
        $user->articles()->attach('1', ['visible' => true]);
        $relation = $modelProvidesPivot
            ? $user->belongsToMany(ArticleWithCustomPivot::class, 'article_user', 'user_id', 'article_id', relation: 'articles')
            : $user->articles()->using(VisibleArticlePivot::class);

        $this->assertSame(['attached' => [], 'detached' => [], 'updated' => []], $relation->sync(['1-visible']));
    }

    #[TestWith(['created_at'])]
    #[TestWith(['registered_at'])]
    public function testSyncMatchesTimestampPivotKeysAfterDateCasting(string $column): void
    {
        $this->schema()->create('user_snapshots', static function (Blueprint $table) use ($column): void {
            $table->integer('user_id');
            $table->dateTime($column, 6);
        });

        $user = new User(['id' => 1]);
        $relation = $user->belongsToMany(Article::class, 'user_snapshots', 'user_id', $column, relation: 'snapshots');
        $relation->attach('2025-01-01 00:00:00.000000');

        if ($column !== 'created_at') {
            $relation->withTimestamps($column, false);
        }

        $this->assertSame(['attached' => [], 'detached' => [], 'updated' => []], $relation->sync(['2025-01-01 00:00:00']));
    }

    public function testSyncWithPivotDefaultsReturnValueType(): void
    {
        $this->seedData();

        $user = User::query()->first();
        $articleIDs = Article::all()->pluck('id')->toArray();

        $changes = $user->articles()->syncWithPivotValues($articleIDs, ['visible' => true]);

        collect($changes['attached'])->each(function ($id) {
            $this->assertSame(gettype($id), (new Article)->getKeyType());
        });

        $user->articles->each(function (Article $article) {
            $this->assertSame('1', (string) $article->pivot->visible);
        });
    }

    /**
     * Get a database connection instance.
     */
    protected function connection(): ConnectionInterface
    {
        return Eloquent::getConnectionResolver()->connection();
    }

    /**
     * Get a schema builder instance.
     */
    protected function schema(): Builder
    {
        return $this->connection()->getSchemaBuilder();
    }
}

class User extends Eloquent
{
    protected ?string $table = 'users';

    protected array $fillable = ['id', 'email'];

    public bool $timestamps = false;

    public function articles()
    {
        return $this->belongsToMany(Article::class, 'article_user', 'user_id', 'article_id')->withPivot('visible');
    }
}

class UserKeyedByEmail extends User
{
    protected ?string $primaryKey = 'email';

    protected string $keyType = 'string';

    public bool $incrementing = false;
}

class Article extends Eloquent
{
    protected ?string $table = 'articles';

    protected string $keyType = 'string';

    public bool $incrementing = false;

    public bool $timestamps = false;

    protected array $fillable = ['id', 'title'];
}

class Rating extends Eloquent
{
    public bool $incrementing = false;

    protected string $keyType = 'string';

    protected array $casts = ['id' => 'float'];

    protected array $guarded = [];
}

class VisibleArticlePivot extends Pivot
{
    /**
     * Qualify the article identifier by its visibility.
     */
    public function getArticleIdAttribute(string $value): string
    {
        return $value . ($this->getAttribute('visible') ? '-visible' : '-hidden');
    }
}

class ArticleWithCustomPivot extends Article
{
    /**
     * Create the article's pivot even when the relation does not specify a pivot class.
     */
    public function newPivot(Eloquent $parent, array $attributes, string $table, bool $exists, ?string $using = null): Eloquent
    {
        return parent::newPivot($parent, $attributes, $table, $exists, $using ?? VisibleArticlePivot::class);
    }
}

class CustomArticleRelation extends BelongsToMany
{
}

class DirectArticleKeyRelation extends CustomArticleRelation
{
    /**
     * Read the unmodified pivot key directly.
     */
    protected function canReadPivotKeysDirectly(): bool
    {
        return true;
    }
}
