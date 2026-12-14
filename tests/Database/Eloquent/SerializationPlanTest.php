<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\SerializationPlanTest;

use Carbon\CarbonInterface;
use DateTimeImmutable;
use DateTimeInterface;
use Hypervel\Contracts\Database\Eloquent\CastsAttributes;
use Hypervel\Database\Capsule\Manager;
use Hypervel\Database\Eloquent\Casts\AsArrayObject;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Casts\Json;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SerializationPlan;
use Hypervel\Database\Query\Grammars\SQLiteGrammar;
use Hypervel\Events\Dispatcher;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\Stringable;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use WeakReference;

use function array_column;
use function array_fill_keys;
use function array_keys;
use function array_map;
use function date_default_timezone_get;
use function date_default_timezone_set;
use function in_array;
use function is_array;
use function strtolower;
use function strtoupper;
use function ucfirst;

class SerializationPlanTest extends TestCase
{
    use InteractsWithInMemoryConnection;

    protected const string STORED_DATE = '2026-01-02 03:04:05';

    protected function setUp(): void
    {
        parent::setUp();

        $this->useInMemoryConnection();
    }

    /**
     * @param class-string<Model> $planned
     * @param class-string<Model> $general
     */
    #[DataProvider('plannedModels')]
    public function testAPlannedModelSerializesLikeTheGeneralMethods(string $planned, string $general): void
    {
        $this->assertSerializeAlike($planned, $general);

        Model::withoutTimestamps(fn () => $this->assertSerializeAlike($planned, $general));

        $timezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');

        try {
            $this->assertSerializeAlike($planned, $general);
        } finally {
            date_default_timezone_set($timezone);
        }

        // The comparison is only worth something while the two classes take different paths.
        $plans = (new ReflectionProperty(Model::class, 'serializationPlans'))->getValue();

        $this->assertInstanceOf(SerializationPlan::class, $plans[$planned]);
        $this->assertTrue($plans[$planned]->comparesCastProperties);
        $this->assertFalse($plans[$general]);
    }

    /**
     * Provide each planned model class with its twin that converts through the general methods.
     */
    public static function plannedModels(): array
    {
        return [
            'keys converted in place' => [Comment::class, GeneralComment::class],
            'general keys and appends' => [Post::class, GeneralPost::class],
            'visible keys' => [VisiblePost::class, GeneralVisiblePost::class],
            'casts on the timestamp columns' => [DatedPost::class, GeneralDatedPost::class],
            'one timestamp column' => [CreatedOnlyPost::class, GeneralCreatedOnlyPost::class],
            'no timestamps' => [UndatedPost::class, GeneralUndatedPost::class],
            'a UUID key' => [UuidPost::class, GeneralUuidPost::class],
            'its own date format' => [DayFirstPost::class, GeneralDayFirstPost::class],
            'its own date serialization' => [SlashDatedPost::class, GeneralSlashDatedPost::class],
        ];
    }

    public function testAClassThatCustomizesASkippedMethodHasItCalled(): void
    {
        $models = [
            'getArrayableAttributes' => new class extends Comment {
                public int $calls = 0;

                protected function getArrayableAttributes(): array
                {
                    ++$this->calls;

                    return parent::getArrayableAttributes();
                }
            },
            'getArrayableItems' => new class extends Comment {
                public int $calls = 0;

                protected function getArrayableItems(array $values): array
                {
                    ++$this->calls;

                    return parent::getArrayableItems($values);
                }
            },
            'getAttributes' => new class extends Comment {
                public int $calls = 0;

                public function getAttributes(): array
                {
                    ++$this->calls;

                    return parent::getAttributes();
                }
            },
            'mergeAttributesFromCachedCasts' => new class extends Comment {
                public int $calls = 0;

                protected function mergeAttributesFromCachedCasts(): void
                {
                    ++$this->calls;

                    parent::mergeAttributesFromCachedCasts();
                }
            },
            'mergeAttributesFromClassCasts' => new class extends Comment {
                public int $calls = 0;

                protected function mergeAttributesFromClassCasts(): void
                {
                    ++$this->calls;

                    parent::mergeAttributesFromClassCasts();
                }
            },
            'mergeAttributesFromAttributeCasts' => new class extends Comment {
                public int $calls = 0;

                protected function mergeAttributesFromAttributeCasts(): void
                {
                    ++$this->calls;

                    parent::mergeAttributesFromAttributeCasts();
                }
            },
            'getHidden' => new class extends Comment {
                public int $calls = 0;

                public function getHidden(): array
                {
                    ++$this->calls;

                    return parent::getHidden();
                }
            },
            'getVisible' => new class extends Comment {
                public int $calls = 0;

                public function getVisible(): array
                {
                    ++$this->calls;

                    return parent::getVisible();
                }
            },
            'getDates' => new class extends Comment {
                public int $calls = 0;

                public function getDates(): array
                {
                    ++$this->calls;

                    return parent::getDates();
                }
            },
            'usesTimestamps' => new class extends Comment {
                public int $calls = 0;

                public function usesTimestamps(): bool
                {
                    ++$this->calls;

                    return parent::usesTimestamps();
                }
            },
            'getCreatedAtColumn' => new class extends Comment {
                public int $calls = 0;

                public function getCreatedAtColumn(): ?string
                {
                    ++$this->calls;

                    return parent::getCreatedAtColumn();
                }
            },
            'getUpdatedAtColumn' => new class extends Comment {
                public int $calls = 0;

                public function getUpdatedAtColumn(): ?string
                {
                    ++$this->calls;

                    return parent::getUpdatedAtColumn();
                }
            },
            'getMutatedAttributes' => new class extends Comment {
                public int $calls = 0;

                public function getMutatedAttributes(): array
                {
                    ++$this->calls;

                    return parent::getMutatedAttributes();
                }
            },
            'addDateAttributesToArray' => new class extends Comment {
                public int $calls = 0;

                protected function addDateAttributesToArray(array $attributes): array
                {
                    ++$this->calls;

                    return parent::addDateAttributesToArray($attributes);
                }
            },
            'addMutatedAttributesToArray' => new class extends Comment {
                public int $calls = 0;

                protected function addMutatedAttributesToArray(array $attributes, array $mutatedAttributes): array
                {
                    ++$this->calls;

                    return parent::addMutatedAttributesToArray($attributes, $mutatedAttributes);
                }
            },
            'addCastAttributesToArray' => new class extends Comment {
                public int $calls = 0;

                protected function addCastAttributesToArray(array $attributes, array $mutatedAttributes): array
                {
                    ++$this->calls;

                    return parent::addCastAttributesToArray($attributes, $mutatedAttributes);
                }
            },
            'getArrayableAppends' => new class extends Comment {
                public int $calls = 0;

                protected function getArrayableAppends(): array
                {
                    ++$this->calls;

                    return parent::getArrayableAppends();
                }
            },
            'castAttribute' => new class extends Comment {
                public int $calls = 0;

                protected function castAttribute(string $key, mixed $value): mixed
                {
                    ++$this->calls;

                    return parent::castAttribute($key, $value);
                }
            },
            'serializeDate' => new class extends Comment {
                public int $calls = 0;

                protected function serializeDate(DateTimeInterface $date): string
                {
                    ++$this->calls;

                    return parent::serializeDate($date);
                }
            },
            'relationsToArray' => new class extends Comment {
                public int $calls = 0;

                public function relationsToArray(): array
                {
                    ++$this->calls;

                    return parent::relationsToArray();
                }
            },
            'getArrayableRelations' => new class extends Comment {
                public int $calls = 0;

                protected function getArrayableRelations(): array
                {
                    ++$this->calls;

                    return parent::getArrayableRelations();
                }
            },
            'withoutRecursion' => new class extends Comment {
                public int $calls = 0;

                protected function withoutRecursion(callable $callback, mixed $default = null): mixed
                {
                    ++$this->calls;

                    return parent::withoutRecursion($callback, $default);
                }
            },
        ];

        // None of these keys needs a general method or the date parser, and the comment has no relations,
        // so a method here is only reached because the class that overrides it is kept off the shortcuts.
        $attributes = ['id' => '7', 'votes' => '12', 'published_at' => self::STORED_DATE, 'created_at' => self::STORED_DATE];
        $comment = (new Comment)->setConnection('default')->setRawAttributes($attributes);
        $expected = $comment->toArray();

        foreach ($models as $method => $model) {
            $model->setConnection('default')->setRawAttributes($attributes);
            $model->calls = 0;

            // The comment goes first, so the collection already holds its answers when the model is converted.
            $this->assertSame([$expected, $expected], (new Collection([$comment, $model]))->toArray(), $method);
            $this->assertGreaterThan(0, $model->calls, $method);
        }

        // The relation step asks for its items too, also when the model has no relations.
        $models['getArrayableItems']->calls = 0;
        $models['getArrayableItems']->toArray();

        $this->assertSame(2, $models['getArrayableItems']->calls);
    }

    public function testAModelWhoseSettingsChangedSerializesLikeTheGeneralMethods(): void
    {
        $changes = [
            'hidden' => [Comment::class, GeneralComment::class, fn (Model $model) => $model->makeHidden('votes')],
            'a hidden key with a cast made visible' => [Post::class, GeneralPost::class, fn (Model $model) => $model->makeVisible('secret')],
            'visible' => [Comment::class, GeneralComment::class, fn (Model $model) => $model->setVisible(['votes'])],
            'appends' => [Comment::class, GeneralComment::class, fn (Model $model) => $model->append('initials')],
            'a hidden append' => [Post::class, GeneralPost::class, fn (Model $model) => $model->makeHidden('summary')],
            'an append that is not visible' => [Post::class, GeneralPost::class, fn (Model $model) => $model->setVisible(['title'])],
            'date format' => [Comment::class, GeneralComment::class, fn (Model $model) => $model->setDateFormat('Y-d-m H:i:s')],
            'timestamps turned off' => [Comment::class, GeneralComment::class, fn (Model $model) => $model->timestamps = false],
            'timestamps turned on' => [UndatedPost::class, GeneralUndatedPost::class, fn (Model $model) => $model->timestamps = true],
            'casts' => [Comment::class, GeneralComment::class, fn (Model $model) => $model->mergeCasts(['votes' => 'string'])],
            'incrementing' => [Comment::class, GeneralComment::class, fn (Model $model) => $model->incrementing = false],
            'key name' => [Comment::class, GeneralComment::class, fn (Model $model) => $model->setKeyName('code')],
            'key type' => [Comment::class, GeneralComment::class, fn (Model $model) => $model->setKeyType('string')],
            'unique ids' => [UuidPost::class, GeneralUuidPost::class, fn (Model $model) => $model->usesUniqueIds = false],
            'casts a class merges its own way' => [FlaggedPost::class, GeneralFlaggedPost::class, fn (Model $model) => $model->countsVotes = true],
        ];

        $attributes = ['id' => '7', 'code' => '8', 'votes' => '12', 'title' => 'first post', 'secret' => 'hunter2', 'created_at' => self::STORED_DATE];

        foreach ($changes as $setting => [$planned, $general, $change]) {
            $unchanged = (new $planned)->setConnection('default')->setRawAttributes($attributes);
            $changed = (new $planned)->setConnection('default')->setRawAttributes($attributes);
            $twin = (new $general)->setConnection('default')->setRawAttributes($attributes);
            $change($changed);
            $change($twin);

            $this->assertSame($twin->toArray(), $changed->toArray(), $setting);
            $this->assertNotSame($unchanged->toArray(), $changed->toArray(), $setting);

            // Within a collection the unchanged model goes first, so the changed one finds its answers there.
            $this->assertSame(
                (new Collection([$unchanged, $twin]))->toArray(),
                (new Collection([$unchanged, $changed]))->toArray(),
                $setting,
            );
        }
    }

    public function testCustomCastsAreReadOnlyFromTheModelBeingConverted(): void
    {
        $model = new class extends Model {
            public string $column;

            /**
             * Cast the column chosen for this row.
             */
            public function getCasts(): array
            {
                return [$this->column => 'int'];
            }
        };
        $model->column = 'votes';
        $model->setRawAttributes(['votes' => '12', 'rank' => '3']);
        $other = clone $model;
        $other->column = 'rank';

        $this->assertSame([
            ['votes' => 12, 'rank' => '3'],
            ['votes' => '12', 'rank' => 3],
        ], (new Collection([$model, $other]))->toArray());
    }

    public function testCustomEncryptionChecksApplyToPrimitiveCasts(): void
    {
        $model = new class extends Model {
            protected array $casts = ['payload' => 'string'];

            /**
             * Treat the payload as encrypted while keeping its string cast.
             */
            public function hasCast(string $key, array|string|null $types = null): bool
            {
                return ($key === 'payload' && is_array($types) && in_array('encrypted', $types, true))
                    || parent::hasCast($key, $types);
            }

            /**
             * Decode the stored payload.
             */
            public function fromEncryptedString(string $value): string
            {
                return 'decoded ' . $value;
            }
        };
        $model->setRawAttributes(['payload' => 'message']);

        $this->assertSame('decoded message', $model->payload);
        $this->assertSame(['payload' => 'decoded message'], $model->toArray());
    }

    public function testFloatAndJsonCastsKeepTheirOutputTypes(): void
    {
        $casts = [
            'high' => 'float', 'low' => 'real', 'unknown' => 'double', 'missing' => 'float',
            'settings' => 'array', 'tags' => 'json:unicode', 'options' => 'object', 'empty' => 'collection', 'none' => 'collection',
        ];
        $row = [
            'high' => 'Infinity', 'low' => '-Infinity', 'unknown' => 'NaN', 'missing' => null,
            'settings' => 3, 'tags' => '["café"]', 'options' => '{"public":true}', 'empty' => '', 'none' => null,
        ];

        foreach ([Comment::class, GeneralComment::class] as $class) {
            $values = (new $class)->mergeCasts($casts)->setRawAttributes($row)->toArray();
            $this->assertSame(INF, $values['high']);
            $this->assertSame(-INF, $values['low']);
            $this->assertNan($values['unknown']);
            $this->assertNull($values['missing']);
            $this->assertSame(3, $values['settings']);
            $this->assertSame(['café'], $values['tags']);
            $this->assertTrue($values['options']->public);
            $this->assertSame([], $values['empty']);
            $this->assertNull($values['none']);
        }
    }

    public function testCustomDecodingRunsInCastOrderAndConvertsArrayableResults(): void
    {
        $calls = [];
        Json::decodeUsing(function (string $value, bool $associative) use (&$calls): BaseCollection {
            $calls[] = $value;

            return new BaseCollection([$associative]);
        });

        $model = (new Comment)->mergeCasts(['first' => 'json', 'second' => 'object', 'third' => 'array'])
            ->setRawAttributes(['second' => '{}', 'third' => null, 'first' => '[]']);

        $this->assertSame(['second' => [false], 'third' => null, 'first' => [true]], $model->toArray());
        $this->assertSame(['[]', '{}'], $calls);
    }

    public function testPivotsInOneCollectionUseTheirOwnTimestampColumns(): void
    {
        $relation = (new Post)->belongsToMany(Comment::class, relation: 'comments');
        $row = ['joined_at' => self::STORED_DATE];
        $dated = (clone $relation)->withTimestamps('joined_at', false)->newExistingPivot($row);
        $plain = $relation->withTimestamps(false, false)->newExistingPivot($row);
        $models = new Collection([$dated, $plain]);

        $this->assertSame([['joined_at' => '2026-01-02T03:04:05.000000Z'], $row], $models->toArray());
        $this->assertSame([$row, $row], Model::withoutTimestamps(fn () => $models->toArray()));
    }

    public function testModelsOfOneClassWithDifferentCastsEachSerializeByTheirOwn(): void
    {
        $make = fn (string $class) => new Collection(array_map(
            fn (array $casts) => (new $class)->mergeCasts($casts)->setRawAttributes(['votes' => '12']),
            [[], ['votes' => 'string'], ['votes' => 'bool'], ['votes' => 'string'], [], ['votes' => 'bool']],
        ));

        $comments = $make(Comment::class)->toArray();

        $this->assertSame([12, '12', true, '12', 12, true], array_column($comments, 'votes'));
        $this->assertSame($make(GeneralComment::class)->toArray(), $comments);
    }

    public function testChangingAnEarlierCastReferenceCannotChangeAnotherModelsPlan(): void
    {
        $cast = 'string';
        $first = (new Comment)->mergeCasts(['votes' => &$cast])->setRawAttributes(['votes' => '12']);
        $this->assertSame(['votes' => '12'], $first->toArray());

        $cast = 'bool';
        $second = (new Comment)->mergeCasts(['votes' => 'bool'])->setRawAttributes(['votes' => '12']);
        $this->assertSame(['votes' => true], $second->toArray());
    }

    public function testTheClassPlanKeepsItsOriginalCastsAndVisibilityWhenReferencesChange(): void
    {
        $model = new class extends Model {
            public static string $cast = 'int';

            public static string $excluded = 'email';

            public static string $included = 'title';

            public function __construct(array $attributes = [])
            {
                parent::__construct($attributes);
                $this->mergeCasts(['votes' => &self::$cast]);
                $this->setHidden([&self::$excluded]);
                $this->setVisible(['votes', 'email', 'phone', &self::$included]);
            }
        };
        $row = ['votes' => '12', 'title' => 'Post', 'email' => 'a@example.com', 'phone' => '123', 'name' => 'Alex'];
        $this->assertSame(['votes' => 12, 'title' => 'Post', 'phone' => '123'], $model->setRawAttributes($row)->toArray());

        $model::$cast = 'bool';
        $model::$excluded = 'phone';
        $model::$included = 'name';

        $this->assertSame(
            ['votes' => true, 'email' => 'a@example.com', 'name' => 'Alex'],
            (new $model)->setRawAttributes($row)->toArray(),
        );
    }

    public function testAPlanForChangedCastsIsReleasedWhenAnotherReplacesIt(): void
    {
        $convert = fn (string $cast) => (new Comment)->mergeCasts(['votes' => $cast])->setRawAttributes(['votes' => '12'])->toArray();

        $convert('string');
        $plan = (new ReflectionProperty(Model::class, 'serializationPlans'))->getValue()[Comment::class];
        $first = WeakReference::create((new ReflectionProperty($plan, 'variant'))->getValue($plan));

        $convert('bool');

        $this->assertNull($first->get());
    }

    public function testACachedCastIsWrittenBackBeforeAPlannedModelIsConverted(): void
    {
        foreach ([Comment::class, GeneralComment::class] as $class) {
            $comment = (new $class)->setRawAttributes(['line_one' => 'old street', 'line_two' => 'old town']);
            $comment->address->lineOne = 'new street';

            $this->assertSame(['line_one' => 'new street', 'line_two' => 'old town'], $comment->toArray());

            $comment = (new $class)->setRawAttributes(['line_one' => 'old street', 'line_two' => 'old town']);
            $comment->location->lineTwo = 'new town';

            $this->assertSame(['line_one' => 'old street', 'line_two' => 'new town'], $comment->toArray());
        }
    }

    public function testAModelConvertedWhileItsClassBootsConvertsThroughTheGeneralMethods(): void
    {
        Model::setEventDispatcher($events = new Dispatcher);

        $whileBooting = null;
        $events->listen('eloquent.booting: ' . BootingComment::class, function (BootingComment $comment) use (&$whileBooting) {
            $whileBooting = $comment->setRawAttributes(['votes' => '12'])->toArray();
        });

        $comment = new BootingComment;

        $this->assertSame(['votes' => 12], $whileBooting);
        $this->assertSame(['votes' => 3], $comment->setRawAttributes(['votes' => '3'])->toArray());
        $this->assertInstanceOf(
            SerializationPlan::class,
            (new ReflectionProperty(Model::class, 'serializationPlans'))->getValue()[BootingComment::class],
        );
    }

    public function testAModelThatConvertsItselfWhileItIsBuiltIsBuiltOnceForItsPlan(): void
    {
        SnapshotComment::$constructions = 0;

        $comment = new SnapshotComment(['votes' => '3']);

        $this->assertSame(['votes' => 3], $comment->snapshot);
        $this->assertSame(2, SnapshotComment::$constructions);
        $this->assertInstanceOf(
            SerializationPlan::class,
            (new ReflectionProperty(Model::class, 'serializationPlans'))->getValue()[SnapshotComment::class],
        );
    }

    public function testAccessorsAreFoundOnTheModelBeingConverted(): void
    {
        $comment = (new TitledComment)->setRawAttributes(['title' => 'first'], true);

        $this->assertSame(['title' => 'first', 'heading' => 'FIRST'], $comment->toArray());
        $this->assertInstanceOf(
            SerializationPlan::class,
            (new ReflectionProperty(Model::class, 'serializationPlans'))->getValue()[TitledComment::class],
        );
    }

    public function testRecachingTheAccessorsOfAClassDropsItsPlan(): void
    {
        $attributes = ['first_name' => 'taylor', 'firstName' => 'otwell'];

        $this->assertSame(['first_name' => 'TAYLOR', 'firstName' => 'otwell'], (new Person)->setRawAttributes($attributes)->toArray());

        Model::$snakeAttributes = false;
        Person::cacheMutatedAttributes(Person::class);

        $this->assertSame(['first_name' => 'taylor', 'firstName' => 'OTWELL'], (new Person)->setRawAttributes($attributes)->toArray());
    }

    public function testAModelThatCannotBeBuiltWithoutArgumentsConvertsThroughTheGeneralMethods(): void
    {
        $this->assertSame(['votes' => 3], (new NamedComment('first'))->setRawAttributes(['votes' => '3'])->toArray());
        $this->assertSame(['votes' => 3], FactoryComment::make()->setRawAttributes(['votes' => '3'])->toArray());
    }

    public function testModelsInACollectionFollowTheConnectionTheirOwnMethodNames(): void
    {
        $this->useDayFirstConnection();

        $comments = new Collection(array_map(
            fn (?string $route) => (new RoutedComment)->setConnection('default')->route($route)->setRawAttributes(['created_at' => '2026-02-01 00:00:00']),
            [null, 'day_first', null, 'day_first'],
        ));

        $this->assertSame([
            ['created_at' => '2026-02-01T00:00:00.000000Z'],
            ['created_at' => '2026-01-02T00:00:00.000000Z'],
            ['created_at' => '2026-02-01T00:00:00.000000Z'],
            ['created_at' => '2026-01-02T00:00:00.000000Z'],
        ], $comments->toArray());
    }

    public function testModelsInACollectionFollowAConnectionNamedByAnEnum(): void
    {
        $this->useDayFirstConnection();

        $comments = new Collection(array_map(
            fn (ConnectionName|string $connection) => (new Comment)->setConnection($connection)->setRawAttributes(['created_at' => '2026-02-01 00:00:00']),
            ['default', ConnectionName::DayFirst, 'day_first'],
        ));

        $this->assertSame([
            ['created_at' => '2026-02-01T00:00:00.000000Z'],
            ['created_at' => '2026-01-02T00:00:00.000000Z'],
            ['created_at' => '2026-01-02T00:00:00.000000Z'],
        ], $comments->toArray());
    }

    public function testCustomDateCastsRunAfterAccessorsEvenForDynamicTimestamps(): void
    {
        $model = new class extends Model {
            public array $steps = [];

            public function getDates(): array
            {
                return ['published_at'];
            }

            public function getTitleAttribute(string $value): string
            {
                $this->steps[] = 'title';

                return $value;
            }

            protected function serializeDate(DateTimeInterface $date): string
            {
                $this->steps[] = 'date';

                return $date->format('Y-m-d H:i:s');
            }
        };
        $model->mergeCasts(['published_at' => 'datetime', 'archived_at' => 'immutable_datetime']);
        $model->setRawAttributes(['title' => 'Post', 'published_at' => self::STORED_DATE, 'archived_at' => self::STORED_DATE]);
        $model->toArray();

        $this->assertSame(['date', 'title', 'date', 'date'], $model->steps);
    }

    public function testAClassThatDecidesHowItsDatesSerializeIsAskedForEveryModel(): void
    {
        $comments = new Collection(array_map(
            fn () => (new DecidingComment)->setConnection('default')->setRawAttributes(['created_at' => self::STORED_DATE]),
            [1, 2, 3],
        ));

        DecidingComment::$calls = 0;
        $comments->toArray();

        $this->assertSame(3, DecidingComment::$calls);
    }

    /**
     * Add a second connection that stores dates with the day before the month.
     */
    protected function useDayFirstConnection(): void
    {
        $database = new Manager;
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'day_first');
        $database->bootEloquent();
        $connection = $database->getConnection('day_first');
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar {
            public function getDateFormat(): string
            {
                return 'Y-d-m H:i:s';
            }
        });
    }

    /**
     * Assert that the two classes convert the same rows to the same arrays, alone and within a collection.
     *
     * @param class-string<Model> $planned
     * @param class-string<Model> $general
     */
    protected function assertSerializeAlike(string $planned, string $general): void
    {
        $stored = [
            'id' => '7', 'title' => 'first post', 'slug' => 'First Post', 'votes' => '12', 'rank' => '3', 'active' => '1', 'featured' => '0',
            'label' => 42, 'score' => '9', 'published_at' => self::STORED_DATE, 'archived_at' => self::STORED_DATE, 'starts_on' => self::STORED_DATE,
            'options' => '{"a":1}', 'meta' => '{"b":2}', 'price' => '12.5', 'secret' => 'hunter2', 'created_at' => self::STORED_DATE,
            'updated_at' => self::STORED_DATE, 'extra' => 'kept',
        ];

        $rows = [
            $stored,
            array_fill_keys(array_keys($stored), null),
            // Dates in forms that need the parser, a string cast that runs code, and values the casts have to coerce.
            [
                'id' => 7, 'title' => '', 'votes' => 'abc', 'active' => 'yes', 'label' => new Stringable('text'), 'published_at' => '2026-01-02',
                'archived_at' => 1767323045, 'starts_on' => '2026-01-02', 'options' => '', 'created_at' => '2026-02-30 00:00:00',
                'updated_at' => '2026-01-02 03:04:05.123456',
            ],
            ['id' => '7', 'votes' => '12'],
        ];

        $make = fn (string $class) => array_map(fn (array $row) => (new $class)->setRawAttributes($row), $rows);
        $plannedModels = $make($planned);
        $generalModels = $make($general);

        foreach ($rows as $index => $row) {
            $this->assertSame($generalModels[$index]->toArray(), $plannedModels[$index]->toArray());
        }

        $this->assertSame((new Collection($generalModels))->toArray(), (new Collection($plannedModels))->toArray());
    }
}

trait ConvertsThroughTheGeneralMethods
{
    /**
     * Get an attribute array of all arrayable values.
     */
    protected function getArrayableItems(array $values): array
    {
        return parent::getArrayableItems($values);
    }
}

class Comment extends Model
{
    protected array $hidden = ['secret'];

    protected array $casts = [
        'votes' => 'int',
        'active' => 'bool',
        'label' => 'string',
        'published_at' => 'datetime',
        'archived_at' => 'immutable_datetime',
        'address' => AddressCast::class,
    ];

    /**
     * Get the initials, which are not stored.
     */
    public function getInitialsAttribute(): string
    {
        return 'x';
    }

    /**
     * Get the address as an accessor that keeps its object.
     */
    protected function location(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value, array $attributes) => new Address($attributes['line_one'], $attributes['line_two']),
            set: fn (Address $value) => ['line_one' => $value->lineOne, 'line_two' => $value->lineTwo],
        );
    }
}

class GeneralComment extends Comment
{
    use ConvertsThroughTheGeneralMethods;
}

class Post extends Model
{
    protected array $hidden = ['secret'];

    protected array $appends = ['summary'];

    protected array $casts = [
        'votes' => 'int',
        'rank' => 'integer',
        'active' => 'bool',
        'featured' => 'boolean',
        'label' => 'string',
        'score' => 'INT',
        'published_at' => 'datetime',
        'archived_at' => 'immutable_datetime',
        'starts_on' => 'date',
        'options' => 'array',
        'meta' => AsArrayObject::class,
        'price' => 'decimal:2',
        'secret' => 'hashed',
    ];

    /**
     * Get the title with its first letter capitalized.
     */
    public function getTitleAttribute(?string $value): string
    {
        return ucfirst((string) $value);
    }

    /**
     * Get the time of the last update with a label.
     */
    public function getUpdatedAtAttribute(?string $value): string
    {
        return "updated {$value}";
    }

    /**
     * Get the slug in lower case.
     */
    protected function slug(): Attribute
    {
        return Attribute::make(get: fn (?string $value) => strtolower((string) $value));
    }

    /**
     * Get the summary, which is not stored.
     */
    protected function summary(): Attribute
    {
        return Attribute::make(get: fn () => 'summary of ' . ($this->attributes['title'] ?? 'nothing'));
    }
}

class GeneralPost extends Post
{
    use ConvertsThroughTheGeneralMethods;
}

class VisiblePost extends Model
{
    protected array $visible = ['id', 'title', 'votes', 'published_at', 'created_at', 'options'];

    protected array $casts = [
        'votes' => 'int',
        'published_at' => 'datetime',
        'archived_at' => 'datetime',
        'options' => 'array',
        'price' => 'decimal:2',
    ];
}

class GeneralVisiblePost extends VisiblePost
{
    use ConvertsThroughTheGeneralMethods;
}

class DatedPost extends Model
{
    protected array $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'string',
    ];
}

class GeneralDatedPost extends DatedPost
{
    use ConvertsThroughTheGeneralMethods;
}

class CreatedOnlyPost extends Model
{
    public const ?string UPDATED_AT = null;
}

class GeneralCreatedOnlyPost extends CreatedOnlyPost
{
    use ConvertsThroughTheGeneralMethods;
}

class UndatedPost extends Model
{
    public bool $timestamps = false;

    protected array $casts = ['published_at' => 'datetime'];
}

class GeneralUndatedPost extends UndatedPost
{
    use ConvertsThroughTheGeneralMethods;
}

class UuidPost extends Model
{
    use HasUuids;

    protected array $casts = [
        'votes' => 'int',
        'published_at' => 'datetime',
    ];
}

class GeneralUuidPost extends UuidPost
{
    use ConvertsThroughTheGeneralMethods;
}

class DayFirstPost extends Model
{
    protected ?string $dateFormat = 'd/m/Y H:i:s';

    protected array $casts = ['published_at' => 'datetime'];
}

class GeneralDayFirstPost extends DayFirstPost
{
    use ConvertsThroughTheGeneralMethods;
}

class SlashDatedPost extends Model
{
    protected array $casts = [
        'created_at' => 'datetime',
        'published_at' => 'datetime',
        'archived_at' => 'immutable_datetime',
    ];

    /**
     * Return a timestamp as DateTime object.
     */
    protected function asDateTime(mixed $value): CarbonInterface
    {
        return parent::asDateTime($value)->toMutable();
    }

    /**
     * Prepare a date for array / JSON serialization.
     */
    protected function serializeDate(DateTimeInterface $date): string
    {
        // Day first, so a date that is serialized and parsed again changes, and shorter for a date that can be changed.
        return $date->format($date instanceof DateTimeImmutable ? 'd/m/Y H:i:s' : 'd/m/Y H:i');
    }
}

class GeneralSlashDatedPost extends SlashDatedPost
{
    use ConvertsThroughTheGeneralMethods;
}

class FlaggedPost extends Model
{
    public bool $countsVotes = false;

    /**
     * Get the attributes that should be cast.
     */
    public function getCasts(): array
    {
        return parent::getCasts() + ($this->countsVotes ? ['votes' => 'int'] : []);
    }
}

class GeneralFlaggedPost extends FlaggedPost
{
    use ConvertsThroughTheGeneralMethods;
}

class BootingComment extends Model
{
    protected array $casts = ['votes' => 'int'];
}

class SnapshotComment extends Model
{
    public static int $constructions = 0;

    /**
     * The array the comment had when it was built.
     *
     * @var array<string, mixed>
     */
    public array $snapshot = [];

    protected array $guarded = [];

    protected array $casts = ['votes' => 'int'];

    /**
     * Create a new comment that keeps the array it starts with.
     */
    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        ++static::$constructions;

        // Twice: the first conversion caches the class's accessors, which must leave a compile in progress marked.
        $this->toArray();
        $this->snapshot = $this->toArray();
    }
}

class TitledComment extends Model
{
    protected array $appends = ['heading'];

    /**
     * Get the title in upper case, read while the accessor is built and not when it is called.
     */
    protected function heading(): Attribute
    {
        $title = strtoupper($this->getRawOriginal('title'));

        return Attribute::get(fn (): string => $title);
    }
}

class Person extends Model
{
    /**
     * Get the first name in upper case.
     */
    public function getFirstNameAttribute(string $value): string
    {
        return strtoupper($value);
    }
}

class NamedComment extends Model
{
    protected array $casts = ['votes' => 'int'];

    /**
     * Create a new comment with a name.
     */
    public function __construct(public string $name, array $attributes = [])
    {
        parent::__construct($attributes);
    }
}

class FactoryComment extends Model
{
    protected array $casts = ['votes' => 'int'];

    /**
     * Create a new comment.
     */
    private function __construct()
    {
        parent::__construct();
    }

    /**
     * Make a new comment.
     */
    public static function make(): self
    {
        return new self;
    }
}

class RoutedComment extends Model
{
    protected ?string $route = null;

    /**
     * Set the connection the comment reads its date format from.
     */
    public function route(?string $route): static
    {
        $this->route = $route;

        return $this;
    }

    /**
     * Get the current connection name for the model.
     */
    public function getConnectionName(): ?string
    {
        return $this->route ?? parent::getConnectionName();
    }
}

class DecidingComment extends Model
{
    public static int $calls = 0;

    /**
     * Determine whether stored UTC timestamps serialize to the same JSON without creating date instances.
     */
    protected function serializesStoredDatesDirectly(): bool
    {
        ++static::$calls;

        return parent::serializesStoredDatesDirectly();
    }
}

enum ConnectionName: string
{
    case DayFirst = 'day_first';
}

class Address
{
    /**
     * Create a new address.
     */
    public function __construct(
        public string $lineOne,
        public string $lineTwo,
    ) {
    }
}

/**
 * @implements CastsAttributes<Address, Address>
 */
class AddressCast implements CastsAttributes
{
    /**
     * Build the address from the two columns that store it.
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): Address
    {
        return new Address($attributes['line_one'], $attributes['line_two']);
    }

    /**
     * Store the address in its two columns.
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        return ['line_one' => $value->lineOne, 'line_two' => $value->lineTwo];
    }
}
