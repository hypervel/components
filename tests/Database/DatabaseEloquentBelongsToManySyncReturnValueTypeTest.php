<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseEloquentBelongsToManySyncReturnValueTypeTest;

use DateTimeImmutable;
use Hypervel\Database\Capsule\Manager as DB;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Eloquent\Attributes\Table;
use Hypervel\Database\Eloquent\Model as Eloquent;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Builder;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;

use function array_column;
use function date_default_timezone_get;
use function date_default_timezone_set;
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

    public function testSyncWithoutDetachingRetainsLooseKeyMatching(): void
    {
        $this->seedData();
        Article::create(['id' => '01', 'title' => 'Another numeric key']);
        $relation = User::firstOrFail()->articles();
        $relation->attach('01');

        $changes = $relation->syncWithoutDetaching(['1', '7b7306ae-5a02-46fa-a84c-9538f45c7dd4']);

        $this->assertSame(['7b7306ae-5a02-46fa-a84c-9538f45c7dd4'], $changes['attached']);
        $this->assertSame(2, $relation->count());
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

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSyncKeepsDistinctTimestampKeysWithinASecond(bool $custom): void
    {
        $relation = $this->snapshots();
        if ($custom) {
            $relation->using(NativeDatePivot::class);
        }

        $second = '2025-01-01 00:00:00';
        $fraction = $second . '.123456';
        $zero = $second . '.000000';
        $relation->attach([$fraction, $zero]);

        $changes = $relation->sync([$second => ['note' => 'updated'], $fraction]);

        $this->assertSame(['attached' => [], 'detached' => [], 'updated' => [$zero]], $changes);
        $this->assertSame('updated', $relation->newPivotQuery()->where('created_at', $zero)->value('note'));

        $relation->attach($second);
        $this->assertEqualsCanonicalizing([$zero, $fraction], $relation->sync([$second])['detached']);
        $this->assertSame([$second], $relation->newPivotQuery()->pluck('created_at')->all());
    }

    #[TestWith(['2025-01-01', '2025-01-01 00:00:00'])]
    #[TestWith(['2025-01-01 00:00:00+00', '2025-01-01 00:00:00'])]
    #[TestWith(['2025-01-01 00:00:00+02', '2024-12-31 22:00:00'])]
    public function testSyncKeepsPivotValuesWhenTheDatabaseFormatsTheTimestampKey(string $stored, string $requested): void
    {
        $relation = $this->snapshots();
        $relation->attach($stored, ['note' => 'keep']);

        $timezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $this->assertSame(['attached' => [], 'detached' => [], 'updated' => []], $relation->sync([$requested]));
        } finally {
            date_default_timezone_set($timezone);
        }

        $this->assertSame('keep', $relation->newPivotStatementForId($stored)->value('note'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSyncMatchesTimestampKeysUsingThePivotDateFormat(bool $customRelation): void
    {
        $relation = $this->snapshots($customRelation);
        if (! $customRelation) {
            $relation->using(DayFirstPivot::class);
        }

        $stored = '02/03/2025 04:05:06.000000';
        $relation->attach($stored, ['note' => 'March']);

        $changes = $relation->syncWithoutDetaching(['2025-02-03 04:05:06' => ['note' => 'February']]);

        $this->assertSame(['2025-02-03 04:05:06'], $changes['attached']);
        $this->assertSame('March', $relation->newPivotStatementForId($stored)->value('note'));

        $changes = $relation->syncWithoutDetaching(['2025-03-02 04:05:06' => ['note' => 'updated']]);

        $this->assertSame([$stored], $changes['updated']);
        $this->assertSame('updated', $relation->newPivotStatementForId($stored)->value('note'));
    }

    public function testSyncDoesNotMatchAStoredFractionRoundedByAnAccessor(): void
    {
        $relation = $this->snapshots()->using(RoundedDatePivot::class);
        $second = '2025-01-01 00:00:00';
        $fraction = $second . '.123456';
        $relation->attach($fraction);

        $this->assertSame([$second], $relation->syncWithoutDetaching([$second])['attached']);
        $this->assertEqualsCanonicalizing([$second, $fraction], $relation->newPivotQuery()->pluck('created_at')->all());
    }

    public function testSyncRejectsAmbiguousTimestampKeysBeforeDetaching(): void
    {
        $relation = $this->snapshots();
        $second = '2025-01-01 00:00:00';
        $stored = [$second . '.0', $second . '.000000'];
        $relation->attach($stored);

        try {
            $relation->sync([$second]);
            $this->fail('Expected an ambiguous pivot key to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($second, $exception->getMessage());
        }

        $this->assertEqualsCanonicalizing($stored, $relation->newPivotQuery()->pluck('created_at')->all());

        $relation->attach($second);
        $this->assertEqualsCanonicalizing($stored, $relation->sync([$second])['detached']);
    }

    /**
     * Create a relation with a timestamp as the related pivot key.
     */
    private function snapshots(bool $customRelation = false): BelongsToMany
    {
        $this->connection()->statement('create table user_snapshots (user_id integer, created_at text, updated_at text, note text)');

        $user = new User(['id' => 1]);

        return $customRelation
            ? new DayFirstRelation(Article::query(), $user, 'user_snapshots', 'user_id', 'created_at', 'id', 'id', 'snapshots')
            : $user->belongsToMany(Article::class, 'user_snapshots', 'user_id', 'created_at', relation: 'snapshots');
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

class Article extends Eloquent
{
    protected ?string $table = 'articles';

    protected string $keyType = 'string';

    public bool $incrementing = false;

    public bool $timestamps = false;

    protected array $fillable = ['id', 'title'];
}

class NativeDatePivot extends Pivot
{
    /**
     * Return a date without a string representation.
     */
    public function getCreatedAtAttribute(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value);
    }
}

#[Table(dateFormat: 'd/m/Y H:i:s.u')]
class DayFirstPivot extends Pivot
{
}

class RoundedDatePivot extends Pivot
{
    /**
     * Display the timestamp without fractional seconds.
     */
    public function getCreatedAtAttribute(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value)->startOfSecond();
    }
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

class DayFirstRelation extends DirectArticleKeyRelation
{
    /**
     * Read stored timestamps in day-first order.
     */
    public function newExistingPivot(array $attributes = []): Eloquent
    {
        return parent::newExistingPivot($attributes)->setDateFormat('d/m/Y H:i:s.u');
    }
}
