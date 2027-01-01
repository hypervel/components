<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Traits;

use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Models\Concerns\LogsActivity;
use Hypervel\ActivityLog\Support\LogOptions;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\ActivityLog\Enums\IntBackedEnum;
use Hypervel\Tests\ActivityLog\Enums\NonBackedEnum;
use Hypervel\Tests\ActivityLog\Enums\StringBackedEnum;
use Hypervel\Tests\ActivityLog\Models\Article;
use Hypervel\Tests\ActivityLog\Models\ArticleWithLogDescriptionClosure;
use Hypervel\Tests\ActivityLog\Models\Issue733;
use Hypervel\Tests\ActivityLog\Models\User;
use Hypervel\Tests\ActivityLog\TestCase;

use function in_array;
use function serialize;
use function unserialize;

class LogsActivityTest extends TestCase
{
    /**
     * Prepare the default logging models.
     */
    protected function setUpInCoroutine(): void
    {
        parent::setUpInCoroutine();

        $this->article = new class extends Article {
            use LogsActivity;
            use SoftDeletes;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults();
            }
        };

        $this->user = new class extends User {
            use LogsActivity;
            use SoftDeletes;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults();
            }
        };

        $this->assertSame(0, Activity::query()->count());
    }

    public function testWillLogTheCreationOfTheModel(): void
    {
        $article = $this->createArticle();
        $activity = $this->lastActivity();

        $this->assertSame(1, Activity::query()->count());
        $this->assertInstanceOf($this->article::class, $activity->subject);
        $this->assertSame($article->getKey(), $activity->subject?->getKey());
        $this->assertSame('created', $activity->description);
        $this->assertSame('created', $activity->event);
    }

    public function testCanSkipLoggingModelEventsIfAskedTo(): void
    {
        $article = new $this->article;
        $article->disableLogging();
        $article->setAttribute('name', 'my name');
        $article->save();

        $this->assertSame(0, Activity::query()->count());
        $this->assertNull($this->getLastActivity());
    }

    public function testCanSwitchOnActivityLoggingAfterDisablingIt(): void
    {
        $article = new $this->article;
        $article->disableLogging();
        $article->setAttribute('name', 'my name');
        $article->save();

        $article->enableLogging();
        $article->setAttribute('name', 'my new name');
        $article->save();

        $activity = $this->lastActivity();

        $this->assertSame(1, Activity::query()->count());
        $this->assertInstanceOf($this->article::class, $activity->subject);
        $this->assertSame($article->getKey(), $activity->subject?->getKey());
        $this->assertSame('updated', $activity->description);
        $this->assertSame('updated', $activity->event);
    }

    public function testCanSkipLoggingIfAskedToForUpdateMethod(): void
    {
        $article = new $this->article;
        $article->saveQuietly();
        $article->disableLogging()->update(['name' => 'How to log events']);

        $this->assertSame('How to log events', $article->fresh()->name);

        $this->assertSame(0, Activity::query()->count());
        $this->assertNull($this->getLastActivity());
    }

    public function testCanExcludeSpecificEventsFromBeingLoggedUsingDoNotRecordEvents(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected static array $doNotRecordEvents = ['created'];

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults();
            }
        };

        $article = new $articleClass;
        $article->setAttribute('name', 'my name');
        $article->save();

        $this->assertSame(0, Activity::query()->count());

        $article->setAttribute('name', 'updated name');
        $article->save();

        $this->assertSame(1, Activity::query()->count());
        $this->assertSame('updated', $this->lastActivity()->event);
    }

    public function testWillLogAnUpdateOfTheModel(): void
    {
        $article = $this->createArticle();
        $article->setAttribute('name', 'changed name');
        $article->save();

        $activity = $this->lastActivity();

        $this->assertSame(2, Activity::query()->count());
        $this->assertInstanceOf($this->article::class, $activity->subject);
        $this->assertSame($article->getKey(), $activity->subject?->getKey());
        $this->assertSame('updated', $activity->description);
        $this->assertSame('updated', $activity->event);
    }

    public function testWillLogTheReplicationOfAModelWithSoftDeletes(): void
    {
        $article = $this->createArticle();
        $replicatedArticle = $this->article::query()->findOrFail($article->getKey())->replicate();
        $replicatedArticle->save();
        $activities = Activity::query()->orderBy('id')->get();

        $this->assertCount(2, $activities);
        $this->assertTrue($activities->every(
            fn (Activity $activity): bool => $activity->event === 'created'
                && $activity->description === 'created'
                && $activity->subject_type === $this->article::class
                && in_array($activity->subject_id, [$article->getKey(), $replicatedArticle->getKey()], true),
        ));
        $this->assertSame($article->getKey(), $activities->first()?->subject_id);
        $this->assertSame($replicatedArticle->getKey(), $activities->last()?->subject_id);
    }

    public function testWillLogTheDeletionOfAModelWithoutSoftDeletes(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['name']);
            }
        };

        $article = new $articleClass;
        $article->setAttribute('name', 'my name');
        $article->save();

        $this->assertSame('created', $this->lastActivity()->description);
        $this->assertSame('created', $this->lastActivity()->event);

        $article->delete();
        $activity = $this->lastActivity();

        $this->assertSame('deleted', $activity->description);
        $this->assertArrayHasKey('old', $activity->attribute_changes);
        $this->assertSame('my name', $activity->attribute_changes['old']['name']);
        $this->assertArrayNotHasKey('attributes', $activity->attribute_changes);
        $this->assertSame('deleted', $activity->event);
    }

    public function testWillLogTheDeletionOfAModelWithSoftDeletes(): void
    {
        $article = $this->createArticle();
        $article->delete();
        $activity = $this->lastActivity();

        $this->assertSame(2, Activity::query()->count());
        $this->assertSame($this->article::class, $activity->subject_type);
        $this->assertSame($article->getKey(), $activity->subject_id);
        $this->assertSame('deleted', $activity->description);
        $this->assertSame('deleted', $activity->event);

        $article->forceDelete();
        $activity = $this->lastActivity();

        $this->assertSame(3, Activity::query()->count());
        $this->assertSame('deleted', $activity->description);
        $this->assertSame('deleted', $activity->event);
        $this->assertNull($article->fresh());
    }

    public function testWillLogTheRestoringOfAModelWithSoftDeletes(): void
    {
        $article = $this->createArticle();
        $article->delete();
        $article->restore();
        $activity = $this->lastActivity();

        $this->assertSame(3, Activity::query()->count());
        $this->assertSame($this->article::class, $activity->subject_type);
        $this->assertSame($article->getKey(), $activity->subject_id);
        $this->assertSame('restored', $activity->description);
        $this->assertSame('restored', $activity->event);
    }

    public function testCanFetchAllActivityForAModel(): void
    {
        $article = $this->createArticle();
        $article->setAttribute('name', 'changed name');
        $article->save();

        $this->assertCount(2, $article->activitiesAsSubject);
    }

    public function testCanFetchSoftDeletedModels(): void
    {
        config()->set('activity-log.include_soft_deleted_subjects', true);
        $article = $this->createArticle();
        $article->setAttribute('name', 'changed name');
        $article->save();
        $article->delete();

        $activity = $this->lastActivity();

        $this->assertCount(3, $article->activitiesAsSubject);
        $this->assertSame($this->article::class, $activity->subject_type);
        $this->assertSame($article->getKey(), $activity->subject_id);
        $this->assertSame('deleted', $activity->description);
        $this->assertSame('deleted', $activity->event);
        $this->assertSame('changed name', $activity->subject?->getAttribute('name'));
    }

    public function testCanFetchSubjectWhenModelDoesNotUseSoftDeletesAndConfigIsEnabled(): void
    {
        config()->set('activity-log.include_soft_deleted_subjects', true);

        $articleClass = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults();
            }
        };

        $article = new $articleClass;
        $article->setAttribute('name', 'test article');
        $article->save();

        $subject = Activity::query()->firstOrFail()->subject;

        $this->assertNotNull($subject);
        $this->assertSame('test article', $subject->getAttribute('name'));
    }

    public function testCanLogActivityToLogNamedInTheModel(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->useLogName('custom_log');
            }
        };

        $article = new $articleClass;
        $article->setAttribute('name', 'my name');
        $article->save();

        $this->assertSame('custom_log', $this->lastActivity()->log_name);
    }

    public function testWillNotLogAnUpdateOfTheModelIfOnlyIgnoredAttributesAreChanged(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->dontLogIfAttributesChangedOnly(['text', 'updated_at']);
            }
        };

        $article = new $articleClass;
        $article->setAttribute('name', 'my name');
        $article->save();
        $article->setAttribute('text', 'ignore me');
        $article->save();
        $activity = $this->lastActivity();

        $this->assertSame(1, Activity::query()->count());
        $this->assertInstanceOf($articleClass::class, $activity->subject);
        $this->assertSame($article->getKey(), $activity->subject?->getKey());
        $this->assertSame('created', $activity->description);
        $this->assertSame('created', $activity->event);
    }

    public function testWillNotFailIfAskedToReplaceFromEmptyAttribute(): void
    {
        $model = new class extends Article {
            use LogsActivity;
            use SoftDeletes;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->setDescriptionForEvent(
                        static fn (string $eventName): string => ":causer.name {$eventName}",
                    );
            }
        };

        $entity = new $model;
        $entity->save();
        $entity->setAttribute('name', 'my name');
        $entity->save();
        $activities = $entity->activitiesAsSubject;

        $this->assertCount(2, $activities);
        $this->assertSame($entity->getKey(), $activities[0]->subject?->getKey());
        $this->assertSame($entity->getKey(), $activities[1]->subject?->getKey());
        $this->assertSame(':causer.name created', $activities[0]->description);
        $this->assertSame(':causer.name updated', $activities[1]->description);
    }

    public function testCanLogActivityOnSubjectBySameCauser(): void
    {
        $user = $this->loginWithFakeUser();
        $user->setAttribute('name', 'LogsActivity Name');
        $user->save();
        $activity = $this->lastActivity();

        $this->assertSame(1, Activity::query()->count());
        $this->assertInstanceOf($this->user::class, $activity->subject);
        $this->assertSame($user->getKey(), $activity->subject?->getKey());
        $this->assertSame($user->getKey(), $activity->causer?->getKey());
        $this->assertCount(1, $user->activitiesAsSubject);
        $this->assertCount(1, $user->activitiesAsCauser);
    }

    public function testCanLogActivityWhenAttributesAreChangedWithTap(): void
    {
        $model = new class extends Article {
            use LogsActivity;

            protected array $properties = [
                'property' => [
                    'subProperty' => 'value',
                ],
            ];

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults();
            }

            /**
             * Modify the activity before it is logged.
             */
            public function beforeActivityLogged(Activity $activity, string $eventName): void
            {
                $properties = $this->properties;
                $properties['event'] = $eventName;
                $activity->setAttribute('properties', collect($properties));
                $activity->setAttribute('created_at', CarbonImmutable::yesterday()->startOfDay());
            }
        };

        $entity = new $model;
        $entity->save();
        $activity = $entity->activitiesAsSubject()->firstOrFail();

        $this->assertInstanceOf(Collection::class, $activity->properties);
        $this->assertSame('value', $activity->getProperty('property.subProperty'));
        $this->assertSame('created', $activity->description);
        $this->assertSame('created', $activity->event);
        $this->assertSame(
            CarbonImmutable::yesterday()->startOfDay()->format('Y-m-d H:i:s'),
            $activity->created_at?->format('Y-m-d H:i:s'),
        );
    }

    public function testCanLogActivityWhenDescriptionIsChangedWithTap(): void
    {
        $model = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults();
            }

            /**
             * Modify the activity before it is logged.
             */
            public function beforeActivityLogged(Activity $activity, string $eventName): void
            {
                $activity->setAttribute('description', 'my custom description');
            }
        };

        $entity = new $model;
        $entity->save();

        $this->assertSame(
            'my custom description',
            $entity->activitiesAsSubject()->firstOrFail()->description,
        );
    }

    public function testCanLogActivityWhenEventIsChangedWithTap(): void
    {
        $model = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults();
            }

            /**
             * Modify the activity before it is logged.
             */
            public function beforeActivityLogged(Activity $activity, string $eventName): void
            {
                $activity->setAttribute('event', 'my custom event');
            }
        };

        $entity = new $model;
        $entity->save();

        $this->assertSame(
            'my custom event',
            $entity->activitiesAsSubject()->firstOrFail()->event,
        );
    }

    public function testWillOnlyCallBeforeActivityLoggedOnce(): void
    {
        $model = new class extends Article {
            use LogsActivity;

            public static int $tapCallCount = 0;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults();
            }

            /**
             * Modify the activity before it is logged.
             */
            public function beforeActivityLogged(Activity $activity, string $eventName): void
            {
                ++self::$tapCallCount;
            }
        };

        $model::$tapCallCount = 0;
        (new $model)->save();

        $this->assertSame(1, $model::$tapCallCount);
    }

    public function testWillNotSubmitLogWhenThereAreNoChanges(): void
    {
        $model = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['text'])
                    ->dontLogEmptyChanges()
                    ->logOnlyDirty();
            }
        };

        $entity = new $model(['text' => 'test']);
        $entity->save();

        $this->assertSame(1, Activity::query()->count());

        $entity->setAttribute('name', 'my name');
        $entity->save();

        $this->assertSame(1, Activity::query()->count());
    }

    public function testWillSubmitALogWithJsonChanges(): void
    {
        $model = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'json' => 'collection',
            ];

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['text', 'json->data'])
                    ->dontLogEmptyChanges()
                    ->logOnlyDirty();
            }
        };

        $entity = new $model([
            'text' => 'test',
            'json' => [
                'data' => 'oldish',
            ],
        ]);
        $entity->save();

        $this->assertSame(1, Activity::query()->count());

        $entity->setAttribute('json', [
            'data' => 'chips',
            'irrelevant' => 'should not be',
        ]);
        $entity->save();

        $this->assertSame(2, Activity::query()->count());
        $this->assertSame([
            'attributes' => [
                'json' => [
                    'data' => 'chips',
                ],
            ],
            'old' => [
                'json' => [
                    'data' => 'oldish',
                ],
            ],
        ], $this->lastActivity()->attribute_changes->toArray());
    }

    public function testWillLogTheRetrievalOfTheModel(): void
    {
        $article = Issue733::query()->create(['name' => 'my name']);
        $retrieved = Issue733::query()->whereKey($article->getKey())->first();

        $this->assertTrue($article->is($retrieved));

        $activity = $this->lastActivity();

        $this->assertInstanceOf($article::class, $activity->subject);
        $this->assertTrue($article->is($activity->subject));
        $this->assertSame('retrieved', $activity->description);
    }

    public function testWillNotLogCastedAttributeWhenRawValuesAreUsed(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'name' => 'encrypted',
            ];

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name'])
                    ->useAttributeRawValues(['name']);
            }
        };

        $article = new $articleClass;
        $article->setAttribute('name', 'my name');
        $article->save();
        $activity = $this->lastActivity();

        $this->assertInstanceOf($articleClass::class, $activity->subject);
        $this->assertSame($article->getKey(), $activity->subject?->getKey());
        $this->assertSame($article->getRawOriginal('name'), $activity->attribute_changes['attributes']['name']);
        $this->assertSame('created', $activity->description);
        $this->assertSame('created', $activity->event);
    }

    public function testCanBeSerialized(): void
    {
        $model = ArticleWithLogDescriptionClosure::query()->create(['name' => 'foo']);

        $this->assertIsString(serialize($model));
    }

    public function testCanSerializeAndUnserializeLogOptionsWithADescriptionClosure(): void
    {
        $options = LogOptions::defaults()
            ->setDescriptionForEvent(
                static fn (string $eventName): string => "Article was {$eventName}",
            );

        $unserialized = unserialize(serialize($options));

        $this->assertInstanceOf(LogOptions::class, $unserialized);
        $this->assertSame('Article was created', ($unserialized->descriptionForEvent)('created'));
        $this->assertSame('Article was updated', ($unserialized->descriptionForEvent)('updated'));
    }

    public function testLogsNonBackedEnumCastedAttribute(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'status' => NonBackedEnum::class,
            ];

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['status']);
            }
        };

        $article = new $articleClass;
        $article->setAttribute('status', NonBackedEnum::Draft);
        $article->save();
        $activity = $this->lastActivity();

        $this->assertInstanceOf($articleClass::class, $activity->subject);
        $this->assertSame($article->getKey(), $activity->subject?->getKey());
        $this->assertSame('Draft', $activity->attribute_changes['attributes']['status']);
        $this->assertSame('created', $activity->description);
        $this->assertSame('created', $activity->event);
    }

    public function testLogsIntBackedEnumCastedAttribute(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'status' => IntBackedEnum::class,
            ];

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['status']);
            }
        };

        $article = new $articleClass;
        $article->setAttribute('status', IntBackedEnum::Published);
        $article->save();
        $activity = $this->lastActivity();

        $this->assertInstanceOf($articleClass::class, $activity->subject);
        $this->assertSame($article->getKey(), $activity->subject?->getKey());
        $this->assertSame(1, $activity->attribute_changes['attributes']['status']);
        $this->assertSame('created', $activity->description);
        $this->assertSame('created', $activity->event);
    }

    public function testLogsStringBackedEnumCastedAttribute(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'status' => StringBackedEnum::class,
            ];

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['status']);
            }
        };

        $article = new $articleClass;
        $article->setAttribute('status', StringBackedEnum::Draft);
        $article->save();
        $activity = $this->lastActivity();

        $this->assertInstanceOf($articleClass::class, $activity->subject);
        $this->assertSame($article->getKey(), $activity->subject?->getKey());
        $this->assertSame('draft', $activity->attribute_changes['attributes']['status']);
        $this->assertSame('created', $activity->description);
        $this->assertSame('created', $activity->event);
    }

    public function testReadsOldRelatedValuesFromTheConnectionOfTheSubject(): void
    {
        config()->set('database.connections.second', ['driver' => 'sqlite', 'database' => ':memory:']);

        foreach (['users', 'articles'] as $tableName) {
            Schema::connection('second')->create($tableName, static function (Blueprint $table): void {
                $table->increments('id');
                $table->string('name')->nullable();
                $table->integer('user_id')->nullable();
                $table->timestamps();
            });
        }

        // The default connection also has users with the ids 1 and 2.
        DB::connection('second')->table('users')->insert([
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
        ]);
        DB::connection('second')->table('articles')->insert(['id' => 1, 'name' => 'article', 'user_id' => 1]);

        $articleClass = new class extends Article {
            use LogsActivity;

            protected ?string $table = 'articles';

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logOnly(['user.name']);
            }
        };

        $articleClass::on('second')->findOrFail(1)->update(['user_id' => 2]);

        $this->assertSame([
            'attributes' => ['user.name' => 'Bob'],
            'old' => ['user.name' => 'Alice'],
        ], $this->lastActivity()->attribute_changes->toArray());
    }
}
