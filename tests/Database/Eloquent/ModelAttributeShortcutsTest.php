<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\ModelAttributeShortcutsTest;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Hypervel\Contracts\Database\Eloquent\Castable;
use Hypervel\Contracts\Database\Eloquent\CastsAttributes;
use Hypervel\Database\Eloquent\Casts\AsStringable;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Support\Collection;
use Hypervel\Support\StrCache;
use Hypervel\Support\Stringable;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClassConstant;
use ReflectionProperty;
use stdClass;

use function count;
use function substr;

/**
 * A stored attribute, a loaded relation and an unchanged value are read and compared without the
 * checks that cannot apply to them. FullPathPost overrides a method every one of those shortcuts depends on,
 * so it answers through the whole path and the two are compared.
 */
class ModelAttributeShortcutsTest extends TestCase
{
    use InteractsWithInMemoryConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useInMemoryConnection();
    }

    #[DataProvider('storedValues')]
    public function testStoredAttributesReadLikeTheFullPath(string $key, mixed $value): void
    {
        $this->assertSame(
            $this->comparable((new FullPathPost)->setRawAttributes([$key => $value])->getAttribute($key)),
            $this->comparable((new Post)->setRawAttributes([$key => $value])->getAttribute($key)),
        );
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function storedValues(): array
    {
        return [
            'no cast' => ['title', 'First'],
            'no cast, null' => ['title', null],
            'incrementing key' => ['id', '7'],
            'int' => ['views', '5'],
            'int, null' => ['views', null],
            'bool' => ['featured', '0'],
            'string' => ['code', 12],
            'float' => ['rating', '1.5'],
            'float, infinite' => ['rating', 'Infinity'],
            'float, null' => ['rating', null],
            'array' => ['options', '{"a":1,"b":[1,2]}'],
            'array, null' => ['options', null],
            'json' => ['meta', '[1,2,3]'],
            'object' => ['settings', '{"a":1}'],
            'object, null' => ['settings', null],
            'collection' => ['tags', '["a","b"]'],
            'collection, null' => ['tags', null],
            'timestamp' => ['sent', '2026-03-04 05:06:07'],
            'timestamp, null' => ['sent', null],
            'datetime' => ['published_at', '2026-03-04 05:06:07'],
            'datetime, null' => ['published_at', null],
            'date' => ['released_on', '2026-03-04'],
            'immutable datetime' => ['reviewed_at', '2026-03-04 05:06:07'],
            'immutable date' => ['archived_on', '2026-03-04 05:06:07'],
            'enum' => ['status', 'draft'],
            'enum, null' => ['status', null],
            'cast with arguments' => ['price', '3.14159'],
            'created at' => ['created_at', '2026-01-02 03:04:05'],
            'created at, date only' => ['created_at', '2026-01-02'],
            'updated at' => ['updated_at', '2026-01-02 03:04:05'],
            'updated at, null' => ['updated_at', null],
        ];
    }

    public function testATimestampColumnIsOnlyADateWhenTheModelUsesTimestamps(): void
    {
        $attributes = ['created_at' => '2026-01-02 03:04:05'];

        $this->assertInstanceOf(DateTimeInterface::class, (new Post)->setRawAttributes($attributes)->created_at);
        $this->assertSame('2026-01-02 03:04:05', (new TimestamplessPost)->setRawAttributes($attributes)->created_at);

        Post::withoutTimestamps(function () use ($attributes): void {
            foreach ([Post::class, FullPathPost::class] as $class) {
                $post = (new $class)->setRawAttributes($attributes, true);
                $this->assertInstanceOf(DateTimeInterface::class, $post->created_at);
                $post->created_at = '2026-01-02T03:04:05Z';
                $this->assertSame($attributes, $post->getAttributes());
                $this->assertFalse($post->isDirty('created_at'));
            }
        });
    }

    public function testATimestampColumnsCastAndNameDecideHowItIsRead(): void
    {
        $attributes = ['created_at' => '2026-01-02 03:04:05', 'made_at' => '2026-01-02 03:04:05'];

        $this->assertSame(1767323045, (new TimestampCastingPost)->setRawAttributes($attributes)->created_at);

        $renamed = (new RenamedTimestampPost)->setRawAttributes($attributes);

        $this->assertInstanceOf(DateTimeInterface::class, $renamed->made_at);
        $this->assertSame('2026-01-02 03:04:05', $renamed->created_at);
    }

    public function testAModelsOwnDateConversionReadsATimestampColumn(): void
    {
        $post = (new DayReadingPost)->setRawAttributes(['created_at' => '2026-01-02 03:04:05']);

        $this->assertSame('2026-01-02 00:00:00', $post->created_at->format('Y-m-d H:i:s'));
    }

    public function testAModelsOwnConversionMethodReceivesTheStoredValue(): void
    {
        $post = (new DecodingPost)->setRawAttributes(['options' => '{"a":1}']);

        $this->assertSame(['decoded' => ['a' => 1]], $post->options);
    }

    public function testAModelsOwnCastMethodReceivesEveryCastAttribute(): void
    {
        $post = (new CastingPost)->setRawAttributes(['views' => '5', 'rating' => '1.5', 'options' => '[]']);

        $this->assertSame('cast views', $post->views);
        $this->assertSame('cast rating', $post->rating);
        $this->assertSame('cast options', $post->options);
    }

    #[TestWith([CastingPost::class, 'views', 'cast views'])]
    #[TestWith([CastingPost::class, 'status', 'cast status'])]
    #[TestWith([DefaultOptionsPost::class, 'options', []])]
    public function testCustomConversionsOnlyReceiveNullForNewOrLoadedAttributes(string $class, string $key, array|string $expected): void
    {
        $post = new $class;
        $this->assertSame($expected, $post->{$key});

        $post->exists = true;
        $post->setRawAttributes([$key => null]);
        $this->assertSame($expected, $post->{$key});

        $post->setRawAttributes([]);
        $this->assertFalse(isset($post->{$key}));
        $this->expectExceptionObject(new MissingAttributeException($post, $key));
        $post->{$key};
    }

    #[TestWith([FullPathPost::class, DateNormalizingPost::class])]
    #[TestWith([DateNormalizingPost::class, FullPathPost::class])]
    public function testAModelsOwnCastNormalizationDecidesTheConversion(string $first, string $second): void
    {
        foreach ([$first, $second] as $class) {
            $post = (new $class)->setRawAttributes(['released_on' => '2026-03-04 05:06:07']);

            $expected = $class === DateNormalizingPost::class ? '2026-03-04 05:06:07' : '2026-03-04 00:00:00';
            $this->assertSame($expected, $post->released_on->format('Y-m-d H:i:s'));
            $this->assertSame($post->released_on->toJSON(), $post->toArray()['released_on']);
        }
    }

    public function testAModelsOwnEnumCheckRunsForEveryRead(): void
    {
        $post = (new EnumCheckingPost)->setRawAttributes(['status' => 'published']);

        $this->assertSame(Status::Published, $post->status);
        $afterOneRead = $post->enumChecks;

        $this->assertSame(Status::Published, $post->status);
        $this->assertGreaterThan($afterOneRead, $post->enumChecks);
    }

    public function testAnEnumCanSupplyItsOwnCaster(): void
    {
        $post = (new Post)->mergeCasts(['status' => CastableStatus::class])->setRawAttributes(['status' => 'draft']);

        $this->assertInstanceOf(Stringable::class, $post->status);
        $this->assertSame('draft', (string) $post->status);
    }

    public function testALoadedRelationIsReadByItsName(): void
    {
        $author = new Author;
        $post = (new Post)->setRelation('author', $author)->setRelation('editor', null);
        $post->exists = true;

        $this->assertSame($author, $post->author);
        $this->assertSame($author, $post->getAttribute('author'));

        $this->assertNull($post->editor);
    }

    public function testALoadedRelationDoesNotReplaceWhatItsNameAlreadyMeans(): void
    {
        $author = new Author;
        $post = (new Post)->setRawAttributes(['author' => 'stored'])
            ->setRelation('author', $author)
            ->setRelation('summary', $author)
            ->setRelation('headline', $author)
            ->setRelation('options', $author)
            ->setRelation('save', $author);

        $this->assertSame('stored', $post->author);
        $this->assertSame('summary of ', (string) $post->summary);
        $this->assertSame('headline', $post->headline);
        $this->assertNull($post->options);
        $this->assertNull($post->save);

        $post->exists = true;
        $this->assertFalse(isset($post->options));
        $this->assertFalse(isset($post->save));
    }

    public function testAModelsOwnRelationLookupStillRuns(): void
    {
        $post = (new RelationResolvingPost)->setRelation('author', new Author);

        $this->assertSame('resolved author', $post->author);
    }

    /**
     * @param array<string, mixed> $original
     * @param array<string, mixed> $current
     */
    #[DataProvider('comparedValues')]
    public function testChangesAreDetectedLikeTheFullPath(array $original, array $current): void
    {
        $fullPath = (new FullPathPost)->setRawAttributes($original, true)->setRawAttributes($current);
        $post = (new Post)->setRawAttributes($original, true)->setRawAttributes($current);

        $this->assertSame($fullPath->getDirty(), $post->getDirty());
        $this->assertSame($fullPath->isDirty(), $post->isDirty());

        foreach ($original + $current as $key => $value) {
            $this->assertSame($fullPath->originalIsEquivalent($key), $post->originalIsEquivalent($key), $key);
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function comparedValues(): array
    {
        return [
            'unchanged' => [['title' => 'First', 'views' => '5', 'published_at' => '2026-03-04 05:06:07'], ['title' => 'First', 'views' => '5', 'published_at' => '2026-03-04 05:06:07']],
            'no cast, changed' => [['title' => 'First'], ['title' => 'Second']],
            'no cast, to null' => [['title' => 'First'], ['title' => null]],
            'no cast, from null' => [['title' => null], ['title' => 'First']],
            'no cast, same number as another type' => [['title' => '5'], ['title' => 5]],
            'no cast, same number written differently' => [['title' => '5'], ['title' => '5.0']],
            'no cast, array' => [['title' => 'First'], ['title' => ['a' => 1]]],
            'added attribute' => [['title' => 'First'], ['title' => 'First', 'subtitle' => 'New']],
            'incrementing key' => [['id' => '7'], ['id' => 7]],
            'int, same number' => [['views' => '5'], ['views' => 5]],
            'int, changed' => [['views' => '5'], ['views' => '6']],
            'bool, same truth' => [['featured' => 1], ['featured' => true]],
            'float, same number' => [['rating' => '1.50'], ['rating' => 1.5]],
            'array, reordered' => [['options' => '{"a":1,"b":2}'], ['options' => '{"b":2,"a":1}']],
            'datetime, changed' => [['published_at' => '2026-03-04 05:06:07'], ['published_at' => '2026-03-04 05:06:08']],
            'datetime, same moment written differently' => [['published_at' => '2026-03-04 05:06:07'], ['published_at' => '2026-03-04T05:06:07.000000Z']],
            'datetime, day missing from the month' => [['published_at' => '2026-03-02 00:00:00'], ['published_at' => '2026-02-30 00:00:00']],
            'created at, changed' => [['created_at' => '2026-01-02 03:04:05'], ['created_at' => '2026-01-02 03:04:06']],
            'created at, date only' => [['created_at' => '2026-01-02 00:00:00'], ['created_at' => '2026-01-02']],
            'enum, changed' => [['status' => 'draft'], ['status' => 'published']],
        ];
    }

    public function testAModelsOwnEquivalenceCheckRunsForEveryAttribute(): void
    {
        $post = (new ComparingPost)->setRawAttributes(['title' => 'First', 'views' => '5'], true);

        $this->assertSame(['title' => 'First', 'views' => '5'], $post->getDirty());
    }

    public function testAModelsOwnDateConversionDecidesWhetherAStoredDateChanged(): void
    {
        $post = (new DayComparingPost)->setRawAttributes(['published_at' => '2026-03-04 05:06:07'], true);

        $post->setRawAttributes(['published_at' => '2026-03-04 23:00:00']);
        $this->assertFalse($post->isDirty());

        $post->setRawAttributes(['published_at' => '2026-03-05 00:00:00']);
        $this->assertTrue($post->isDirty());
    }

    public function testAModelsOwnSerializationDecisionDoesNotDecideWhetherAStoredDateChanged(): void
    {
        $post = (new DirectlySerializingPost)->setRawAttributes(['published_at' => '2026-03-04 05:06:07'], true);

        $post->setRawAttributes(['published_at' => '2026-03-04 23:00:00']);
        $this->assertFalse($post->isDirty());
    }

    public function testDynamicRelationNamesAreBoundedDuringSerialization(): void
    {
        $limit = (new ReflectionClassConstant(Model::class, 'MAX_ATTRIBUTE_LOOKUPS'))->getValue();
        $globalNames = new ReflectionProperty(StrCache::class, 'snakeCache');
        $relationNames = new ReflectionProperty(Model::class, 'snakeRelationNames');
        $post = new Post;
        $before = $globalNames->getValue();

        for ($i = 0; $i <= $limit; ++$i) {
            $post->setRelations(["annualReport{$i}" => null])->relationsToArray();
        }

        $this->assertSame(["annual_report{$limit}" => null], $post->relationsToArray());
        $this->assertSame($before, $globalNames->getValue());
        $this->assertLessThanOrEqual($limit, count($relationNames->getValue()));
        $this->assertArrayHasKey("annualReport{$limit}", $relationNames->getValue());

        Model::flushState();
        $this->assertSame([], $relationNames->getValue());
    }

    public function testRememberedNamesAreDroppedWithTheOtherAttributeLookups(): void
    {
        $limit = (new ReflectionClassConstant(Model::class, 'MAX_ATTRIBUTE_LOOKUPS'))->getValue();
        $post = new Post;

        for ($i = 0; $i <= $limit; ++$i) {
            $post->setRelation("relation_{$i}", null)->getAttribute("relation_{$i}");
        }

        $remembered = (new ReflectionProperty(Model::class, 'directRelations'))->getValue()[Post::class];

        $this->assertLessThanOrEqual($limit, count($remembered));
        $this->assertArrayNotHasKey('relation_0', $remembered);
        $this->assertArrayHasKey("relation_{$limit}", $remembered);

        Model::flushState();

        foreach (['defaultRelationReads', 'directRelations'] as $property) {
            $this->assertSame([], (new ReflectionProperty(Model::class, $property))->getValue());
        }
    }

    /**
     * Reduce a read value to something two separately created values can be compared by.
     */
    protected function comparable(mixed $value): mixed
    {
        return match (true) {
            $value instanceof DateTimeInterface => [$value::class, $value->format('Y-m-d H:i:s.u e')],
            $value instanceof Collection => [$value::class, $value->all()],
            $value instanceof stdClass => [$value::class, (array) $value],
            default => $value,
        };
    }
}

enum Status: string
{
    case Draft = 'draft';
    case Published = 'published';
}

enum CastableStatus: string implements Castable
{
    case Draft = 'draft';

    /**
     * Read the stored status as a stringable value.
     */
    public static function castUsing(array $arguments): CastsAttributes
    {
        return AsStringable::castUsing($arguments);
    }
}

class Author extends Model
{
}

class Post extends Model
{
    protected array $guarded = [];

    protected array $casts = [
        'views' => 'int',
        'featured' => 'bool',
        'code' => 'string',
        'rating' => 'float',
        'options' => 'array',
        'meta' => 'json',
        'settings' => 'object',
        'tags' => 'collection',
        'sent' => 'timestamp',
        'published_at' => 'datetime',
        'released_on' => 'date',
        'reviewed_at' => 'immutable_datetime',
        'archived_on' => 'immutable_date',
        'status' => Status::class,
        'price' => 'decimal:2',
    ];

    /**
     * Get the post's author.
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class);
    }

    /**
     * Get the headline, which is never stored under that name's relation.
     */
    public function getHeadlineAttribute(?string $value): string
    {
        return $value ?? 'headline';
    }

    /**
     * Get the summary as an object, which the model keeps for later reads.
     */
    protected function summary(): Attribute
    {
        return Attribute::make(get: fn (?string $value) => new Stringable('summary of ' . $value));
    }
}

class FullPathPost extends Post
{
    /**
     * Get the attributes that should be cast.
     */
    public function getCasts(): array
    {
        return parent::getCasts();
    }
}

class TimestamplessPost extends Model
{
    public bool $timestamps = false;
}

class TimestampCastingPost extends Model
{
    protected array $casts = ['created_at' => 'timestamp'];
}

class RenamedTimestampPost extends Model
{
    public const ?string CREATED_AT = 'made_at';
}

class DayReadingPost extends Model
{
    /**
     * Return a timestamp as DateTime object.
     */
    protected function asDateTime(mixed $value): CarbonInterface
    {
        return parent::asDateTime($value)->startOfDay();
    }
}

class DecodingPost extends Post
{
    /**
     * Decode the given JSON back into an array or object.
     */
    public function fromJson(string|int|float|null $value, bool $asObject = false): mixed
    {
        return ['decoded' => parent::fromJson($value, $asObject)];
    }
}

class CastingPost extends Post
{
    /**
     * Cast an attribute to a native PHP type.
     */
    protected function castAttribute(string $key, mixed $value): mixed
    {
        return 'cast ' . $key;
    }
}

class DefaultOptionsPost extends Post
{
    /**
     * Supply an empty array for null options.
     */
    protected function castAttribute(string $key, mixed $value): mixed
    {
        return $key === 'options' && $value === null ? [] : parent::castAttribute($key, $value);
    }
}

class DateNormalizingPost extends Post
{
    /**
     * Keep the time of day when reading the release date.
     */
    protected function getCastType(string $key): string
    {
        return $key === 'released_on' ? 'datetime' : parent::getCastType($key);
    }
}

class EnumCheckingPost extends Post
{
    public int $enumChecks = 0;

    /**
     * Determine if the given key is cast using an enum.
     */
    protected function isEnumCastable(string $key): bool
    {
        ++$this->enumChecks;

        return parent::isEnumCastable($key);
    }
}

class RelationResolvingPost extends Post
{
    /**
     * Get a relationship.
     */
    public function getRelationValue(string $key): mixed
    {
        return 'resolved ' . $key;
    }
}

class ComparingPost extends Post
{
    /**
     * Determine if the new and old values for a given key are equivalent.
     */
    public function originalIsEquivalent(string $key): bool
    {
        return false;
    }
}

class DayComparingPost extends Post
{
    /**
     * Convert a DateTime to a storable string.
     */
    public function fromDateTime(mixed $value): ?string
    {
        return substr((string) parent::fromDateTime($value), 0, 10);
    }
}

class DirectlySerializingPost extends Post
{
    protected ?string $dateFormat = 'Y-m-d';

    /**
     * Determine whether stored UTC timestamps serialize to the same JSON without creating date instances.
     */
    protected function serializesStoredDatesDirectly(): bool
    {
        return true;
    }
}
