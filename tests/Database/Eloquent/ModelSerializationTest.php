<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\ModelSerializationTest;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Hypervel\Database\Capsule\Manager;
use Hypervel\Database\Connection;
use Hypervel\Database\Eloquent\Casts\AsStringable;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Grammars\SQLiteGrammar;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\DateFactory;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Stringable;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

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

    public function testStoredDatesConsultATestClockLikeParsedDates(): void
    {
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
        }
    }

    public function testStoredDatesFollowACustomDateClass(): void
    {
        DateFactory::useClass(LabelledDate::class);

        $attributes = ['created_at' => '2026-01-02 03:04:05', 'published_at' => '2026-01-02 03:04:05'];

        $this->assertSame(
            ['created_at' => 'labelled', 'published_at' => 'labelled'],
            (new Post)->setRawAttributes($attributes)->toArray(),
        );
    }

    public function testStoredDatesFollowAReplacedDateFactory(): void
    {
        Date::swap(new class extends DateFactory {
            public function createFromFormat(mixed ...$arguments): CarbonImmutable
            {
                return CarbonImmutable::parse('2000-04-20 05:00:00');
            }
        });

        try {
            $this->assertSame(
                ['created_at' => '2000-04-20T05:00:00.000000Z'],
                (new Post)->setRawAttributes(['created_at' => '2026-01-02 03:04:05'])->toArray(),
            );
        } finally {
            Date::clearResolvedInstance('date');
        }
    }

    #[DataProvider('dayFirstModels')]
    public function testStoredDatesFollowTheModelDateFormat(string $model): void
    {
        $post = (new $model)->setRawAttributes(['created_at' => '2026-02-01 00:00:00', 'published_at' => '2026-02-01 00:00:00']);

        $this->assertSame([
            'created_at' => '2026-01-02T00:00:00.000000Z',
            'published_at' => '2026-01-02T00:00:00.000000Z',
        ], $post->toArray());
    }

    /**
     * @return array<string, array{class-string<Model>}>
     */
    public static function dayFirstModels(): array
    {
        return [
            'date format property' => [DayFirstPost::class],
            'connection date format' => [ConnectionDayFirstPost::class],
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

    public function testDatesInOtherStoredFormsSerializeWithoutAConnection(): void
    {
        Model::unsetConnectionResolver();

        $this->assertSame(
            ['created_at' => '2026-02-01T00:00:00.000000Z'],
            (new Post)->setRawAttributes(['created_at' => '2026-02-01'])->toArray(),
        );
        $this->assertSame(
            ['published_at' => '2023-11-14T22:13:20.000000Z'],
            (new Post)->setRawAttributes(['published_at' => '1700000000'])->toArray(),
        );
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

    /**
     * Assert that a stored date serializes as it does through a parsed date instance.
     */
    protected function assertDatesSerializeLikeParsedDates(string $value): void
    {
        $attributes = ['created_at' => $value, 'updated_at' => $value, 'published_at' => $value, 'reviewed_at' => $value];

        $this->assertSame(
            (new ParsedDatesPost)->setRawAttributes($attributes)->toArray(),
            (new Post)->setRawAttributes($attributes)->toArray(),
        );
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
    protected array $appends = ['author_name'];

    /**
     * Get the author's name, loading the author when needed.
     */
    public function getAuthorNameAttribute(): string
    {
        if (! $this->relationLoaded('author')) {
            $this->setRelation('author', (new Post)->setRawAttributes(['name' => 'Taylor']));
        }

        return $this->author->name;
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
