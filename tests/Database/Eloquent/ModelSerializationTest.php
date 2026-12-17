<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\ModelSerializationTest;

use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Hypervel\Database\Capsule\Manager;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Casts\AsStringable;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SerializationPass;
use Hypervel\Database\Query\Grammars\SQLiteGrammar;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\DateFactory;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Stringable;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use WeakReference;

use function date_default_timezone_get;
use function date_default_timezone_set;
use function str_replace;
use function strtolower;
use function ucfirst;

class ModelSerializationTest extends TestCase
{
    use InteractsWithInMemoryConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useInMemoryConnection();
    }

    #[DataProvider('storedDates')]
    public function testStoredDatesSerializeLikeParsedDates(string $value): void
    {
        $this->assertDatesSerializeLikeParsedDates($value);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function storedDates(): array
    {
        return [
            'timestamp' => ['2026-01-02 03:04:05'],
            'leap day' => ['2024-02-29 23:59:59'],
            'day missing from the month' => ['2026-02-30 00:00:00'],
            'fractional seconds' => ['2026-01-02 03:04:05.123456'],
            'date only' => ['2026-01-02'],
            'year below 1000' => ['0999-01-02 03:04:05'],
        ];
    }

    public function testStoredDatesSerializeToUtcIsoStrings(): void
    {
        $post = (new Post)->setRawAttributes(['created_at' => '2026-01-02 03:04:05', 'published_at' => '2026-01-02 03:04:05']);

        $this->assertSame([
            'created_at' => '2026-01-02T03:04:05.000000Z',
            'published_at' => '2026-01-02T03:04:05.000000Z',
        ], $post->toArray());
    }

    public function testStoredDatesFollowTheDefaultTimezone(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');

        try {
            $this->assertSame(
                '2026-01-01T18:04:05.000000Z',
                (new Post)->setRawAttributes(['created_at' => '2026-01-02 03:04:05'])->toArray()['created_at'],
            );
            $this->assertDatesSerializeLikeParsedDates('2026-01-02 03:04:05');
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    #[DataProvider('storedDates')]
    #[DataProvider('storedDatesAtClockChanges')]
    public function testStoredDatesOutsideUtcSerializeLikeParsedDates(string $value): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('America/New_York');

        try {
            $this->assertDatesSerializeLikeParsedDates($value);
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function storedDatesAtClockChanges(): array
    {
        return [
            'skipped hour' => ['2026-03-08 02:30:00'],
            'repeated hour' => ['2026-11-01 01:30:00'],
        ];
    }

    #[TestWith(['UTC'])]
    #[TestWith(['Asia/Tokyo'])]
    public function testStoredDatesConsultATestClockLikeParsedDates(string $zone): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set($zone);
        $now = CarbonImmutable::parse('2030-05-05 12:00:00', 'Asia/Tokyo');
        $calls = 0;
        Date::setTestNow(function () use ($now, &$calls) {
            ++$calls;

            return $now;
        });

        try {
            $attributes = ['created_at' => '2026-01-02 03:04:05', 'published_at' => '2026-01-02 03:04:05'];

            $expected = (new ParsedDatesPost)->setRawAttributes($attributes)->toArray();
            $expectedCalls = $calls;
            $calls = 0;

            $this->assertSame($expected, (new Post)->setRawAttributes($attributes)->toArray());
            $this->assertSame($expectedCalls, $calls);
        } finally {
            Date::setTestNow();
            date_default_timezone_set($timezone);
        }
    }

    #[TestWith(['UTC'])]
    #[TestWith(['Asia/Tokyo'])]
    public function testStoredDatesFollowACustomDateClass(string $zone): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set($zone);
        DateFactory::useClass(LabelledDate::class);

        $attributes = ['created_at' => '2026-01-02 03:04:05', 'published_at' => '2026-01-02 03:04:05'];

        try {
            $this->assertSame(
                ['created_at' => 'labelled', 'published_at' => 'labelled'],
                (new Post)->setRawAttributes($attributes)->toArray(),
            );
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    #[TestWith(['UTC', '2000-04-20T05:00:00.000000Z'])]
    #[TestWith(['Asia/Tokyo', '2000-04-19T20:00:00.000000Z'])]
    public function testStoredDatesFollowAReplacedDateFactory(string $zone, string $expected): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set($zone);
        Date::swap(new class extends DateFactory {
            public function createFromFormat(mixed ...$arguments): CarbonImmutable
            {
                return CarbonImmutable::parse('2000-04-20 05:00:00');
            }
        });

        try {
            $this->assertSame(
                ['created_at' => $expected],
                (new Post)->setRawAttributes(['created_at' => '2026-01-02 03:04:05'])->toArray(),
            );
        } finally {
            Date::clearResolvedInstance('date');
            date_default_timezone_set($timezone);
        }
    }

    #[DataProvider('dayFirstModels')]
    public function testStoredDatesFollowTheModelDateFormat(string $model, string $zone, string $expected): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set($zone);
        $post = (new $model)->setRawAttributes(['created_at' => '2026-02-01 00:00:00', 'published_at' => '2026-02-01 00:00:00']);

        try {
            $this->assertSame(['created_at' => $expected, 'published_at' => $expected], $post->toArray());
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    /**
     * @return array<string, array{class-string<Model>, string, string}>
     */
    public static function dayFirstModels(): array
    {
        return [
            'date format property' => [DayFirstPost::class, 'UTC', '2026-01-02T00:00:00.000000Z'],
            'connection date format' => [ConnectionDayFirstPost::class, 'UTC', '2026-01-02T00:00:00.000000Z'],
            'date format property outside UTC' => [DayFirstPost::class, 'Asia/Tokyo', '2026-01-01T15:00:00.000000Z'],
            'connection date format outside UTC' => [ConnectionDayFirstPost::class, 'Asia/Tokyo', '2026-01-01T15:00:00.000000Z'],
        ];
    }

    public function testStoredDatesFollowTheConnectionGrammarDateFormat(): void
    {
        $connection = Model::resolveConnection();
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar {
            public function getDateFormat(): string
            {
                return 'Y-d-m H:i:s';
            }
        });

        $post = (new Post)->setRawAttributes(['created_at' => '2026-02-01 00:00:00', 'published_at' => '2026-02-01 00:00:00']);

        $this->assertSame([
            'created_at' => '2026-01-02T00:00:00.000000Z',
            'published_at' => '2026-01-02T00:00:00.000000Z',
        ], $post->toArray());
    }

    public function testStoredDatesFollowAGrammarOfAConnectionThatIsNotOpenYet(): void
    {
        Connection::resolverFor('sqlite', fn (mixed ...$arguments) => new class(...$arguments) extends SQLiteConnection {
            protected function getDefaultQueryGrammar(): SQLiteGrammar
            {
                return new class($this) extends SQLiteGrammar {
                    public function getDateFormat(): string
                    {
                        return 'Y-d-m H:i:s';
                    }
                };
            }
        });

        $database = new Manager;
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $database->bootEloquent();

        $post = (new Post)->setRawAttributes(['created_at' => '2026-02-01 00:00:00']);
        $beforeTheConnectionOpened = $post->toArray();
        $database->getConnection();

        $this->assertSame(['created_at' => '2026-01-02T00:00:00.000000Z'], $beforeTheConnectionOpened);
        $this->assertSame(['created_at' => '2026-01-02T00:00:00.000000Z'], $post->toArray());
    }

    #[TestWith(['UTC', '2026-02-01T00:00:00.000000Z'])]
    #[TestWith(['Asia/Tokyo', '2026-01-31T15:00:00.000000Z'])]
    public function testDatesInOtherStoredFormsSerializeWithoutAConnection(string $zone, string $expected): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set($zone);
        Model::unsetConnectionResolver();

        try {
            $this->assertSame(
                ['created_at' => $expected],
                (new Post)->setRawAttributes(['created_at' => '2026-02-01'])->toArray(),
            );
            $this->assertSame(
                ['published_at' => '2023-11-14T22:13:20.000000Z'],
                (new Post)->setRawAttributes(['published_at' => '1700000000'])->toArray(),
            );
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function testDateCastsDeclaredInAnotherCaseKeepTheirDateInstances(): void
    {
        $post = (new UppercaseCastPost)->setRawAttributes(['published_at' => '2026-01-02 03:04:05']);

        $this->assertInstanceOf(CarbonInterface::class, $post->toArray()['published_at']);
        $this->assertInstanceOf(CarbonInterface::class, $post->toArray()['published_at']);
    }

    public function testScalarCastsSerializeLikeCastAttributes(): void
    {
        $attributes = [
            'views' => '15', 'votes' => '3', 'featured' => '0', 'pinned' => 1, 'code' => 42,
            'missing_views' => null, 'missing_featured' => null, 'missing_code' => null,
        ];
        $expected = [
            'views' => 15, 'votes' => 3, 'featured' => false, 'pinned' => true, 'code' => '42',
            'missing_views' => null, 'missing_featured' => null, 'missing_code' => null,
        ];

        $this->assertSame($expected, (new CastAttributePost)->setRawAttributes($attributes)->toArray());

        $this->assertSame($expected, (new Post)->setRawAttributes($attributes)->toArray());
    }

    public function testSerializationUsesOverriddenConversions(): void
    {
        $post = (new CustomConversionPost)->setRawAttributes([
            'views' => '15', 'created_at' => '2026-01-02 03:04:05', 'published_at' => '2026-01-02 03:04:05',
        ]);

        $this->assertSame(
            ['views' => 'cast views', 'created_at' => 'custom date', 'published_at' => 'custom date'],
            $post->toArray(),
        );
    }

    public function testNumericColumnNamesSerializeAsAList(): void
    {
        $this->assertSame(['answer'], (new Post)->setRawAttributes([42 => 'answer'])->toArray());
    }

    public function testRelationsLoadedWhileSerializingAttributesAreIncluded(): void
    {
        $post = (new LazyAuthorPost)->setRawAttributes(['id' => 1]);

        $this->assertSame(['id' => 1, 'author_name' => 'Taylor', 'author' => ['name' => 'Taylor']], $post->toArray());
    }

    public function testARelationLoadedWhileSerializingAttributesIsGuardedAgainstRecursion(): void
    {
        $post = (new LazyAuthorPost)->setRawAttributes(['id' => 1]);
        $post->lazyAuthor = (new Post)->setRawAttributes(['name' => 'Taylor'])->setRelation('posts', new Collection([$post]));

        $this->assertSame([
            'id' => 1,
            'author_name' => 'Taylor',
            'author' => ['name' => 'Taylor', 'posts' => [['id' => 1, 'author_name' => 'Taylor']]],
        ], $post->toArray());
    }

    public function testAModelWithLoadedRelationsIsGuardedWhileItsAttributesAreSerialized(): void
    {
        $author = (new Post)->setRawAttributes(['name' => 'Taylor']);
        $post = (new SummarizingPost)->setRawAttributes(['id' => 1])->setRelation('author', $author);
        $author->setRelation('posts', new Collection([$post]));

        // The accessor converts the author, whose posts lead back to the post, which appears there by its attributes alone.
        $summary = ['name' => 'Taylor', 'posts' => [['id' => 1, 'author_summary' => ['name' => 'Taylor']]]];

        $this->assertSame(['id' => 1, 'author_summary' => $summary, 'author' => $summary], $post->toArray());
    }

    public function testStoredAttributesAreReadThroughAccessorsCastsAndDates(): void
    {
        $post = (new Post)->setRawAttributes([
            'id' => '7', 'title' => 'first', 'slug' => 'First Post', 'body' => 'text', 'views' => '15',
            'featured' => '1', 'missing_views' => null, 'created_at' => '2026-01-02 03:04:05',
        ]);

        // The second pass reads through the choices remembered by the first.
        foreach ([1, 2] as $pass) {
            $this->assertSame(7, $post->id);
            $this->assertSame(7, $post->getKey());
            $this->assertSame('First', $post->title);
            $this->assertSame('first-post', $post->slug);
            $this->assertSame('text', $post->body);
            $this->assertSame(15, $post->views);
            $this->assertTrue($post->featured);
            $this->assertNull($post->missing_views);
            $this->assertInstanceOf(CarbonInterface::class, $post->created_at);
        }
    }

    public function testAttributeReadsFollowCastsAddedLater(): void
    {
        $post = (new Post)->setRawAttributes(['flag' => '1']);

        $this->assertSame('1', $post->flag);
        $this->assertSame('1', $post->flag);

        $post->mergeCasts(['flag' => 'bool']);
        $this->assertTrue($post->flag);
        $this->assertTrue($post->flag);

        $post->mergeCasts(['flag' => AsStringable::class]);
        $this->assertInstanceOf(Stringable::class, $post->flag);
    }

    public function testAttributeReadsUseOverriddenValueMethods(): void
    {
        $post = (new CustomValuePost)->setRawAttributes(['body' => 'text']);

        $this->assertSame('custom text', $post->body);
        $this->assertSame('custom text', $post->body);
    }

    public function testModelsInACollectionSerializeLikeModelsOnTheirOwn(): void
    {
        $this->useDayFirstConnection();

        $attributes = ['created_at' => '2026-02-01 00:00:00', 'published_at' => '2026-02-01 00:00:00'];
        $posts = new Collection([
            (new Post)->setConnection('default')->setRawAttributes($attributes),
            (new Post)->setConnection('day_first')->setRawAttributes($attributes),
            (new Post)->setConnection('default')->setRawAttributes($attributes),
            (new Post)->setConnection('day_first')->setRawAttributes($attributes),
            (new Post)->setRawAttributes($attributes),
            (new DayFirstPost)->setConnection('default')->setRawAttributes($attributes),
            (new ConnectionDayFirstPost)->setConnection('default')->setRawAttributes($attributes),
            (new ParsedDatesPost)->setConnection('default')->setRawAttributes($attributes),
        ]);
        $alone = $posts->map(fn (Model $post) => $post->toArray())->all();

        $this->assertSame('2026-02-01T00:00:00.000000Z', $alone[0]['created_at']);
        $this->assertSame('2026-01-02T00:00:00.000000Z', $alone[1]['created_at']);
        $this->assertSame($alone, $posts->toArray());
        $this->assertSame($alone, $posts->jsonSerialize());
    }

    public function testModelsWithoutAConnectionNameFollowTheDefaultConnectionWithinAPass(): void
    {
        $manager = $this->useDayFirstConnection();
        $posts = new Collection([
            (new Post)->setRawAttributes(['created_at' => '2026-02-01 00:00:00']),
            (new Post)->setRawAttributes(['created_at' => '2026-02-01 00:00:00']),
        ]);

        // A resource collection runs application code inside its pass, where the default connection can change.
        [$default, $dayFirst] = SerializationPass::run(fn () => [
            $posts->toArray(),
            $manager->usingConnection('day_first', fn () => $posts->toArray()),
        ]);

        $this->assertSame('2026-02-01T00:00:00.000000Z', $default[1]['created_at']);
        $this->assertSame('2026-01-02T00:00:00.000000Z', $dayFirst[1]['created_at']);
    }

    public function testEachCollectionConversionReadsTheDateSettingsAgain(): void
    {
        $posts = new Collection([
            (new Post)->setConnection('default')->setRawAttributes(['created_at' => '2026-02-01 03:04:05']),
            (new Post)->setConnection('default')->setRawAttributes(['created_at' => '2026-02-01 03:04:05']),
        ]);

        $this->assertSame('2026-02-01T03:04:05.000000Z', $posts->toArray()[1]['created_at']);

        $timezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');

        try {
            $this->assertSame('2026-01-31T18:04:05.000000Z', $posts->toArray()[1]['created_at']);
        } finally {
            date_default_timezone_set($timezone);
        }

        $connection = Model::resolveConnection('default');
        $connection->setQueryGrammar(new DayFirstGrammar($connection));

        $this->assertSame('2026-01-02T03:04:05.000000Z', $posts->toArray()[1]['created_at']);
    }

    public function testAPassIsReleasedWhenItsConversionFails(): void
    {
        $pass = null;
        $exception = new RuntimeException('Cannot serialize.');
        $post = new ObservedPost;
        $post->whenSerialized = function () use (&$pass): void {
            $pass = WeakReference::create(SerializationPass::current());
        };
        $failing = new ObservedPost;
        $failing->whenSerialized = fn () => throw $exception;

        try {
            (new Collection([$post, $failing]))->toArray();
            $this->fail('The conversion did not fail.');
        } catch (RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }

        $this->assertInstanceOf(WeakReference::class, $pass);
        $this->assertNull($pass->get());
    }

    public function testChildCollectionsJoinTheRunningPass(): void
    {
        $passes = [];
        $post = function () use (&$passes): ObservedPost {
            $post = new ObservedPost;
            $post->whenSerialized = function () use (&$passes): void {
                $passes[] = SerializationPass::current();
            };

            return $post;
        };

        (new Collection([
            $post()->setRelation('comments', new Collection([$post(), $post()])),
            $post()->setRelation('comments', new Collection([$post(), $post()])),
        ]))->toArray();

        $this->assertCount(6, $passes);
        $this->assertInstanceOf(SerializationPass::class, $passes[0]);

        foreach ($passes as $pass) {
            $this->assertSame($passes[0], $pass);
        }
    }

    public function testASharedRelatedModelIsConvertedOncePerCollection(): void
    {
        $conversions = 0;
        $author = (new ObservedPost)->setRawAttributes(['name' => 'Taylor']);
        $author->whenSerialized = function () use (&$conversions): void {
            ++$conversions;
        };
        $posts = new Collection([
            (new Post)->setRawAttributes(['id' => 1])->setRelation('author', $author),
            (new Post)->setRawAttributes(['id' => 2])->setRelation('author', $author),
            (new Post)->setRawAttributes(['id' => 3])->setRelation('author', $author),
        ]);
        $expected = [
            ['id' => 1, 'author' => ['name' => 'Taylor']],
            ['id' => 2, 'author' => ['name' => 'Taylor']],
            ['id' => 3, 'author' => ['name' => 'Taylor']],
        ];

        $this->assertSame($expected, $posts->toArray());
        $this->assertSame(1, $conversions);

        $this->assertSame($expected, $posts->jsonSerialize());
        $this->assertSame(2, $conversions);
    }

    public function testRelatedModelsWithLoadedRelationsSerializeLikeModelsOnTheirOwn(): void
    {
        $author = (new Post)->setRawAttributes(['id' => 9]);
        $first = (new Post)->setRawAttributes(['id' => 1])->setRelation('author', $author);
        $second = (new Post)->setRawAttributes(['id' => 2])->setRelation('author', $author);
        $author->setRelation('posts', new Collection([$first, $second]));

        // The author's array differs under each post: the post being converted appears in it by its attributes alone.
        $alone = [$first->toArray(), $second->toArray()];

        $this->assertNotSame($alone[0]['author'], $alone[1]['author']);
        $this->assertSame($alone, (new Collection([$first, $second]))->toArray());
    }

    /**
     * Use a default connection with the standard date format and a "day_first" connection with another.
     */
    protected function useDayFirstConnection(): DatabaseManager
    {
        $database = new Manager;
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'day_first');
        $database->bootEloquent();
        $connection = $database->getConnection('day_first');
        $connection->setQueryGrammar(new DayFirstGrammar($connection));

        return $database->getDatabaseManager();
    }

    /**
     * Assert that a stored date serializes as it does through a parsed date instance.
     */
    protected function assertDatesSerializeLikeParsedDates(string $value): void
    {
        $attributes = ['created_at' => $value, 'updated_at' => $value, 'published_at' => $value, 'reviewed_at' => $value];

        $expected = (new ParsedDatesPost)->setRawAttributes($attributes)->toArray();

        $this->assertSame($expected, (new Post)->setRawAttributes($attributes)->toArray());
        $this->assertSame($expected, (new GeneralPost)->setRawAttributes($attributes)->toArray());
        $this->assertSame([$expected, $expected], (new Collection([
            (new Post)->setRawAttributes($attributes),
            (new Post)->setRawAttributes($attributes),
        ]))->toArray());
    }
}

class Post extends Model
{
    protected array $casts = [
        'published_at' => 'datetime',
        'reviewed_at' => 'immutable_datetime',
        'views' => 'int',
        'votes' => 'integer',
        'featured' => 'bool',
        'pinned' => 'boolean',
        'code' => 'string',
        'missing_views' => 'int',
        'missing_featured' => 'bool',
        'missing_code' => 'string',
    ];

    /**
     * Get the title with its first letter capitalized.
     */
    public function getTitleAttribute(string $value): string
    {
        return ucfirst($value);
    }

    /**
     * Get the slug in its URL form.
     */
    protected function slug(): Attribute
    {
        return Attribute::make(get: fn (string $value) => str_replace(' ', '-', strtolower($value)));
    }
}

class ParsedDatesPost extends Post
{
    /**
     * Prepare a date for array / JSON serialization.
     */
    protected function serializeDate(DateTimeInterface $date): string
    {
        return parent::serializeDate($date);
    }
}

class GeneralPost extends Post
{
    /**
     * Get an attribute array of all arrayable values.
     */
    protected function getArrayableItems(array $values): array
    {
        return parent::getArrayableItems($values);
    }
}

class CastAttributePost extends Post
{
    /**
     * Cast an attribute to a native PHP type.
     */
    protected function castAttribute(string $key, mixed $value): mixed
    {
        return parent::castAttribute($key, $value);
    }
}

class CustomConversionPost extends Model
{
    protected array $casts = [
        'published_at' => 'datetime',
        'views' => 'int',
    ];

    /**
     * Cast an attribute to a native PHP type.
     */
    protected function castAttribute(string $key, mixed $value): mixed
    {
        return $key === 'views' ? 'cast views' : parent::castAttribute($key, $value);
    }

    /**
     * Prepare a date for array / JSON serialization.
     */
    protected function serializeDate(DateTimeInterface $date): string
    {
        return 'custom date';
    }
}

class CustomValuePost extends Model
{
    /**
     * Get a plain attribute.
     */
    public function getAttributeValue(string $key): mixed
    {
        return 'custom ' . parent::getAttributeValue($key);
    }
}

class DayFirstPost extends Model
{
    protected ?string $dateFormat = 'Y-d-m H:i:s';

    protected array $casts = [
        'published_at' => 'datetime',
    ];
}

class ConnectionDayFirstPost extends Model
{
    protected array $casts = [
        'published_at' => 'datetime',
    ];

    /**
     * Get the format for the connection's dates.
     */
    public function getConnectionDateFormat(): string
    {
        return 'Y-d-m H:i:s';
    }
}

class UppercaseCastPost extends Model
{
    protected array $casts = [
        'published_at' => 'IMMUTABLE_DATETIME',
    ];
}

class LazyAuthorPost extends Model
{
    public ?Model $lazyAuthor = null;

    protected array $appends = ['author_name'];

    /**
     * Get the author's name, loading the author when needed.
     */
    public function getAuthorNameAttribute(): string
    {
        if (! $this->relationLoaded('author')) {
            $this->setRelation('author', $this->lazyAuthor ?? (new Post)->setRawAttributes(['name' => 'Taylor']));
        }

        return $this->author->name;
    }
}

class SummarizingPost extends Model
{
    protected array $appends = ['author_summary'];

    /**
     * Get the author as an array.
     */
    public function getAuthorSummaryAttribute(): array
    {
        return $this->author->toArray();
    }
}

class ObservedPost extends Model
{
    public ?Closure $whenSerialized = null;

    /**
     * Convert the model's attributes to an array.
     */
    public function attributesToArray(): array
    {
        $this->whenSerialized?->__invoke();

        return parent::attributesToArray();
    }
}

class DayFirstGrammar extends SQLiteGrammar
{
    /**
     * Get the format for database stored dates.
     */
    public function getDateFormat(): string
    {
        return 'Y-d-m H:i:s';
    }
}

class LabelledDate extends CarbonImmutable
{
    /**
     * Return a fixed label as the JSON form of the date.
     */
    public function toJSON(): string
    {
        return 'labelled';
    }
}
