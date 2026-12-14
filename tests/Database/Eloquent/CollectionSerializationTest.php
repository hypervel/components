<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\CollectionSerializationTest;

use Closure;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\SerializationPass;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_map;
use function count;
use function func_get_args;
use function strtoupper;

class CollectionSerializationTest extends TestCase
{
    use InteractsWithInMemoryConnection;

    protected const string STORED_DATE = '2026-01-02 03:04:05';

    protected function setUp(): void
    {
        parent::setUp();

        $this->useInMemoryConnection();
    }

    /**
     * @param Closure(): non-empty-list<Model> $models
     */
    #[DataProvider('collectionsConvertedTogether')]
    public function testModelsConvertedTogetherSerializeLikeModelsOnTheirOwn(Closure $models): void
    {
        $alone = array_map(fn (Model $model) => $model->toArray(), $models());

        // The comparison is only worth something while the collection converts these models itself.
        $this->assertSame($alone, SerializationPass::run(fn (SerializationPass $pass) => Model::serializeModels($models(), $pass)));
        $this->assertSame($alone, (new Collection($models()))->toArray());
        $this->assertSame($alone, (new Collection($models()))->jsonSerialize());
    }

    /**
     * Provide collections that convert their models together, each as a closure that builds its models anew.
     */
    public static function collectionsConvertedTogether(): array
    {
        $post = static fn (int $id, string $class = Post::class): Model => (new $class)->setRawAttributes([
            'id' => $id, 'title' => "post {$id}", 'views' => '12', 'published_at' => self::STORED_DATE, 'created_at' => self::STORED_DATE,
        ]);
        $author = static fn (int $id): Author => (new Author)->setRawAttributes(['id' => $id, 'name' => "author {$id}", 'updated_at' => self::STORED_DATE]);
        $account = static fn (int $id): Account => (new Account)->setRawAttributes(['id' => $id, 'active' => '1']);

        return [
            'no relations' => [static fn () => [$post(1), $post(2), $post(3)]],
            'numeric column names' => [static fn () => [(new Post)->setRawAttributes([42 => 'answer']), (new Post)->setRawAttributes([42 => 'answer'])]],
            'a visible numeric relation leading back to a later model' => [static function () {
                $post = (new Post)->setVisible([0]);
                $author = (new Author)->setVisible([0])->setRelation('0', $post);

                return [new Post, $post->setRelation('0', $author)];
            }],
            'accessors and appends' => [static fn () => [$post(1, TitledPost::class), $post(2, TitledPost::class)]],
            'a shared related model' => [static function () use ($post, $author) {
                $shared = $author(1);

                return [$post(1)->setRelation('author', $shared), $post(2)->setRelation('author', $shared), $post(3)->setRelation('author', $shared)];
            }],
            'an author loading its posts after a shared author' => [static function () use ($post, $author) {
                $shared = $author(1);
                $last = $post(3);
                $late = new LazyPostsAuthor;
                $late->post = $last;

                return [
                    $post(1)->setRelation('author', $shared),
                    $post(2)->setRelation('author', $shared),
                    $last->setRelation('author', $late),
                ];
            }],
            'two related models shared in turn' => [static function () use ($post, $author) {
                [$first, $second] = [$author(1), $author(2)];

                return [
                    $post(1)->setRelation('author', $first), $post(2)->setRelation('author', $second),
                    $post(3)->setRelation('author', $first), $post(4)->setRelation('author', $second),
                ];
            }],
            'a related model each' => [static fn () => [$post(1)->setRelation('author', $author(1)), $post(2)->setRelation('author', $author(2))]],
            'two relations of different classes' => [static fn () => [
                $post(1)->setRelation('author', $author(1))->setRelation('account', $account(1)),
                $post(2)->setRelation('author', $author(2))->setRelation('account', $account(2)),
            ]],
            'an own and a shared related model' => [static function () use ($post, $author) {
                $editor = $author(9);

                return [
                    $post(1)->setRelation('author', $author(1))->setRelation('editor', $editor),
                    $post(2)->setRelation('author', $author(2))->setRelation('editor', $editor),
                    $post(3)->setRelation('author', $author(3))->setRelation('editor', $editor),
                ];
            }],
            'a pivot each' => [static fn () => array_map(
                static fn (Model $model) => $model->setRelation('pivot', Pivot::fromRawAttributes(
                    $model,
                    ['post_id' => $model->getKey(), 'tag_id' => 5, 'created_at' => self::STORED_DATE],
                    'post_tag',
                    true,
                )),
                [$post(1), $post(2)],
            )],
            'no related model on the first' => [static fn () => [
                $post(1)->setRelation('author', null), $post(2)->setRelation('author', $author(2)), $post(3)->setRelation('author', $author(3)),
            ]],
            'no related model on any' => [static fn () => [$post(1)->setRelation('author', null), $post(2)->setRelation('author', null)]],
            'a relation only later models hold' => [static fn () => [$post(1), $post(2)->setRelation('author', $author(2))]],
            'a hidden relation' => [static fn () => [
                $post(1)->setRelation('author', $author(1))->makeHidden('author'),
                $post(2)->setRelation('author', $author(2))->makeHidden('author'),
            ]],
            'a relation one model hides' => [static fn () => [
                $post(1)->setRelation('author', $author(1))->makeHidden('author'),
                $post(2)->setRelation('author', $author(2)),
            ]],
            'a relation that is not visible' => [static fn () => [
                $post(1)->setRelation('author', $author(1))->setVisible(['id']),
                $post(2)->setRelation('author', $author(2))->setVisible(['id']),
            ]],
            'a visible relation' => [static fn () => [
                $post(1)->setRelation('author', $author(1))->setVisible(['id', 'author']),
                $post(2)->setRelation('author', $author(2))->setVisible(['id', 'author']),
            ]],
            'a related model with relations of its own on a later model' => [static fn () => [
                $post(1)->setRelation('author', $author(1)),
                $post(2)->setRelation('author', $author(2)->setRelation('account', $account(2))),
                $post(3)->setRelation('author', $author(3)),
            ]],
            'a collection in the relation of a later model' => [static fn () => [
                $post(1)->setRelation('author', $author(1)),
                $post(2)->setRelation('author', new Collection([$author(2), $author(3)])),
            ]],
            'a related model that loads a relation leading back while it is converted' => [static fn () => array_map(static function (int $id) use ($post): Model {
                $model = $post($id);
                $author = (new LazyPostsAuthor)->setRawAttributes(['id' => $id]);
                $author->post = $model;

                return $model->setRelation('author', $author);
            }, [1, 2])],
            'a relation loaded while the attributes convert' => [static fn () => [$post(1, LazyAuthorPost::class), $post(2, LazyAuthorPost::class)]],
            'a relation loaded while the attributes convert that leads back' => [static function () use ($post, $author) {
                return array_map(static function (int $id) use ($post, $author): Model {
                    $model = $post($id, LazyAuthorPost::class);
                    $model->lazyAuthor = $author($id)->setRelation('posts', new Collection([$model]));

                    return $model;
                }, [1, 2]);
            }],
        ];
    }

    /**
     * @param Closure(): non-empty-list<mixed> $items
     */
    #[DataProvider('collectionsConvertedOneByOne')]
    public function testOtherCollectionsLeaveEachModelToConvertItself(Closure $items): void
    {
        $alone = array_map(fn (mixed $item) => $item instanceof Model ? $item->toArray() : $item, $items());

        $this->assertNull(SerializationPass::run(fn (SerializationPass $pass) => Model::serializeModels($items(), $pass)));
        $this->assertSame($alone, (new Collection($items()))->toArray());
        $this->assertSame($alone, (new Collection($items()))->jsonSerialize());
    }

    /**
     * Provide collections whose models each convert themselves, each as a closure that builds its items anew.
     */
    public static function collectionsConvertedOneByOne(): array
    {
        $post = static fn (int $id): Post => (new Post)->setRawAttributes(['id' => $id, 'created_at' => self::STORED_DATE]);
        $author = static fn (int $id): Author => (new Author)->setRawAttributes(['id' => $id]);

        return [
            'a first item that is not a model' => [static fn () => ['text', $post(1)]],
            'a later item that is not a model' => [static fn () => [$post(1), 'text']],
            'models of two classes' => [static fn () => [$post(1), $author(2)]],
            'child collections' => [static fn () => [
                $post(1)->setRelation('comments', new Collection([$post(3), $post(4)])),
                $post(2)->setRelation('comments', new Collection),
            ]],
            'related models with relations of their own' => [static fn () => [
                $post(1)->setRelation('author', $author(1)->setRelation('account', $author(3))),
                $post(2)->setRelation('author', $author(2)->setRelation('account', $author(4))),
            ]],
        ];
    }

    public function testAModelClassThatCustomizesASkippedMethodHasItCalled(): void
    {
        $models = [
            'toArray' => [2, new class extends Post {
                public static int $calls = 0;

                public function toArray(): array
                {
                    ++self::$calls;

                    return parent::toArray();
                }
            }],
            'jsonSerialize' => [2, new class extends Post {
                public static int $calls = 0;

                public function jsonSerialize(): mixed
                {
                    ++self::$calls;

                    return parent::jsonSerialize();
                }
            }],
            'relationsToArray' => [2, new class extends Post {
                public static int $calls = 0;

                public function relationsToArray(): array
                {
                    ++self::$calls;

                    return parent::relationsToArray();
                }
            }],
            'getArrayableRelations' => [2, new class extends Post {
                public static int $calls = 0;

                protected function getArrayableRelations(): array
                {
                    ++self::$calls;

                    return parent::getArrayableRelations();
                }
            }],
            // Once for the attributes and once for the relations of each model.
            'getArrayableItems' => [4, new class extends Post {
                public static int $calls = 0;

                protected function getArrayableItems(array $values): array
                {
                    ++self::$calls;

                    return parent::getArrayableItems($values);
                }
            }],
            'withoutRecursion' => [2, new class extends Post {
                public static int $calls = 0;

                protected function withoutRecursion(callable $callback, mixed $default = null): mixed
                {
                    ++self::$calls;

                    return parent::withoutRecursion($callback, $default);
                }
            }],
        ];

        // The models hold no relations, so a method here is only reached because its class keeps the model's own conversion.
        $attributes = ['id' => '7', 'views' => '12', 'created_at' => self::STORED_DATE];
        $expected = (new Post)->setRawAttributes($attributes)->toArray();

        foreach ($models as $method => [$calls, $model]) {
            $collection = new Collection([
                (new ($model::class))->setRawAttributes($attributes),
                (new ($model::class))->setRawAttributes($attributes),
            ]);
            $model::$calls = 0;

            $this->assertSame([$expected, $expected], $method === 'jsonSerialize' ? $collection->jsonSerialize() : $collection->toArray(), $method);
            $this->assertSame($calls, $model::$calls, $method);
        }
    }

    public function testNumericLoadedRelationNamesSurviveSerializationAndAutoloading(): void
    {
        $author = (new Author)->setRawAttributes(['id' => 42]);
        $post = (new Post)->setRelation('2024', $author);
        $post->withRelationshipAutoloading();

        $this->assertTrue($author->hasRelationAutoloadCallback());
        $this->assertSame([], $post->getQueueableRelations());
        $this->assertSame([2024 => ['id' => 42]], $post->relationsToArray());
        $expected = [['id' => 42]];
        $this->assertSame($expected, $post->toArray());
        $this->assertSame([$expected, $expected], (new Collection([$post, clone $post]))->toArray());
    }

    public function testRelationsAModelLeavesOutAreNotConverted(): void
    {
        $conversions = 0;
        $author = function () use (&$conversions): ObservedModel {
            $author = new ObservedModel;
            $author->whenSerialized = function () use (&$conversions): void {
                ++$conversions;
            };

            return $author;
        };
        $post = fn (string $class = Post::class, string $relation = 'author'): Model => (new $class)->setRawAttributes(['id' => 1])->setRelation($relation, $author());

        $collections = [
            'hidden' => [$post()->makeHidden('author'), $post()->makeHidden('author')],
            // PHP keeps a numeric relation name as an integer key.
            'hidden under a numeric name' => [$post(relation: '0')->makeHidden('0'), $post(relation: '0')->makeHidden('0')],
            'hidden by an integer key' => [$post(relation: '0')->setHidden([0]), $post(relation: '0')->setHidden([0])],
            'not visible' => [$post()->setVisible(['id']), $post()->setVisible(['id'])],
            'hidden by the class' => [$post(HidesAuthorPost::class), $post(HidesAuthorPost::class)],
            'not visible by the class' => [$post(ShowsIdPost::class), $post(ShowsIdPost::class)],
        ];

        foreach ($collections as $name => $models) {
            $this->assertSame([['id' => 1], ['id' => 1]], (new Collection($models))->toArray(), $name);
            $this->assertSame(0, $conversions, $name);
        }
    }

    public function testRelatedModelsAreConvertedOnceAndBeforeTheirParents(): void
    {
        $converted = [];
        $model = function (string $name) use (&$converted): ObservedModel {
            $model = new ObservedModel;
            $model->whenSerialized = function () use (&$converted, $name): void {
                $converted[] = $name;
            };

            return $model;
        };
        $posts = function () use ($model): Collection {
            [$first, $second] = [$model('first author'), $model('second author')];

            return new Collection([
                $model('post without an author')->setRelation('author', null)->setRelation('editor', null),
                $model('first post')->setRelation('author', $first)->setRelation('editor', $first),
                $model('second post')->setRelation('author', $second)->setRelation('editor', $second),
                $model('third post')->setRelation('author', $model('third author')->setRelation('account', $model('account'))),
            ]);
        };

        // The third author holds a relation of its own, so it is converted inside its post, under that post's guard.
        $expected = [
            'first author', 'second author', 'post without an author', 'first post', 'second post', 'third post', 'third author', 'account',
        ];

        $posts()->toArray();
        $this->assertSame($expected, $converted);

        $converted = [];
        $posts()->jsonSerialize();
        $this->assertSame($expected, $converted);

        // A later collection of the same pass is converted the same way.
        $converted = [];
        SerializationPass::run(fn () => [$posts()->toArray(), $posts()->toArray()]);
        $this->assertSame([...$expected, ...$expected], $converted);
    }

    public function testAttributesThatLoadARelationAreConvertedOnce(): void
    {
        $conversions = 0;
        $model = function () use (&$conversions): ObservedModel {
            $model = new ObservedModel;
            $model->whenSerialized = function () use (&$conversions, $model): void {
                ++$conversions;
                $model->setRelation('author', new Author);
            };

            return $model;
        };

        $model()->toArray();
        $this->assertSame(1, $conversions);

        (new Collection([$model(), $model()]))->toArray();
        $this->assertSame(3, $conversions);
    }

    public function testAttributesThatConvertACollectionLeadingBackToTheirModelAreNotConvertedWithoutEnd(): void
    {
        $posts = [(new Post)->setRawAttributes(['id' => 1]), (new Post)->setRawAttributes(['id' => 2])];

        foreach ($posts as $post) {
            $post->setRelation('author', $author = new SummarizingModel);
            $author->summarized = $posts;
        }

        $this->assertSame([1, 2], array_column((new Collection($posts))->toArray(), 'id'));

        $models = [(new SummarizingModel)->setRawAttributes(['id' => 1]), (new SummarizingModel)->setRawAttributes(['id' => 2])];

        foreach ($models as $model) {
            $model->summarized = [
                (new Post)->setRawAttributes(['id' => 8])->setRelation('owner', $model),
                (new Post)->setRawAttributes(['id' => 9])->setRelation('owner', $model),
            ];
        }

        $this->assertSame([1, 2], array_column((new Collection($models))->toArray(), 'id'));

        // The walk stops at the second post, so the third post's author is converted inside its post.
        $posts = [
            (new Post)->setRawAttributes(['id' => 1])->setRelation('author', new Author),
            (new Post)->setRawAttributes(['id' => 2])->setRelation('author', (new Author)->setRelation('account', new Account)),
            (new Post)->setRawAttributes(['id' => 3])->setRelation('author', $author = new SummarizingModel),
        ];
        $author->summarized = $posts;

        $this->assertSame([1, 2, 3], array_column((new Collection($posts))->toArray(), 'id'));
    }

    public function testACollectionClassThatCustomizesASkippedMethodHasItCalled(): void
    {
        $models = fn () => [(new Post)->setRawAttributes(['id' => 1]), (new Post)->setRawAttributes(['id' => 2])];

        $collections = [
            '__construct' => new class($models()) extends Collection {
                public static int $calls = 0;

                public function __construct(mixed $items = [])
                {
                    ++self::$calls;

                    parent::__construct($items);
                }
            },
            'all' => new class($models()) extends Collection {
                public static int $calls = 0;

                public function all(): array
                {
                    ++self::$calls;

                    return parent::all();
                }
            },
            'contains' => new class($models()) extends Collection {
                public static int $calls = 0;

                public function contains(mixed $key, mixed $operator = null, mixed $value = null): bool
                {
                    ++self::$calls;

                    return parent::contains(...func_get_args());
                }
            },
            'getArrayableItems' => new class($models()) extends Collection {
                public static int $calls = 0;

                protected function getArrayableItems(mixed $items): array
                {
                    ++self::$calls;

                    return parent::getArrayableItems($items);
                }
            },
            'map' => new class($models()) extends Collection {
                public static int $calls = 0;

                public function map(callable $callback): BaseCollection
                {
                    ++self::$calls;

                    return parent::map($callback);
                }
            },
            'newInstance' => new class($models()) extends Collection {
                public static int $calls = 0;

                protected function newInstance(mixed $items = []): static
                {
                    ++self::$calls;

                    return parent::newInstance($items);
                }
            },
            'toBase' => new class($models()) extends Collection {
                public static int $calls = 0;

                public function toBase(): BaseCollection
                {
                    ++self::$calls;

                    return parent::toBase();
                }
            },
            'useAsCallable' => new class($models()) extends Collection {
                public static int $calls = 0;

                protected function useAsCallable(mixed $value): bool
                {
                    ++self::$calls;

                    return parent::useAsCallable($value);
                }
            },
        ];

        foreach ($collections as $method => $collection) {
            $collection::$calls = 0;

            $this->assertSame([['id' => 1], ['id' => 2]], $collection->toArray(), $method);
            $this->assertGreaterThan(0, $collection::$calls, $method);
        }

        // jsonSerialize() runs the models through all() alone.
        $collections['all']::$calls = 0;

        $this->assertSame([['id' => 1], ['id' => 2]], $collections['all']->jsonSerialize());
        $this->assertSame(1, $collections['all']::$calls);
    }
}

class Post extends Model
{
    protected array $casts = [
        'views' => 'int',
        'published_at' => 'datetime',
    ];
}

class TitledPost extends Post
{
    protected array $appends = ['headline'];

    /**
     * Get the title in its stored form with a marker.
     */
    public function getTitleAttribute(string $value): string
    {
        return "{$value}!";
    }

    /**
     * Get the title in capitals.
     */
    public function getHeadlineAttribute(): string
    {
        return strtoupper($this->attributes['title']);
    }
}

class LazyAuthorPost extends Post
{
    public ?Model $lazyAuthor = null;

    protected array $appends = ['author_name'];

    /**
     * Get the author's name, loading the author when needed.
     */
    public function getAuthorNameAttribute(): string
    {
        if (! $this->relationLoaded('author')) {
            $this->setRelation('author', $this->lazyAuthor ?? (new Author)->setRawAttributes(['name' => 'Taylor']));
        }

        return $this->author->name;
    }
}

class HidesAuthorPost extends Post
{
    /**
     * Get the hidden attributes for the model.
     */
    public function getHidden(): array
    {
        return ['author'];
    }
}

class ShowsIdPost extends Post
{
    /**
     * Get the visible attributes for the model.
     */
    public function getVisible(): array
    {
        return ['id'];
    }
}

class Author extends Model
{
}

class LazyPostsAuthor extends Author
{
    public ?Model $post = null;

    protected array $appends = ['post_count'];

    /**
     * Get the number of the author's posts, loading them when needed.
     */
    public function getPostCountAttribute(): int
    {
        if (! $this->relationLoaded('posts')) {
            $this->setRelation('posts', new Collection([$this->post]));
        }

        return count($this->posts);
    }
}

class Account extends Model
{
    protected array $casts = [
        'active' => 'bool',
    ];
}

class SummarizingModel extends Model
{
    /**
     * The models the summary converts, which lead back to this one.
     *
     * @var array<int, Model>
     */
    public array $summarized = [];

    public int $summaries = 0;

    protected array $appends = ['summary'];

    /**
     * Get the summarized models as arrays.
     */
    public function getSummaryAttribute(): array
    {
        if (++$this->summaries > 20) {
            throw new LogicException('The summary is converted without end.');
        }

        return (new Collection($this->summarized))->toArray();
    }
}

class ObservedModel extends Model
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
