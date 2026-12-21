<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\ModelChangesTest;

use Carbon\CarbonInterface;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

use function array_diff_key;
use function array_key_exists;
use function array_replace;
use function date_default_timezone_get;
use function date_default_timezone_set;

class ModelChangesTest extends TestCase
{
    use InteractsWithInMemoryConnection;

    private const array STORED = [
        'id' => 1, 'title' => 'first', 'body' => null, 'revision' => 1, 'published_at' => null,
        'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
    ];

    private SQLiteConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = $this->useInMemoryConnection();
    }

    public function testADirtyCheckOfOneNameOrOfNoneMatchesTheListOfChanges(): void
    {
        $changes = [
            'nothing' => [],
            'a value' => ['title' => 'second'],
            'a date' => ['updated_at' => '2026-02-01 00:00:00'],
            'a date that was null' => ['published_at' => '2026-02-01 00:00:00'],
            'an attribute the row does not hold' => ['subtitle' => 'new'],
            'a value that differs in type only' => ['id' => '1'],
        ];

        foreach ($changes as $change => $attributes) {
            $post = (new Post)->setRawAttributes(self::STORED, true)->forceFill($attributes);
            $dirty = $post->getDirty();

            $this->assertSame($dirty !== [], $post->isDirty(), $change);
            $this->assertSame($dirty === [], $post->isClean(), $change);

            foreach (['id', 'title', 'published_at', 'updated_at', 'subtitle', 'missing'] as $name) {
                $this->assertSame(array_key_exists($name, $dirty), $post->isDirty($name), "{$change}: {$name}");
                $this->assertSame(! array_key_exists($name, $dirty), $post->isClean($name), "{$change}: {$name}");
            }
        }
    }

    public function testAClassWithItsOwnListOfChangesIsAskedForItByEveryDirtyCheck(): void
    {
        foreach (['getDirty', 'hasChanges'] as $step) {
            $post = $this->customizedPosts()[$step]->setRawAttributes(self::STORED, true)->forceFill(['title' => 'second']);

            foreach ([[], ['title']] as $arguments) {
                $post::$calls = 0;

                $this->assertTrue($post->isDirty(...$arguments), $step);
                $this->assertSame(1, $post::$calls, $step);
            }
        }
    }

    #[TestWith(['2026-01-01 00:00:00', '2026-01-01 00:00:01'])]
    #[TestWith([null, '2026-01-01 00:00:00'])]
    #[TestWith(['', '2026-01-01 00:00:00'])]
    #[TestWith(['2026-01-01 00:00:00', ''])]
    #[TestWith([null, ''])]
    #[TestWith(['2026-01-01 00:00:00', '2026-01-01T00:00:00+00:00'])]
    #[TestWith(['2026-01-01 00:00:00', '2026-01-01 00:00:00.000000'])]
    #[TestWith(['2026-03-02 00:00:00', '2026-02-30 00:00:00'])]
    #[TestWith(['2026-01-01 00:00:00', 1767225600])]
    public function testStoredDatesCompareAsTheirConversionsDo(int|string|null $original, int|string $current): void
    {
        // A day-only format gives two times of one day the same stored value.
        foreach ([new Post, new DayPost] as $post) {
            $post->setRawAttributes(['published_at' => $original], true)->setRawAttributes(['published_at' => $current]);

            $this->assertSame(
                $post->fromDateTime($current) === $post->fromDateTime($original),
                $post->originalIsEquivalent('published_at'),
                $post::class,
            );
        }
    }

    public function testStoredDatesAreConvertedToCompareThemOutsideUtc(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('America/New_York');

        try {
            // New York has no 02:30 on this day, so it is stored as 03:30.
            $post = (new Post)->setRawAttributes(['published_at' => '2026-03-08 03:30:00'], true)
                ->setRawAttributes(['published_at' => '2026-03-08 02:30:00']);

            $this->assertTrue($post->originalIsEquivalent('published_at'));
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function testAClassWithItsOwnDateConversionIsAskedToCompareStoredDates(): void
    {
        foreach (['asDateTime', 'isStandardDateFormat', 'fromDateTime'] as $step) {
            $post = $this->customizedPosts()[$step]->setRawAttributes(['published_at' => '2026-01-01 00:00:00'], true)
                ->setRawAttributes(['published_at' => '2026-01-01 00:00:01']);
            $post::$calls = 0;

            $this->assertFalse($post->originalIsEquivalent('published_at'), $step);
            $this->assertSame(2, $post::$calls, $step);
        }
    }

    public function testAClassWithItsOwnDateConversionIsAskedToStoreDates(): void
    {
        $dates = [
            'asDateTime' => ['2026-01-01 00:00:00', CarbonImmutable::parse('2026-01-01 00:00:00')],
            'isStandardDateFormat' => ['2026-01-01 00:00:00'],
        ];

        foreach ($dates as $step => $values) {
            foreach ($values as $value) {
                $post = $this->customizedPosts()[$step];
                $post::$calls = 0;

                $this->assertSame('2026-01-01 00:00:00', $post->fromDateTime($value), $step);
                $this->assertSame(1, $post::$calls, $step);
            }
        }
    }

    public function testAnUpdateStoresTheSameChangesThroughAClassThatCustomizesAStep(): void
    {
        $this->createPostsTable();

        $update = function (Post $post): array {
            $this->connection->table('posts')->delete();
            $stored = $this->stored($post);
            $stored->forceFill(['title' => 'second', 'published_at' => '2026-02-01 00:00:00', 'updated_at' => '2026-02-02 00:00:00'])->save();

            return [
                'changes' => $stored->getChanges(),
                'previous' => $stored->getPrevious(),
                'original' => $stored->getRawOriginal(),
                'dirty' => $stored->isDirty(),
                'row' => (array) $this->connection->table('posts')->find(1),
            ];
        };

        $expected = $update(new Post);
        $changes = ['title' => 'second', 'published_at' => '2026-02-01 00:00:00', 'updated_at' => '2026-02-02 00:00:00'];

        $this->assertSame($changes, $expected['changes']);
        $this->assertSame(['title' => 'first', 'published_at' => null, 'updated_at' => '2026-01-01 00:00:00'], $expected['previous']);
        $this->assertSame(array_replace(self::STORED, $changes), $expected['original']);
        $this->assertFalse($expected['dirty']);
        $this->assertSame($expected['original'], $expected['row']);

        $posts = $this->customizedPosts();
        $posts['syncChanges']::$calls = 0;

        foreach ($posts as $step => $post) {
            $this->assertSame($expected, $update($post), $step);
        }

        $this->assertSame(1, $posts['syncChanges']::$calls);
    }

    public function testAnUpdateRecordsTheChangesAClassReportsItself(): void
    {
        $this->createPostsTable();
        $post = $this->stored(new QuietTitlePost);

        $post->forceFill(['title' => 'second', 'body' => 'text'])->save();

        $this->assertSame(['body' => 'text'], array_diff_key($post->getChanges(), ['updated_at' => true]));
        $this->assertSame('first', $this->connection->table('posts')->value('title'));
    }

    /**
     * @param class-string<Post> $model
     */
    #[TestWith([RefreshingPost::class])]
    #[TestWith([RevisedPost::class])]
    public function testAnUpdateRecordsWhatIsReadBackAfterTheWrite(string $model): void
    {
        $this->createPostsTable();
        $this->connection->statement('create trigger revise after update on posts begin update posts set revision = old.revision + 1 where id = new.id; end');
        $post = $this->stored(new $model);

        $post->forceFill(['title' => 'second'])->save();

        $this->assertSame(['title' => 'second', 'revision' => 2], array_diff_key($post->getChanges(), ['updated_at' => true]));
        $this->assertSame(['title' => 'first', 'revision' => 1], array_diff_key($post->getPrevious(), ['updated_at' => true]));
    }

    public function testAClassWithItsOwnTouchOwnersHasItCalledWhenSomethingChanged(): void
    {
        $this->createPostsTable();
        $post = $this->stored($this->customizedPosts()['touchOwners']);
        $post::$calls = 0;

        $post->save();
        $this->assertSame(0, $post::$calls);

        $post->forceFill(['title' => 'second'])->save(['touch' => false]);
        $this->assertSame(0, $post::$calls);

        $post->forceFill(['title' => 'third'])->save();
        $this->assertSame(1, $post::$calls);
    }

    private function createPostsTable(): void
    {
        $this->connection->getSchemaBuilder()->create('posts', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->text('body')->nullable();
            $table->integer('revision');
            $table->dateTime('published_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * @template TPost of Post
     *
     * @param TPost $post
     * @return TPost
     */
    private function stored(Post $post): Post
    {
        $this->connection->table('posts')->insert(self::STORED);

        return $post->newQuery()->findOrFail(1);
    }

    /**
     * @return array<string, Post>
     */
    private function customizedPosts(): array
    {
        return [
            'getDirty' => new class extends Post {
                public static int $calls = 0;

                public function getDirty(): array
                {
                    ++self::$calls;

                    return parent::getDirty();
                }
            },
            'hasChanges' => new class extends Post {
                public static int $calls = 0;

                protected function hasChanges(array $changes, array|string|null $attributes = null): bool
                {
                    ++self::$calls;

                    return parent::hasChanges($changes, $attributes);
                }
            },
            'syncChanges' => new class extends Post {
                public static int $calls = 0;

                public function syncChanges(): static
                {
                    ++self::$calls;

                    return parent::syncChanges();
                }
            },
            'asDateTime' => new class extends Post {
                public static int $calls = 0;

                protected function asDateTime(mixed $value): CarbonInterface
                {
                    ++self::$calls;

                    return parent::asDateTime($value);
                }
            },
            'isStandardDateFormat' => new class extends Post {
                public static int $calls = 0;

                protected function isStandardDateFormat(string $value): bool
                {
                    ++self::$calls;

                    return parent::isStandardDateFormat($value);
                }
            },
            'fromDateTime' => new class extends Post {
                public static int $calls = 0;

                public function fromDateTime(mixed $value): ?string
                {
                    ++self::$calls;

                    return parent::fromDateTime($value);
                }
            },
            'touchOwners' => new class extends Post {
                public static int $calls = 0;

                public function touchOwners(): void
                {
                    ++self::$calls;

                    parent::touchOwners();
                }
            },
        ];
    }
}

class Post extends Model
{
    protected ?string $table = 'posts';

    protected array $casts = ['published_at' => 'datetime'];
}

class DayPost extends Post
{
    protected ?string $dateFormat = 'Y-m-d';
}

class QuietTitlePost extends Post
{
    public function getDirty(): array
    {
        return array_diff_key(parent::getDirty(), ['title' => true]);
    }
}

class RefreshingPost extends Post
{
    protected array $refreshes = ['revision'];
}

class RevisedPost extends Post
{
    protected function refreshSavedAttributes(array $attributes): void
    {
        $this->attributes['revision'] = $this->original['revision'] + 1;
    }
}
