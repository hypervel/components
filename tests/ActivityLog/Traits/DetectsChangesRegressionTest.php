<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Traits;

use ArrayObject;
use Hypervel\ActivityLog\Enums\ActivityEvent;
use Hypervel\ActivityLog\Exceptions\CouldNotLogActivity;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Models\Concerns\LogsActivity;
use Hypervel\ActivityLog\Support\ChangeDetector;
use Hypervel\ActivityLog\Support\LogOptions;
use Hypervel\Contracts\Database\Eloquent\CastsAttributes;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\Eloquent\Casts\AsCollection;
use Hypervel\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Hypervel\Database\Eloquent\Casts\AsEnumArrayObject;
use Hypervel\Database\Eloquent\Casts\AsEnumCollection;
use Hypervel\Database\Eloquent\Casts\Attribute;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Fluent;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\ActivityLog\Enums\NonBackedEnum;
use Hypervel\Tests\ActivityLog\Enums\StringBackedEnum;
use Hypervel\Tests\ActivityLog\Models\Article;
use Hypervel\Tests\ActivityLog\Models\User;
use Hypervel\Tests\ActivityLog\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_filter;
use function array_key_exists;
use function array_values;
use function json_decode;
use function json_encode;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtolower;

class DetectsChangesRegressionTest extends TestCase
{
    #[WithConfig('app.sensitive_fields', ['pin'])]
    public function testAutomaticSelectionsExcludeCredentialsWhileExplicitSelectionsRemainAuditable(): void
    {
        $article = new class extends Article {
            use LogsActivity;

            protected array $fillable = ['password', 'name', 'profile->pin', 'app->key'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logFillable()->logUnguarded()->logOnly(['*', 'api_key']);
            }
        };

        $article->setRawAttributes(['name' => 'Example', 'password' => 'secret', 'pin' => '1234', 'signature' => 'signed', 'api_key' => 'chosen']);

        $this->assertSame(['name', 'app->key', 'signature', 'api_key'], $article->attributesToBeLogged());
    }

    public function testCreateAndUpdateUseEventSnapshotsWithoutSelectingTheSubject(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['name', 'text']);
            }
        };

        $connection = $articleClass->getConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $article = $articleClass::query()->create([
                'name' => 'original',
                'text' => 'before',
            ]);
            $createQueries = $connection->getQueryLog();

            $connection->flushQueryLog();
            $article->update([
                'name' => 'updated',
                'text' => 'after',
            ]);
            $updateQueries = $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $subjectSelects = static fn (array $queries): array => array_values(array_filter(
            $queries,
            static fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select')
                && str_contains(strtolower($query['query']), 'articles'),
        ));

        $this->assertSame([], $subjectSelects($createQueries));
        $this->assertSame([], $subjectSelects($updateQueries));
        $this->assertSame([
            'attributes' => [
                'name' => 'updated',
                'text' => 'after',
            ],
            'old' => [
                'name' => 'original',
                'text' => 'before',
            ],
        ], $this->getLastActivity()?->attribute_changes?->toArray());
    }

    public function testRefreshBeforeLoggingRequiresAnExistingWriteTransaction(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public bool $refreshActivity = false;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                $options = LogOptions::defaults()->logOnly(['name']);

                return $this->refreshActivity
                    ? $options->refreshBeforeLogging()
                    : $options;
            }
        };

        $article = $articleClass::query()->create(['name' => 'original']);
        $article->refreshActivity = true;
        $article->setAttribute('name', 'updated');

        $this->expectException(CouldNotLogActivity::class);
        $this->expectExceptionMessage(
            'Refreshing [' . $article::class . '] before activity logging requires an active transaction. '
            . 'Use saveOrFail() for saves, or wrap the write, including restore(), in DB::transaction().',
        );

        $article->save();
    }

    public function testRefreshBeforeLoggingSelectsTheSubjectExactlyOnceInsideTheWriteTransaction(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public bool $refreshActivity = false;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                $options = LogOptions::defaults()->logOnly(['name']);

                return $this->refreshActivity
                    ? $options->refreshBeforeLogging()
                    : $options;
            }
        };

        $article = $articleClass::query()->create(['name' => 'original']);
        $article->refreshActivity = true;
        $article->setAttribute('name', 'updated');
        $connection = $article->getConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $connection->transaction(static fn (): bool => $article->save());
            $queries = $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $subjectSelects = array_values(array_filter(
            $queries,
            static fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select')
                && str_contains(strtolower($query['query']), 'articles'),
        ));

        $this->assertCount(1, $subjectSelects);
        $this->assertSame([
            'attributes' => ['name' => 'updated'],
            'old' => ['name' => 'original'],
        ], $this->getLastActivity()?->attribute_changes?->toArray());
    }

    public function testOldSnapshotPreservesRuntimeConnectionAndTableSettings(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['name', 'runtime_context']);
            }

            /**
             * Get the runtime persistence target used by this instance.
             */
            public function getRuntimeContextAttribute(): string
            {
                return $this->getConnectionName() . ':' . $this->getTable();
            }
        };

        $article = new $articleClass;
        $article->setConnection('sqlite');
        $article->setTable('articles');
        $article->setAttribute('name', 'original');
        $article->save();

        $article->setAttribute('name', 'updated');
        $article->save();

        $this->assertSame([
            'attributes' => [
                'name' => 'updated',
                'runtime_context' => 'sqlite:articles',
            ],
            'old' => [
                'name' => 'original',
                'runtime_context' => 'sqlite:articles',
            ],
        ], $this->getLastActivity()?->attribute_changes?->toArray());
    }

    #[DataProvider('cachedClassCastProviders')]
    public function testCachedClassCastExtractionPreservesTheSubject(
        string $castClass,
    ): void {
        $article = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['json', 'missing']);
            }

            /**
             * Get the raw attributes without merging cached casts.
             *
             * @return array<string, mixed>
             */
            public function rawAttributesForTest(): array
            {
                return $this->attributes;
            }
        };
        $article->mergeCasts(['json' => $castClass]);
        $article->setRawAttributes([
            'name' => 'subject',
            'json' => '{"value":"before"}',
        ], sync: true);
        $user = User::query()->create(['name' => 'owner']);
        $article->setRelation('user', $user);

        $value = $article->getAttribute('json');
        $this->assertInstanceOf(ArrayObject::class, $value);
        $value['value'] = 'after';

        $rawBefore = $article->rawAttributesForTest();
        $originalBefore = $article->getRawOriginal();
        $relationsBefore = $article->getRelations();
        $dirtyBefore = (clone $article)->getDirty();

        $changes = $article::extractChanges($article);

        $this->assertInstanceOf(ArrayObject::class, $changes['json']);
        $this->assertSame('after', $changes['json']['value']);
        $this->assertNull($changes['missing']);
        $this->assertSame($rawBefore, $article->rawAttributesForTest());
        $this->assertSame($originalBefore, $article->getRawOriginal());
        $this->assertSame($relationsBefore, $article->getRelations());
        $this->assertSame($dirtyBefore, (clone $article)->getDirty());
        $this->assertArrayNotHasKey('missing', $article->rawAttributesForTest());
    }

    /**
     * Provide class casts that return the two supported setter response shapes.
     *
     * @return iterable<string, array{class-string<CastsAttributes>}>
     */
    public static function cachedClassCastProviders(): iterable
    {
        yield 'array response' => [ActivityLogArrayResponseCast::class];
        yield 'string response' => [ActivityLogStringResponseCast::class];
    }

    public function testCachedModernAttributeExtractionPreservesTheSubject(): void
    {
        $article = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['json']);
            }

            /**
             * Get the raw attributes without merging cached attributes.
             *
             * @return array<string, mixed>
             */
            public function rawAttributesForTest(): array
            {
                return $this->attributes;
            }

            /**
             * Cast the JSON payload as a cached mutable object.
             */
            protected function json(): Attribute
            {
                return Attribute::make(
                    get: static fn (string $value): ArrayObject => new ArrayObject(
                        json_decode($value, true, flags: JSON_THROW_ON_ERROR),
                        ArrayObject::ARRAY_AS_PROPS,
                    ),
                    set: static fn (ArrayObject $value): string => json_encode(
                        $value->getArrayCopy(),
                        JSON_THROW_ON_ERROR,
                    ),
                );
            }
        };
        $article->setRawAttributes([
            'name' => 'subject',
            'json' => '{"value":"before"}',
        ], sync: true);

        $value = $article->getAttribute('json');
        $this->assertInstanceOf(ArrayObject::class, $value);
        $value['value'] = 'after';
        $rawBefore = $article->rawAttributesForTest();

        $changes = $article::extractChanges($article);

        $this->assertInstanceOf(ArrayObject::class, $changes['json']);
        $this->assertSame('after', $changes['json']['value']);
        $this->assertSame($rawBefore, $article->rawAttributesForTest());
    }

    public function testWildcardKeepsTheFullJsonValueWhenASubpathIsSelected(): void
    {
        $article = new class extends Article {
            use LogsActivity;

            protected array $casts = ['json' => 'array'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['*', 'json->data'])->logOnlyDirty()->dontLogEmptyChanges();
            }
        };
        $article->fill(['json' => ['data' => 1, 'extra' => 2]])->save();
        $article->update(['json' => ['data' => 1, 'extra' => 3]]);

        $activity = $this->lastActivity();
        $this->assertSame('updated', $activity->event);
        $this->assertSame(['data' => 1, 'extra' => 3], $activity->attribute_changes['attributes']['json']);
        $this->assertSame(['data' => 1, 'extra' => 2], $activity->attribute_changes['old']['json']);
    }

    public function testJsonPathUsesTheNormalizedCachedClassCast(): void
    {
        $article = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['json->nested->value']);
            }

            /**
             * Get the raw attributes without merging cached casts.
             *
             * @return array<string, mixed>
             */
            public function rawAttributesForTest(): array
            {
                return $this->attributes;
            }
        };
        $article->mergeCasts(['json' => ActivityLogArrayResponseCast::class]);
        $article->setRawAttributes([
            'json' => '{"nested":{"value":"before"}}',
        ], sync: true);

        $value = $article->getAttribute('json');
        $this->assertInstanceOf(ArrayObject::class, $value);
        $value['nested']['value'] = 'after';
        $rawBefore = $article->rawAttributesForTest();

        $this->assertSame([
            'json' => [
                'nested' => ['value' => 'after'],
            ],
        ], $article::extractChanges($article));
        $this->assertSame($rawBefore, $article->rawAttributesForTest());
    }

    public function testAutomaticChangesUseTheResolvedSnapshotAndExtractorForBothSides(): void
    {
        $article = new class extends Article {
            use LogsActivity {
                extractChanges as private extractSelectedChanges;
            }

            protected bool $selected = false;

            public ?self $retainedSnapshot = null;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->useLogName($this->selected ? 'snapshot' : 'event');
            }

            public function attributesToBeLogged(): array
            {
                return $this->selected ? ['name'] : [];
            }

            protected function resolveModelForLogging(string $processingEvent): static
            {
                $this->retainedSnapshot = (new self)->setRawAttributes($this->getAttributes());
                $this->retainedSnapshot->selected = true;

                return $this->retainedSnapshot;
            }

            public static function extractChanges(Model $model): array
            {
                $attributes = self::extractSelectedChanges($model);

                return ['redacted' => strlen($attributes['name'])];
            }
        };

        $article->name = 'before';
        $article->save();
        $article->update(['name' => 'after']);
        $this->assertSame('snapshot', $article->retainedSnapshot->getLogNameToUse());

        $this->assertSame([
            'attributes' => ['redacted' => 5],
            'old' => ['redacted' => 6],
        ], $this->lastActivity()->attribute_changes->all());
    }

    public function testRawEnumAndDateFieldsKeepTheirStoredRepresentation(): void
    {
        $article = new class extends Article {
            use LogsActivity;

            protected function casts(): array
            {
                return ['status' => StringBackedEnum::class, 'updated_at' => 'datetime:Y-m-d'];
            }

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['status', 'updated_at'])->useAttributeRawValues(['status', 'updated_at']);
            }
        };
        $article->setAttribute('status', StringBackedEnum::Published);
        $article->save();

        $this->assertSame([
            'status' => 'published',
            'updated_at' => $article->getRawOriginal('updated_at'),
        ], $this->lastActivity()->attribute_changes->get('attributes'));
    }

    /**
     * @param class-string $mappedItem
     */
    #[DataProvider('mappedCollectionItems')]
    public function testDirtyLoggingPreservesStringAndJsonScalarTypes(string $mappedItem): void
    {
        $article = new class extends Article {
            use LogsActivity;

            public array $selected = ['name', 'json', 'text'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly($this->selected)->logOnlyDirty();
            }
        };
        $article->mergeCasts(['json' => 'object', 'text' => AsCollection::of($mappedItem)]);
        $article->fill(['name' => '01', 'json' => [['n' => 1]], 'text' => [['n' => 1]]])->save();
        $article->update(['name' => '1']);
        $this->assertSame([
            'attributes' => ['name' => '1'],
            'old' => ['name' => '01'],
        ], $this->lastActivity()->attribute_changes->all());

        $article->update(['json' => [['n' => '1']], 'text' => [['n' => '1']]]);

        $this->assertSame([
            'attributes' => ['json' => [['n' => '1']], 'text' => [['n' => '1']]],
            'old' => ['json' => [['n' => 1]], 'text' => [['n' => 1]]],
        ], $this->lastActivity()->attribute_changes->all());

        $article->selected = ['text->0->n'];
        $this->assertSame(['text' => [['n' => '1']]], $article::extractChanges($article));
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function mappedCollectionItems(): iterable
    {
        yield 'JSON serializable' => [Fluent::class];
        yield 'public field' => [ActivityLogPublicItem::class];
        yield 'arrayable' => [ActivityLogArrayableItem::class];
    }

    public function testTypedAccessorResultsKeepTheirEnumAndDateFormats(): void
    {
        $article = new class extends Article {
            use LogsActivity;

            protected array $casts = ['status' => NonBackedEnum::class, 'updated_at' => 'immutable_datetime:Y-m-d'];

            public function getStatusAttribute(): NonBackedEnum
            {
                return NonBackedEnum::Published;
            }

            protected function updatedAt(): Attribute
            {
                return Attribute::get(static fn () => CarbonImmutable::parse('2026-12-01 12:00:00'));
            }

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['status', 'updated_at']);
            }
        };

        $this->assertSame(['status' => 'Published', 'updated_at' => '2026-12-01'], $article::extractChanges($article));
    }

    public function testEnumContainersUseTheirCastSerializerForWholeValuesAndPaths(): void
    {
        $draft = User::query()->forceCreate(['text' => '["Draft"]']);
        $published = User::query()->forceCreate(['text' => '["Published"]']);
        $article = new class extends Article {
            use LogsActivity;

            protected static array $recordEvents = ['updated'];

            protected function casts(): array
            {
                return [
                    'json' => AsEnumCollection::of(NonBackedEnum::class),
                    'text' => AsEnumArrayObject::of(NonBackedEnum::class),
                ];
            }

            public function user(): BelongsTo
            {
                return parent::user()->withCasts(['text' => AsEnumCollection::of(NonBackedEnum::class)]);
            }

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['json', 'text->0', 'user.text'])->logOnlyDirty()->dontLogEmptyChanges();
            }
        };
        $article->fill(['json' => [NonBackedEnum::Draft], 'text' => [NonBackedEnum::Draft], 'user_id' => $draft->getKey()])->save();
        $article->update(['name' => 'unrelated']);
        $this->assertSame(0, Activity::query()->count());

        $article->update(['json' => [NonBackedEnum::Published], 'text' => [NonBackedEnum::Published], 'user_id' => $published->getKey()]);

        $this->assertSame([
            'attributes' => ['json' => ['Published'], 'text' => ['Published'], 'user.text' => ['Published']],
            'old' => ['json' => ['Draft'], 'text' => ['Draft'], 'user.text' => ['Draft']],
        ], $this->lastActivity()->attribute_changes->all());
    }

    public function testDirectSaveClearingDeletedAtIsLoggedAndPartialRestoreIsLoggedOnce(): void
    {
        $article = new class extends Article {
            use LogsActivity;
            use SoftDeletes;
        };
        $article->name = 'record';
        $article->save();
        $article->delete();
        $article->update(['deleted_at' => null, 'name' => 'changed']);
        $this->assertSame('updated', $this->lastActivity()->event);

        $article->delete();
        $partial = $article->newQuery()->onlyTrashed()->select(['id', 'name'])->findOrFail($article->getKey());
        Activity::query()->delete();
        $partial->restore();

        $this->assertSame(['restored'], Activity::query()->pluck('event')->all());
    }

    public function testEncryptedRawCreateAndUpdateValuesMatchThePersistedRow(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'json' => AsEncryptedArrayObject::class,
            ];

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['json'])
                    ->logOnlyDirty()
                    ->useAttributeRawValues(['json']);
            }
        };

        $article = $articleClass::query()->create([
            'name' => 'subject',
            'json' => ['value' => 'created'],
        ]);
        $storedCreateValue = $article->newQuery()
            ->whereKey($article->getKey())
            ->toBase()
            ->value('json');

        $this->assertIsString($storedCreateValue);
        $this->assertSame(
            $storedCreateValue,
            $this->getLastActivity()?->attribute_changes?->get('attributes')['json'] ?? null,
        );

        $article = $article->fresh();
        $this->assertNotNull($article);
        $value = $article->getAttribute('json');
        $this->assertInstanceOf(ArrayObject::class, $value);
        $value['value'] = 'updated';
        $article->save();
        $storedUpdateValue = $article->newQuery()
            ->whereKey($article->getKey())
            ->toBase()
            ->value('json');

        $this->assertIsString($storedUpdateValue);
        $this->assertSame(
            $storedUpdateValue,
            $this->getLastActivity()?->attribute_changes?->get('attributes')['json'] ?? null,
        );
        $this->assertNotSame($storedCreateValue, $storedUpdateValue);
    }

    public function testActivityPreparationDoesNotMergeCachedCastsOntoTheLiveSubject(): void
    {
        ActivityLogCountingCast::reset();

        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'json' => ActivityLogCountingCast::class,
            ];

            /** @var array<string, array{before?: int, after?: int}> */
            public array $activityPreparationCalls = [];

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['json']);
            }

            /**
             * Record the live-model setter count before change extraction.
             */
            public function getDescriptionForEvent(string $eventName): string
            {
                $this->activityPreparationCalls[$eventName]['before']
                    = ActivityLogCountingCast::callsFor($this);

                return $eventName;
            }

            /**
             * Record the live-model setter count after change extraction.
             */
            public function beforeActivityLogged(Activity $activity, string $eventName): void
            {
                $this->activityPreparationCalls[$eventName]['after']
                    = ActivityLogCountingCast::callsFor($this);
            }
        };
        $article = new $articleClass;
        $article->setRawAttributes([
            'name' => 'subject',
            'json' => '{"value":"created"}',
        ]);
        $createdValue = $article->getAttribute('json');
        $this->assertInstanceOf(ArrayObject::class, $createdValue);
        $createdValue['value'] = 'created and mutated';

        $article->save();

        $this->assertSame(
            $article->activityPreparationCalls['created']['before'],
            $article->activityPreparationCalls['created']['after'],
        );

        $updatedValue = $article->getAttribute('json');
        $this->assertInstanceOf(ArrayObject::class, $updatedValue);
        $updatedValue['value'] = 'updated';
        $article->save();

        $this->assertSame(
            $article->activityPreparationCalls['updated']['before'],
            $article->activityPreparationCalls['updated']['after'],
        );
    }

    public function testRestoredRawValueUsesTheWriteSnapshotAfterFinishSaveMerges(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;
            use SoftDeletes;

            protected array $casts = [
                'json' => AsEncryptedArrayObject::class,
            ];

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['json'])
                    ->useAttributeRawValues(['json']);
            }

            /**
             * Get the raw attributes without merging cached casts.
             *
             * @return array<string, mixed>
             */
            public function rawAttributesForTest(): array
            {
                return $this->attributes;
            }
        };

        $article = $articleClass::query()->create([
            'name' => 'subject',
            'json' => ['value' => 'created'],
        ]);
        $article->delete();
        $value = $article->getAttribute('json');
        $this->assertInstanceOf(ArrayObject::class, $value);
        $value['value'] = 'restored';

        $article->restore();

        $storedValue = $article->newQuery()
            ->whereKey($article->getKey())
            ->toBase()
            ->value('json');
        $liveRawValue = $article->rawAttributesForTest()['json'];
        $loggedValue = $this->getLastActivity()?->attribute_changes?->get('attributes')['json'] ?? null;

        $this->assertIsString($storedValue);
        $this->assertIsString($liveRawValue);
        $this->assertNotSame($storedValue, $liveRawValue);
        $this->assertSame($storedValue, $loggedValue);
        $this->assertSame(ActivityEvent::Restored->value, $this->getLastActivity()?->event);
    }

    public function testRestoredRefreshTakesPrecedenceOverTheLogicalWriteSnapshot(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;
            use SoftDeletes;

            protected static array $recordEvents = [
                'created',
                'updated',
                'deleted',
                'restored',
                'retrieved',
            ];

            public bool $refreshActivity = false;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                $options = LogOptions::defaults()
                    ->logOnly(['text'])
                    ->useAttributeRawValues(['text']);

                return $this->refreshActivity
                    ? $options->refreshBeforeLogging()
                    : $options;
            }

            /**
             * Transform statement values without changing logical model values.
             *
             * @return array<string, mixed>
             */
            protected function getDirtyForUpdate(): array
            {
                $dirty = parent::getDirtyForUpdate();

                if (array_key_exists('text', $dirty)) {
                    $dirty['text'] = 'database:' . $dirty['text'];
                }

                return $dirty;
            }
        };

        $article = $articleClass::query()->create([
            'name' => 'subject',
            'text' => 'original',
        ]);
        $article->delete();
        Activity::query()->delete();
        $article->setAttribute('text', 'restored');
        $article->refreshActivity = true;

        $article->getConnection()->transaction(static fn (): bool => $article->restore());

        $this->assertSame(1, Activity::query()->count());
        $this->assertSame(ActivityEvent::Restored->value, $this->getLastActivity()?->event);
        $this->assertSame(
            'database:restored',
            $this->getLastActivity()?->attribute_changes?->get('attributes')['text'] ?? null,
        );
    }

    public function testRestoreEmitsOnlyTheRestoredActivity(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;
            use SoftDeletes;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['name', 'deleted_at']);
            }
        };

        $article = $articleClass::query()->create(['name' => 'subject']);
        $article->delete();
        Activity::query()->delete();

        $article->restore();

        $this->assertSame(1, Activity::query()->count());
        $this->assertSame(ActivityEvent::Restored->value, $this->getLastActivity()?->event);
    }

    public function testRetrievedEventUsesTheTypedActivityEventValue(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected static array $recordEvents = [
                ActivityEvent::Retrieved->value,
            ];

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['name']);
            }
        };
        $article = $articleClass::withoutEvents(
            static fn () => $articleClass::query()->create(['name' => 'subject']),
        );

        $retrieved = $articleClass::query()->findOrFail($article->getKey());

        $this->assertSame('subject', $retrieved->getAttribute('name'));
        $this->assertSame(ActivityEvent::Retrieved->value, $this->getLastActivity()?->event);
    }

    public function testWildcardRefreshIncludesDatabaseDefaultsMissingFromTheEventModel(): void
    {
        Schema::table('articles', static function (Blueprint $table): void {
            $table->string('database_value')->default('database default');
        });

        $articleClass = new class extends Article {
            use LogsActivity;

            public bool $refreshActivity = false;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                $options = LogOptions::defaults()->logAll();

                return $this->refreshActivity
                    ? $options->refreshBeforeLogging()
                    : $options;
            }
        };

        $eventSnapshot = $articleClass::query()->create(['name' => 'event snapshot']);
        $eventChanges = $this->getLastActivity()?->attribute_changes?->toArray();
        $this->assertArrayNotHasKey('database_value', $eventChanges['attributes'] ?? []);

        $refreshed = new $articleClass;
        $refreshed->refreshActivity = true;
        $refreshed->setAttribute('name', 'refreshed snapshot');
        $refreshed->getConnection()->transaction(static fn (): bool => $refreshed->save());

        $this->assertNotNull($eventSnapshot->getKey());
        $this->assertSame(
            'database default',
            $this->getLastActivity()?->attribute_changes?->get('attributes')['database_value'] ?? null,
        );
    }

    public function testPartialUpdateRefreshDocumentsUnavailableOldValues(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public bool $refreshActivity = false;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                $options = LogOptions::defaults()
                    ->logAll()
                    ->logOnlyDirty();

                return $this->refreshActivity
                    ? $options->refreshBeforeLogging()
                    : $options;
            }
        };
        $stored = $articleClass::query()->create([
            'name' => 'original',
            'text' => 'not selected before the update',
        ]);
        Activity::query()->delete();

        $article = $articleClass::query()
            ->select(['id', 'name'])
            ->findOrFail($stored->getKey());
        $article->refreshActivity = true;
        $article->setAttribute('name', 'updated');
        $article->getConnection()->transaction(static fn (): bool => $article->save());
        $changes = $this->getLastActivity()?->attribute_changes?->toArray();

        $this->assertSame(
            'not selected before the update',
            $changes['attributes']['text'] ?? null,
        );
        $this->assertArrayHasKey('text', $changes['old']);
        $this->assertNull($changes['old']['text']);
    }

    public function testReadButUnwrittenCachedRawValueUsesTheEventSnapshot(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public ?string $eventRawValue = null;

            protected array $casts = [
                'json' => AsEncryptedArrayObject::class,
            ];

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'json'])
                    ->useAttributeRawValues(['json']);
            }

            /**
             * Get the raw attributes without merging cached casts.
             *
             * @return array<string, mixed>
             */
            public function rawAttributesForTest(): array
            {
                return $this->attributes;
            }

            /**
             * Capture the raw value at the activity event boundary.
             */
            public function beforeActivityLogged(Activity $activity, string $eventName): void
            {
                if ($eventName === ActivityEvent::Updated->value) {
                    $this->eventRawValue = $this->attributes['json'];
                }
            }
        };
        $article = $articleClass::query()->create([
            'name' => 'original',
            'json' => ['value' => 'unchanged'],
        ])->fresh();
        $this->assertNotNull($article);
        $this->assertInstanceOf(ArrayObject::class, $article->getAttribute('json'));
        $article->setAttribute('name', 'updated');

        $article->save();

        $postSaveRawValue = $article->rawAttributesForTest()['json'];
        $loggedRawValue = $this->getLastActivity()?->attribute_changes?->get('attributes')['json'] ?? null;
        $storedRawValue = $article->newQuery()
            ->whereKey($article->getKey())
            ->toBase()
            ->value('json');

        $this->assertIsString($article->eventRawValue);
        $this->assertIsString($postSaveRawValue);
        $this->assertSame($article->eventRawValue, $loggedRawValue);
        $this->assertNotSame($storedRawValue, $article->eventRawValue);
        $this->assertNotSame($article->eventRawValue, $postSaveRawValue);
    }

    public function testEventOptionsAreEvaluatedOnceAndTransientStateAlwaysClears(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public string $testMode = 'success';

            public int $optionsEvaluations = 0;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                ++$this->optionsEvaluations;

                $options = LogOptions::defaults()->logOnly(['name']);

                return match ($this->testMode) {
                    'empty changes' => $options->logOnly([])->dontLogEmptyChanges(),
                    'refresh exception' => $options->refreshBeforeLogging(),
                    default => $options,
                };
            }

            /**
             * Get the activity description for an event.
             */
            public function getDescriptionForEvent(string $eventName): string
            {
                return $this->testMode === 'empty description' ? '' : $eventName;
            }

            /**
             * Get transient activity state for this test.
             *
             * @return array{null|LogOptions, null|list<string>}
             */
            public function transientActivityStateForTest(): array
            {
                return [$this->activityLogOptions, $this->activityLogAttributes];
            }
        };

        $disabled = new $articleClass;
        $disabled->disableLogging();
        $disabled->setAttribute('name', 'disabled');
        $disabled->save();
        $this->assertSame(1, $disabled->optionsEvaluations);
        $this->assertSame([null, null], $disabled->transientActivityStateForTest());

        $emptyDescription = new $articleClass;
        $emptyDescription->testMode = 'empty description';
        $emptyDescription->setAttribute('name', 'empty description');
        $emptyDescription->save();
        $this->assertSame(1, $emptyDescription->optionsEvaluations);
        $this->assertSame([null, null], $emptyDescription->transientActivityStateForTest());

        $emptyChanges = new $articleClass;
        $emptyChanges->testMode = 'empty changes';
        $emptyChanges->setAttribute('name', 'empty changes');
        $emptyChanges->save();
        $this->assertSame(1, $emptyChanges->optionsEvaluations);
        $this->assertSame([null, null], $emptyChanges->transientActivityStateForTest());

        $refreshException = new $articleClass;
        $refreshException->testMode = 'refresh exception';
        $refreshException->setAttribute('name', 'refresh exception');

        try {
            $refreshException->save();
            $this->fail('Expected refresh-before-logging to require a transaction.');
        } catch (CouldNotLogActivity) {
            $this->assertSame(1, $refreshException->optionsEvaluations);
            $this->assertSame([null, null], $refreshException->transientActivityStateForTest());
        }

        $success = new $articleClass;
        $success->setAttribute('name', 'success');
        $success->save();
        $this->assertSame(1, $success->optionsEvaluations);
        $this->assertSame([null, null], $success->transientActivityStateForTest());
    }

    public function testRefreshOptionDoesNotRefreshDeletedRetrievedOrCustomEvents(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;
            use SoftDeletes;

            protected static array $recordEvents = [
                'saved',
                'deleted',
                'retrieved',
            ];

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name'])
                    ->refreshBeforeLogging();
            }
        };

        $article = $articleClass::query()->create(['name' => 'subject']);
        $article->delete();
        $articleClass::withTrashed()->findOrFail($article->getKey());

        $this->assertSame(
            ['saved', 'deleted', ActivityEvent::Retrieved->value],
            Activity::query()->orderBy('id')->pluck('event')->all(),
        );
    }

    public function testPartialSnapshotWithAnUnselectedForeignKeyRecordsAnUnknownRelation(): void
    {
        $subject = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['user.name']);
            }
        };
        $subject->name = 'initial';
        $subject->save();
        $projected = $subject->newQuery()->select(['id', 'name'])->findOrFail($subject->getKey());
        $projected->update(['name' => 'current side missing']);
        $this->assertSame(['user.name' => null], $this->lastActivity()->attribute_changes->get('attributes'));

        $user = User::query()->firstOrFail();
        $projected->update(['user_id' => $user->getKey()]);

        $this->assertSame([
            'attributes' => ['user.name' => $user->name],
            'old' => ['user.name' => null],
        ], $this->lastActivity()->attribute_changes->all());
    }

    public function testProjectedMorphRelationNeedsItsTypeToRecordARelatedValue(): void
    {
        $article = new class extends Article {
            public function target(): MorphTo
            {
                return $this->morphTo('target', 'status', 'user_id', 'id');
            }
        };
        $user = User::query()->firstOrFail();
        $article->newQuery()->whereKey($user->getKey())->update([
            'name' => 'source article',
            'status' => $user->getMorphClass(),
            'user_id' => $user->getKey(),
        ]);
        $complete = $article->newQuery()->findOrFail($user->getKey());
        $projected = $article->newQuery()->select('id', 'user_id')->findOrFail($user->getKey());

        $idOnly = $article->newQuery()->select('id')->findOrFail($user->getKey());
        $this->assertSame(['target.name' => null], ChangeDetector::resolveRelatedAttribute($idOnly, 'target.name'));

        $expected = ['target.name' => $user->name];
        $this->assertSame($expected, ChangeDetector::resolveRelatedAttribute($complete, 'target.name'));
        $this->assertSame(['target.name' => null], ChangeDetector::resolveRelatedAttribute($projected, 'target.name'));
        $this->assertFalse($projected->relationLoaded('target'));
        $projected->setRelation('target', $user);
        $this->assertSame($expected, ChangeDetector::resolveRelatedAttribute($projected, 'target.name'));
    }

    public function testResolvingARelationSurfacesMissingAttributesOfOtherModels(): void
    {
        $article = new class extends Article {
            public User $owner;

            /**
             * Limit the relation to the owner's name.
             */
            public function author(): BelongsTo
            {
                return $this->user()->where('name', $this->owner->name);
            }
        };
        $article->owner = User::query()->select('id')->firstOrFail();

        $this->expectExceptionObject(new MissingAttributeException($article->owner, 'name'));
        ChangeDetector::resolveRelatedAttribute($article, 'author.name');
    }

    public function testNullableDirectRelationRetainsConfiguredKey(): void
    {
        $article = Article::query()->create(['name' => 'subject']);

        $this->assertSame(
            ['user.name' => null],
            ChangeDetector::resolveRelatedAttribute($article, 'user.name'),
        );
    }

    public function testNullableIntermediateRelationRetainsEveryConfiguredSegment(): void
    {
        $article = Article::query()->create(['name' => 'subject']);

        $this->assertSame(
            ['user.latest_article.name' => null],
            ChangeDetector::resolveRelatedAttribute($article, 'user.latest_article.name'),
        );
    }

    public function testDirtyRelationChangesPairCurrentNullWithOldValueUnderOneKey(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['user.latest_article.name'])
                    ->logOnlyDirty()
                    ->dontLogEmptyChanges();
            }
        };

        $user = User::query()->create(['name' => 'owner']);
        // The relation must select the other article, not depend on a timestamp tie.
        Article::query()->create([
            'name' => 'related article',
            'user_id' => $user->getKey(),
            'created_at' => '2026-01-02 00:00:00',
        ]);
        $article = $articleClass::query()->create([
            'name' => 'subject',
            'user_id' => $user->getKey(),
            'created_at' => '2026-01-01 00:00:00',
        ]);

        $article = $article->fresh();
        $article->preventsLazyLoading = true;
        $article->setAttribute('user_id', null);
        Relation::noConstraintsForRelation(fn () => $article->save());

        $this->assertSame([
            'attributes' => [
                'user.latest_article.name' => null,
            ],
            'old' => [
                'user.latest_article.name' => 'related article',
            ],
        ], $this->getLastActivity()?->attribute_changes?->toArray());
    }

    public function testNonnullMultilevelRelationRetainsConfiguredAliasSpelling(): void
    {
        $user = User::query()->create(['name' => 'owner']);
        $article = Article::query()->create([
            'name' => 'subject',
            'user_id' => $user->getKey(),
        ]);

        $this->assertSame(
            ['user.latest_article.name' => 'subject'],
            ChangeDetector::resolveRelatedAttribute($article, 'user.latest_article.name'),
        );
    }

    public function testDynamicRelationResolverSupportsAliasSpelling(): void
    {
        $articleClass = new class extends Article {};
        $articleClass::resolveRelationUsing(
            'dynamicUser',
            static fn (Article $article) => $article->belongsTo(User::class, 'user_id'),
        );

        $user = User::query()->create(['name' => 'owner']);
        $article = $articleClass::query()->create([
            'name' => 'subject',
            'user_id' => $user->getKey(),
        ]);

        $this->assertSame(
            ['dynamic_user.name' => 'owner'],
            ChangeDetector::resolveRelatedAttribute($article, 'dynamic_user.name'),
        );
    }

    public function testBaseModelMethodIsNeverInvokedAsARelation(): void
    {
        $article = Article::query()->firstOrFail();

        try {
            ChangeDetector::resolveRelatedAttribute($article, 'delete.name');
            $this->fail('Expected an invalid relation path.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('delete.name', $exception->getMessage());
        }

        $this->assertNotNull($article->fresh());
    }

    public function testCustomMethodReturningAScalarIsRejectedAsARelation(): void
    {
        $article = new class extends Article {
            public function author(): string
            {
                return 'editor';
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('::author], which does not return an Eloquent relation.');
        ChangeDetector::resolveRelatedAttribute($article, 'author.name');
    }

    public function testUndefinedRelationThrowsPreciseException(): void
    {
        $article = Article::query()->create(['name' => 'subject']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Activity log attribute [missing.name] references undefined relation ['
            . Article::class . '::missing].',
        );

        ChangeDetector::resolveRelatedAttribute($article, 'missing.name');
    }

    public function testToManyRelationThrowsPreciseException(): void
    {
        $user = User::query()->create(['name' => 'owner']);
        Article::query()->create([
            'name' => 'related article',
            'user_id' => $user->getKey(),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Activity log attribute [articles.name] must traverse singular Eloquent relations; ['
            . Collection::class . '] returned by [' . User::class . '::articles].',
        );

        ChangeDetector::resolveRelatedAttribute($user, 'articles.name');
    }
}

class ActivityLogPublicItem
{
    public int|string $n;

    /** @param array{n: int|string} $values */
    public function __construct(array $values)
    {
        $this->n = $values['n'];
    }
}

/** @implements Arrayable<array{n: int|string}> */
class ActivityLogArrayableItem implements Arrayable
{
    /** @param array{n: int|string} $values */
    public function __construct(private array $values)
    {
    }

    public function toArray(): array
    {
        return $this->values;
    }
}

/**
 * @implements CastsAttributes<ArrayObject<string, mixed>, ArrayObject<string, mixed>>
 */
class ActivityLogArrayResponseCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ArrayObject
    {
        return new ArrayObject(
            json_decode($value, true, flags: JSON_THROW_ON_ERROR),
            ArrayObject::ARRAY_AS_PROPS,
        );
    }

    /**
     * @return array<string, string>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        return [$key => json_encode($value, JSON_THROW_ON_ERROR)];
    }
}

/**
 * @implements CastsAttributes<ArrayObject<string, mixed>, ArrayObject<string, mixed>>
 */
class ActivityLogStringResponseCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ArrayObject
    {
        return new ArrayObject(
            json_decode($value, true, flags: JSON_THROW_ON_ERROR),
            ArrayObject::ARRAY_AS_PROPS,
        );
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }
}

/**
 * @implements CastsAttributes<ArrayObject<string, mixed>, ArrayObject<string, mixed>>
 */
class ActivityLogCountingCast implements CastsAttributes
{
    /** @var array<int, int> */
    protected static array $setCalls = [];

    public function get(Model $model, string $key, mixed $value, array $attributes): ArrayObject
    {
        return new ArrayObject(
            json_decode($value, true, flags: JSON_THROW_ON_ERROR),
            ArrayObject::ARRAY_AS_PROPS,
        );
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        $modelId = spl_object_id($model);
        static::$setCalls[$modelId] = (static::$setCalls[$modelId] ?? 0) + 1;

        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    /**
     * Get setter calls for one model instance.
     */
    public static function callsFor(Model $model): int
    {
        return static::$setCalls[spl_object_id($model)] ?? 0;
    }

    /**
     * Reset the test counters.
     */
    public static function reset(): void
    {
        static::$setCalls = [];
    }
}
