<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\ModelAttributesTest;

use Carbon\CarbonImmutable as BaseCarbonImmutable;
use DateTimeImmutable;
use Hypervel\Database\Eloquent\Casts\AsStringable;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Events\Dispatcher;
use Hypervel\Support\Carbon;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Stringable;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;

use function array_keys;
use function date_default_timezone_get;
use function date_default_timezone_set;

class ModelAttributesTest extends TestCase
{
    use InteractsWithInMemoryConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useInMemoryConnection();
    }

    #[DataProvider('writes')]
    public function testAnAttributeIsStoredAsAClassThatRunsEveryCheckStoresIt(string $key, mixed $value, mixed $stored, bool $timestamps = true): void
    {
        foreach ([new Post, new CheckedPost] as $post) {
            $post->timestamps = $timestamps;

            // The second write goes through the choice remembered by the first.
            foreach ([1, 2] as $write) {
                $post->setAttribute($key, $value);

                $this->assertSame([$key => $stored], $post->getAttributes(), $post::class);
            }
        }
    }

    /**
     * @return array<string, array{0: string, 1: mixed, 2: mixed, 3?: bool}>
     */
    public static function writes(): array
    {
        return [
            'no cast' => ['title', 'first', 'first'],
            'no cast, null' => ['title', null, null],
            'the key' => ['id', '7', '7'],
            'int' => ['views', '15', '15'],
            'float' => ['rating', '1.5', '1.5'],
            'string' => ['slug', 15, 15],
            'bool' => ['featured', '1', true],
            'bool, a falsy value' => ['featured', '0', false],
            'bool, null' => ['featured', null, null],
            'datetime, a stored date' => ['published_at', '2026-01-02 03:04:05', '2026-01-02 03:04:05'],
            'datetime, a day' => ['published_at', '2026-01-02', '2026-01-02 00:00:00'],
            'datetime, another format' => ['published_at', '2026-01-02T03:04:05+02:00', '2026-01-02 03:04:05'],
            'datetime, a timestamp' => ['published_at', 1767225600, '2026-01-01 00:00:00'],
            'datetime, a date' => ['published_at', CarbonImmutable::parse('2026-01-02 03:04:05'), '2026-01-02 03:04:05'],
            'datetime, a date in another zone' => ['published_at', CarbonImmutable::parse('2026-01-02 03:04:05', 'America/New_York'), '2026-01-02 03:04:05'],
            'datetime, a mutable date' => ['published_at', Carbon::parse('2026-01-02 03:04:05'), '2026-01-02 03:04:05'],
            'datetime, a date of a class with its own format' => ['published_at', new DayFirstDate('2026-01-02 03:04:05'), '2026-01-02 03:04:05'],
            'datetime, a native date' => ['published_at', new DateTimeImmutable('2026-01-02 03:04:05'), '2026-01-02 03:04:05'],
            'datetime, null' => ['published_at', null, null],
            'datetime, an empty string' => ['published_at', '', ''],
            'date' => ['born_on', '2026-01-02', '2026-01-02 00:00:00'],
            'array' => ['options', ['name' => 'é'], '{"name":"\u00e9"}'],
            'array, null' => ['options', null, null],
            'json:unicode' => ['label', ['name' => 'é'], '{"name":"é"}'],
            'collection' => ['tags', new Collection([1, 2]), '[1,2]'],
            'a timestamp column' => ['updated_at', CarbonImmutable::parse('2026-01-02 03:04:05'), '2026-01-02 03:04:05'],
            'a timestamp column of a model without timestamps' => ['updated_at', 'never', 'never', false],
            'a cast with checks of its own' => ['price', '1.5', '1.5'],
        ];
    }

    public function testNumericColumnsKeepTheirNamesThroughCreationAndSaving(): void
    {
        Model::resolveConnection()->statement('create table metrics (id integer primary key, "2024" integer, "0" text)');
        $metric = Metric::query()->withAttributes(['2024' => 12])->create(['0' => ['draft']]);
        $metric = $metric->fresh();

        $this->assertSame(['draft'], $metric->getOriginal('0'));
        $this->assertSame(12, $metric->getOriginal()['2024']);
        $this->assertFalse($metric->isDirty());

        $metric[0] = ['published'];
        $metric->fill(['2024' => 15]);
        $this->assertTrue($metric->isDirty());
        $this->assertSame(['2024' => 15, '0' => '["published"]'], $metric->getDirty());
        $this->assertTrue($metric->save());
        $this->assertTrue($metric->wasChanged('2024'));
        $this->assertSame(['2024' => 15, '0' => ['published']], $metric->fresh()->except('id'));
    }

    public function testNumericCastAndAccessorNamesStayDistinct(): void
    {
        $metric = (new Metric)->mergeCasts(['1' => AsStringable::class])
            ->setRawAttributes(['1' => 'one', '01' => 'other', '0' => '["item"]']);

        $one = $metric->except(['01', '0'])['1'];
        $this->assertInstanceOf(Stringable::class, $one);
        $this->assertSame(['item'], $metric->only([0])[0]);
        $this->assertSame(['1' => $one, '01' => 'read other', '0' => ['item']], $metric->attributesToArray());
        $metric->mergeCasts(['1' => 'string']);
        $this->assertSame('one', $metric->getAttribute('1'));
        $this->assertFalse($metric->append('01')->hasAppended('1'));
    }

    public function testAColumnWithLeadingZerosIsNotTheTimestampColumn(): void
    {
        Model::resolveConnection()->statement('create table measurements ("1" datetime, "01" text)');
        $model = new class extends Model {
            public const ?string UPDATED_AT = '1';

            protected ?string $table = 'measurements';
        };
        $model->newQuery()->insert(['01' => 'plain']);
        $model->setRawAttributes(['01' => 'plain']);
        $this->assertSame('plain', $model->getAttributeValue('01'));

        Model::setEventDispatcher(new Dispatcher);
        $model::retrieved(static fn (Model $row) => $row->setAttribute('01', 'hydrated'));
        $this->assertSame(['plain'], $model->newQuery()->pluck('01')->all());
    }

    public function testZeroTimestampColumnIsUpdatedAndExcludedFromReplicas(): void
    {
        Model::resolveConnection()->statement('create table readings (id integer primary key, value integer, "0" datetime)');
        $reading = new class extends Model {
            public const ?string CREATED_AT = null;

            public const ?string UPDATED_AT = '0';

            protected ?string $table = 'readings';
        };

        $reading->newQuery()->insert(['id' => 1, 'value' => 1]);
        $reading->newQuery()->upsert([['id' => 1, 'value' => 2]], 'id', ['value']);
        $stored = $reading->newQuery()->findOrFail(1);

        $this->assertNotNull($stored->getRawOriginal('0'));
        $this->assertSame('readings.0', $stored->getQualifiedUpdatedAtColumn());
        $this->assertSame(['value' => 2], $stored->replicate()->getAttributes());

        [$statement] = $reading->getConnection()->pretend(
            fn () => $reading->newQuery()->upsert([['id' => 1]], 'id', [0])
        );
        $this->assertStringEndsWith('do update set "0" = "excluded"."0"', $statement['query']);
    }

    public function testAttributeWritesFollowCastsAddedLater(): void
    {
        $post = new Post;

        $post->setAttribute('flag', '1');
        $this->assertSame('1', $post->getAttributes()['flag']);

        $post->mergeCasts(['flag' => 'bool']);
        $post->setAttribute('flag', '1');
        $this->assertTrue($post->getAttributes()['flag']);

        $post->mergeCasts(['flag' => AsStringable::class]);
        $post->setAttribute('flag', 15);
        $this->assertSame('15', $post->getAttributes()['flag']);
    }

    public function testJsonWritesUseTheModelsOwnCastType(): void
    {
        $post = new class extends Post {
            protected function getCastType(string $key): string
            {
                return $key === 'options' ? 'json:unicode' : parent::getCastType($key);
            }
        };

        $post->options = ['name' => 'é'];

        $this->assertSame('{"name":"é"}', $post->getAttributes()['options']);
    }

    public function testATimestampColumnItsClassStoresAsNullStaysNullWhateverItsCast(): void
    {
        $post = new UndatedPost;

        $post->setAttribute('created_at', 'never');
        $post->setAttribute('updated_at', 'never');

        $this->assertSame(['created_at' => null, 'updated_at' => null], $post->getAttributes());
    }

    public function testAStoredDateIsParsedToStoreItOutsideUtc(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('America/New_York');

        try {
            $post = new Post;

            // New York has no 02:30 on this day, so it is stored as 03:30.
            $post->setAttribute('published_at', '2026-03-08 02:30:00');

            $this->assertSame('2026-03-08 03:30:00', $post->getAttributes()['published_at']);
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function testADateIsStoredAsTheDateHandlerReturnsIt(): void
    {
        Date::use(static fn (CarbonImmutable $date): CarbonImmutable => $date->setTimezone('America/New_York'));

        $post = new Post;
        $post->setAttribute('published_at', CarbonImmutable::parse('2026-01-02 03:04:05'));

        $this->assertSame('2026-01-01 22:04:05', $post->getAttributes()['published_at']);
    }

    #[DataProvider('comparisons')]
    public function testAChangedAttributeComparesAsAClassThatRunsEveryCheckComparesIt(string $key, mixed $original, mixed $current, bool $equivalent, bool $timestamps = true): void
    {
        foreach ([new Post, new CheckedPost] as $post) {
            $post->timestamps = $timestamps;
            $post->setRawAttributes([$key => $original], true)->setRawAttributes([$key => $current]);

            $this->assertSame($equivalent, $post->originalIsEquivalent($key), $post::class);
        }
    }

    /**
     * @return array<string, array{0: string, 1: mixed, 2: mixed, 3: bool, 4?: bool}>
     */
    public static function comparisons(): array
    {
        return [
            'no cast' => ['title', 'first', 'second', false],
            'no cast, the same number' => ['title', '15', 15, true],
            'no cast, a number written another way' => ['title', '15.0', 15, false],
            'no cast, from null' => ['title', null, 'first', false],
            'the key' => ['id', '7', 7, true],
            'the key, another value' => ['id', 7, 8, false],
            'int' => ['views', '15', 15, true],
            'int, the same whole number' => ['views', 15, '15.7', true],
            'int, another value' => ['views', 15, 16, false],
            'int, from null' => ['views', null, 0, false],
            'string' => ['slug', 15, '15', true],
            'string, another value' => ['slug', '15', '15.0', false],
            'string, from null' => ['slug', null, '', false],
            'bool' => ['featured', 1, true, true],
            'bool, another truthy value' => ['featured', '1', 'yes', true],
            'bool, another value' => ['featured', 1, 0, false],
            'bool, from null' => ['featured', null, false, false],
            'float' => ['rating', '1.5', 1.5, true],
            'array' => ['options', '{"a":1}', '{"a": 1}', true],
            'datetime' => ['published_at', '2026-01-01 00:00:00', '2026-01-01T00:00:00+00:00', true],
            'date' => ['born_on', '2026-01-01 00:00:00', '2026-01-01', true],
            'a timestamp column' => ['updated_at', '2026-01-01 00:00:00', '2026-01-01T00:00:00+00:00', true],
            'a timestamp column of a model without timestamps' => ['updated_at', '2026-01-01 00:00:00', '2026-01-01T00:00:00+00:00', false, false],
            'a cast with checks of its own' => ['price', '1.50', '1.5', true],
        ];
    }

    /**
     * @param class-string<Model> $model
     * @param array{0: int|string, 1: int|string} $read
     */
    #[DataProvider('keys')]
    public function testAKeyIsCastAsItsTypeAndIncrementingGettersSay(string $model, array $read, bool $equivalent): void
    {
        foreach (['07', 7] as $index => $stored) {
            $post = (new $model)->setRawAttributes(['id' => $stored]);

            // The second read goes through the choice remembered by the first.
            foreach ([1, 2] as $pass) {
                $this->assertSame($read[$index], $post->getAttribute('id'));
            }

            $this->assertSame($post->getAttributeValue('id'), $post->getAttribute('id'));
        }

        $post = (new $model)->setRawAttributes(['id' => 'a'], true)->setRawAttributes(['id' => 'b']);
        $this->assertSame($equivalent, $post->originalIsEquivalent('id'));

        $post->setAttribute('id', '07');
        $this->assertSame('07', $post->getAttributes()['id']);
    }

    /**
     * @return array<string, array{0: class-string<Model>, 1: array{0: int|string, 1: int|string}, 2: bool}>
     */
    public static function keys(): array
    {
        return [
            'an incrementing key' => [Post::class, [7, 7], true],
            'a unique string key' => [UuidPost::class, ['07', 7], false],
            'an incrementing key beside a unique string column' => [PublicIdPost::class, [7, 7], true],
            'a key type of its own' => [StringKeyPost::class, ['07', '7'], false],
            'an incrementing getter of its own' => [UnnumberedPost::class, ['07', 7], false],
        ];
    }

    public function testAClassThatCustomizesACheckOfAWriteHasItCalled(): void
    {
        $posts = $this->customizedCastChecks() + $this->customizedWriteChecks();

        foreach ($posts as $method => $post) {
            // The class remembers its choices here, so a class written to directly would call nothing below.
            $post->setAttribute('title', 'first');
            $post->setAttribute('featured', '1');

            $post::$calls = 0;

            $next = new ($post::class);
            $next->setAttribute('title', 'second');
            $next->setAttribute('featured', '0');

            $this->assertGreaterThan(0, $post::$calls, $method);
        }

        $this->assertEqualsCanonicalizing((new ReflectionClassConstant(Model::class, 'ATTRIBUTE_WRITE_METHODS'))->getValue(), array_keys($posts));
    }

    public function testAClassThatCustomizesACheckOfAComparisonHasItCalled(): void
    {
        $posts = $this->customizedCastChecks() + $this->customizedComparisonChecks();

        foreach ($posts as $method => $post) {
            $post->setRawAttributes(['title' => 'first', 'views' => '15'], true)->setRawAttributes(['title' => 'second', 'views' => '16']);

            $post::$calls = 0;

            $this->assertFalse($post->originalIsEquivalent('title'), $method);
            $this->assertFalse($post->originalIsEquivalent('views'), $method);
            $this->assertGreaterThan(0, $post::$calls, $method);
        }

        $this->assertEqualsCanonicalizing((new ReflectionClassConstant(Model::class, 'ATTRIBUTE_COMPARISON_METHODS'))->getValue(), array_keys($posts));
    }

    /**
     * @return array<string, Post>
     */
    private function customizedCastChecks(): array
    {
        return [
            'isDateAttribute' => new class extends Post {
                public static int $calls = 0;

                protected function isDateAttribute(string $key): bool
                {
                    ++self::$calls;

                    return parent::isDateAttribute($key);
                }
            },
            'isDateCastable' => new class extends Post {
                public static int $calls = 0;

                protected function isDateCastable(string $key): bool
                {
                    ++self::$calls;

                    return parent::isDateCastable($key);
                }
            },
            'hasCast' => new class extends Post {
                public static int $calls = 0;

                public function hasCast(string $key, array|string|null $types = null): bool
                {
                    ++self::$calls;

                    return parent::hasCast($key, $types);
                }
            },
            'getCasts' => new class extends Post {
                public static int $calls = 0;

                public function getCasts(): array
                {
                    ++self::$calls;

                    return parent::getCasts();
                }
            },
            'getCastType' => new class extends Post {
                public static int $calls = 0;

                protected function getCastType(string $key): string
                {
                    ++self::$calls;

                    return parent::getCastType($key);
                }
            },
            'isEnumCastable' => new class extends Post {
                public static int $calls = 0;

                protected function isEnumCastable(string $key): bool
                {
                    ++self::$calls;

                    return parent::isEnumCastable($key);
                }
            },
            'isClassCastable' => new class extends Post {
                public static int $calls = 0;

                protected function isClassCastable(string $key): bool
                {
                    ++self::$calls;

                    return parent::isClassCastable($key);
                }
            },
            'isEncryptedCastable' => new class extends Post {
                public static int $calls = 0;

                protected function isEncryptedCastable(string $key): bool
                {
                    ++self::$calls;

                    return parent::isEncryptedCastable($key);
                }
            },
            'getDates' => new class extends Post {
                public static int $calls = 0;

                public function getDates(): array
                {
                    ++self::$calls;

                    return parent::getDates();
                }
            },
            'getCreatedAtColumn' => new class extends Post {
                public static int $calls = 0;

                public function getCreatedAtColumn(): ?string
                {
                    ++self::$calls;

                    return parent::getCreatedAtColumn();
                }
            },
            'getUpdatedAtColumn' => new class extends Post {
                public static int $calls = 0;

                public function getUpdatedAtColumn(): ?string
                {
                    ++self::$calls;

                    return parent::getUpdatedAtColumn();
                }
            },
            'getKeyName' => new class extends Post {
                public static int $calls = 0;

                public function getKeyName(): ?string
                {
                    ++self::$calls;

                    return parent::getKeyName();
                }
            },
        ];
    }

    /**
     * @return array<string, Post>
     */
    private function customizedWriteChecks(): array
    {
        return [
            'hasSetMutator' => new class extends Post {
                public static int $calls = 0;

                public function hasSetMutator(string $key): bool
                {
                    ++self::$calls;

                    return parent::hasSetMutator($key);
                }
            },
            'hasAttributeSetMutator' => new class extends Post {
                public static int $calls = 0;

                public function hasAttributeSetMutator(string $key): bool
                {
                    ++self::$calls;

                    return parent::hasAttributeSetMutator($key);
                }
            },
            'isJsonCastable' => new class extends Post {
                public static int $calls = 0;

                protected function isJsonCastable(string $key): bool
                {
                    ++self::$calls;

                    return parent::isJsonCastable($key);
                }
            },
            'parseCasterClass' => new class extends Post {
                public static int $calls = 0;

                protected function parseCasterClass(string $class): string
                {
                    ++self::$calls;

                    return parent::parseCasterClass($class);
                }
            },
        ];
    }

    /**
     * @return array<string, Post>
     */
    private function customizedComparisonChecks(): array
    {
        return [
            'isDateCastableWithCustomFormat' => new class extends Post {
                public static int $calls = 0;

                protected function isDateCastableWithCustomFormat(string $key): bool
                {
                    ++self::$calls;

                    return parent::isDateCastableWithCustomFormat($key);
                }
            },
            'castAttribute' => new class extends Post {
                public static int $calls = 0;

                protected function castAttribute(string $key, mixed $value): mixed
                {
                    ++self::$calls;

                    return parent::castAttribute($key, $value);
                }
            },
            'isClassComparable' => new class extends Post {
                public static int $calls = 0;

                protected function isClassComparable(string $key): bool
                {
                    ++self::$calls;

                    return parent::isClassComparable($key);
                }
            },
        ];
    }
}

class Metric extends Model
{
    public bool $timestamps = false;

    protected array $fillable = ['2024', '0'];

    protected array $casts = ['2024' => 'int', '0' => 'array'];

    /**
     * Read the leading-zero column through its own accessor.
     */
    public function get01Attribute(string $value): string
    {
        return "read {$value}";
    }
}

class Post extends Model
{
    protected array $casts = [
        'views' => 'int',
        'rating' => 'float',
        'slug' => 'string',
        'featured' => 'bool',
        'published_at' => 'datetime',
        'born_on' => 'date',
        'options' => 'array',
        'label' => 'json:unicode',
        'tags' => 'collection',
        'price' => 'decimal:2',
    ];
}

class CheckedPost extends Post
{
    public function hasCast(string $key, array|string|null $types = null): bool
    {
        return parent::hasCast($key, $types);
    }
}

class UuidPost extends Model
{
    use HasUuids;
}

class PublicIdPost extends Model
{
    use HasUuids;

    public function uniqueIds(): array
    {
        return ['public_id'];
    }
}

class StringKeyPost extends Model
{
    public function getKeyType(): string
    {
        return 'string';
    }
}

class UnnumberedPost extends Model
{
    public function getIncrementing(): bool
    {
        return false;
    }
}

class DayFirstDate extends BaseCarbonImmutable
{
    public function format(string $format): string
    {
        return parent::format($format === 'Y-m-d H:i:s' ? 'd/m/Y H:i:s' : $format);
    }
}

class UndatedPost extends Model
{
    protected array $casts = ['created_at' => 'array', 'updated_at' => 'bool'];

    public function fromDateTime(mixed $value): ?string
    {
        return $value === 'never' ? null : parent::fromDateTime($value);
    }
}
