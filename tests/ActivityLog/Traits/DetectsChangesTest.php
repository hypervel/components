<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Traits;

use Carbon\CarbonInterval;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Models\Concerns\LogsActivity;
use Hypervel\ActivityLog\Support\LogOptions;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Support\Arr;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\ActivityLog\Casts\IntervalCasts;
use Hypervel\Tests\ActivityLog\Models\Article;
use Hypervel\Tests\ActivityLog\Models\User;
use Hypervel\Tests\ActivityLog\TestCase;

use function in_array;
use function json_decode;
use function json_encode;
use function strtoupper;

class DetectsChangesTest extends TestCase
{
    /**
     * Prepare the default logging article.
     */
    protected function setUpInCoroutine(): void
    {
        parent::setUpInCoroutine();

        $this->article = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text']);
            }
        };

        $this->assertSame(0, Activity::query()->count());
    }

    /**
     * Reset the test clock and fixture database.
     */
    protected function tearDownInCoroutine(): void
    {
        try {
            CarbonImmutable::setTestNow(null);
        } finally {
            parent::tearDownInCoroutine();
        }
    }

    public function testCanStoreTheValuesWhenCreatingAModel(): void
    {
        $this->createArticle();

        $expectedChanges = [
            'attributes' => [
                'name' => 'my name',
                'text' => null,
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testDetectsChangesForDateIntervalAttributes(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'interval' => IntervalCasts::class,
            ];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'interval'])
                    ->logOnlyDirty();
            }
        };

        $article = $articleClass::create([
            'name' => 'Hamburg',
            'interval' => CarbonInterval::minute(),
        ]);

        $article->update(['name' => 'New name', 'interval' => CarbonInterval::month()]);

        $expectedChanges = [
            'attributes' => [
                'name' => 'New name',
                'interval' => '1 month',
            ],
            'old' => [
                'name' => 'Hamburg',
                'interval' => '1 minute',
            ],
        ];

        // test case when intervals changing from interval to another
        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testDetectsChangesForNullDateIntervalAttributes(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::create(2017, 1, 1, 12, 0, 0));

        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'interval' => IntervalCasts::class,
            ];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logAll()
                    ->dontLogIfAttributesChangedOnly(['created_at', 'updated_at', 'deleted_at'])
                    ->logOnlyDirty();
            }
        };

        $nullIntevalArticle = $articleClass::create([
            'name' => 'Hamburg',
        ]);

        $nullIntevalArticle->update(['name' => 'New name', 'interval' => CarbonInterval::month()]);

        $expectedChangesForNullInterval = [
            'attributes' => [
                'name' => 'New name',
                'interval' => '1 month',
            ],
            'old' => [
                'name' => 'Hamburg',
                'interval' => null,
            ],
        ];
        $this->assertEquals($expectedChangesForNullInterval, $this->getLastActivity()->attribute_changes->toArray());

        $intervalArticle = $articleClass::create([
            'name' => 'Hamburg',
            'interval' => CarbonInterval::month(),
        ]);

        $intervalArticle->update(['name' => 'New name', 'interval' => null]);

        $expectedChangesForInterval = [
            'attributes' => [
                'name' => 'New name',
                'interval' => null,
            ],
            'old' => [
                'name' => 'Hamburg',
                'interval' => '1 month',
            ],
        ];

        $this->assertEquals($expectedChangesForInterval, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreTheRelationValuesWhenCreatingAModel(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text', 'user.name']);
            }
        };

        $user = User::create([
            'name' => 'user name',
        ]);

        $article = $articleClass::create([
            'name' => 'original name',
            'text' => 'original text',
            'user_id' => $user->id,
        ]);

        $this->assertSame('user name', $this->lastActivity()->attribute_changes->get('attributes')['user.name']);

        $article->name = 'updated name';
        $article->text = 'updated text';
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'updated name',
                'text' => 'updated text',
                'user.name' => 'user name',
            ],
            'old' => [
                'name' => 'original name',
                'text' => 'original text',
                'user.name' => 'user name',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreEmptyRelationWhenCreatingAModel(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text', 'user.name']);
            }
        };

        $user = User::create([
            'name' => 'user name',
        ]);

        $article = $articleClass::create([
            'name' => 'original name',
            'text' => 'original text',
        ]);

        $this->assertSame(null, $this->lastActivity()->attribute_changes->get('attributes')['user.name']);

        $article->name = 'updated name';
        $article->text = 'updated text';
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'updated name',
                'text' => 'updated text',
                'user.name' => null,
            ],
            'old' => [
                'name' => 'original name',
                'text' => 'original text',
                'user.name' => null,
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreTheChangesWhenUpdatingAModel(): void
    {
        $article = $this->createArticle();

        $article->name = 'updated name';
        $article->text = 'updated text';

        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'updated name',
                'text' => 'updated text',
            ],
            'old' => [
                'name' => 'my name',
                'text' => null,
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreDirtyChangesOnly(): void
    {
        $article = $this->createDirtyArticle();

        $article->name = 'updated name';

        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'updated name',
            ],
            'old' => [
                'name' => 'my name',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreDirtyChangesForSwappingValues(): void
    {
        $article = $this->createDirtyArticle();

        $originalName = $article->name;
        $originalText = $article->text;

        $article->text = $originalName;
        $article->name = $originalText;

        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => $originalText,
                'text' => $originalName,
            ],
            'old' => [
                'name' => $originalName,
                'text' => $originalText,
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreTheChangesWhenUpdatingARelatedModel(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text', 'user.name']);
            }
        };

        $user = User::create([
            'name' => 'a name',
        ]);

        $anotherUser = User::create([
            'name' => 'another name',
        ]);

        $article = $articleClass::create([
            'name' => 'name',
            'text' => 'text',
            'user_id' => $user->id,
        ]);

        $article->user()->associate($anotherUser)->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'name',
                'text' => 'text',
                'user.name' => 'another name',
            ],
            'old' => [
                'name' => 'name',
                'text' => 'text',
                'user.name' => 'a name',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreTheChangesWhenUpdatingASnakeCaseRelatedModel(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text', 'snakeUser.name']);
            }

            /**
             * Get the snake-case user relation.
             *
             * @return BelongsTo<User, $this>
             */
            public function snake_user(): BelongsTo
            {
                return $this->belongsTo(User::class, 'user_id');
            }
        };

        $user = User::create([
            'name' => 'a name',
        ]);

        $anotherUser = User::create([
            'name' => 'another name',
        ]);

        $article = $articleClass::create([
            'name' => 'name',
            'text' => 'text',
            'user_id' => $user->id,
        ]);

        $article->user()->associate($anotherUser)->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'name',
                'text' => 'text',
                'snakeUser.name' => 'another name',
            ],
            'old' => [
                'name' => 'name',
                'text' => 'text',
                'snakeUser.name' => 'a name',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreTheChangesWhenUpdatingACamelCaseRelatedModel(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text', 'camel_user.name']);
            }

            /**
             * Get the camel-case user relation.
             *
             * @return BelongsTo<User, $this>
             */
            public function camelUser(): BelongsTo
            {
                return $this->belongsTo(User::class, 'user_id');
            }
        };

        $user = User::create([
            'name' => 'a name',
        ]);

        $anotherUser = User::create([
            'name' => 'another name',
        ]);

        $article = $articleClass::create([
            'name' => 'name',
            'text' => 'text',
            'user_id' => $user->id,
        ]);

        $article->user()->associate($anotherUser)->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'name',
                'text' => 'text',
                'camel_user.name' => 'another name',
            ],
            'old' => [
                'name' => 'name',
                'text' => 'text',
                'camel_user.name' => 'a name',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreTheChangesWhenUpdatingACustomCaseRelatedModel(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text', 'Custom_Case_User.name']);
            }

            /**
             * Get the custom-case user relation.
             *
             * @return BelongsTo<User, $this>
             */
            public function Custom_Case_User(): BelongsTo
            {
                return $this->belongsTo(User::class, 'user_id');
            }
        };

        $user = User::create([
            'name' => 'a name',
        ]);

        $anotherUser = User::create([
            'name' => 'another name',
        ]);

        $article = $articleClass::create([
            'name' => 'name',
            'text' => 'text',
            'user_id' => $user->id,
        ]);

        $article->user()->associate($anotherUser)->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'name',
                'text' => 'text',
                'Custom_Case_User.name' => 'another name',
            ],
            'old' => [
                'name' => 'name',
                'text' => 'text',
                'Custom_Case_User.name' => 'a name',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreTheDirtyChangesWhenUpdatingARelatedModel(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text', 'user.name'])
                    ->logOnlyDirty();
            }
        };

        $user = User::create([
            'name' => 'a name',
        ]);

        $anotherUser = User::create([
            'name' => 'another name',
        ]);

        $article = $articleClass::create([
            'name' => 'name',
            'text' => 'text',
            'user_id' => $user->id,
        ]);

        $article->user()->associate($anotherUser)->save();

        $expectedChanges = [
            'attributes' => [
                'user.name' => 'another name',
            ],
            'old' => [
                'user.name' => 'a name',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreTheChangesWhenSavingIncludingMultiLevelRelatedModel(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text', 'user.latest_article.name'])
                    ->logOnlyDirty();
            }
        };

        $user = User::create([
            'name' => 'a name',
        ]);

        // Make the first article the user's latest without relying on equal timestamps.
        $articleClass::create([
            'name' => 'name #1',
            'text' => 'text #1',
            'user_id' => $user->id,
            'created_at' => '2026-01-02 00:00:00',
        ]);

        $articleClass::create([
            'name' => 'name #2',
            'text' => 'text #2',
            'user_id' => $user->id,
            'created_at' => '2026-01-01 00:00:00',
        ]);

        $expectedChanges = [
            'attributes' => [
                'name' => 'name #2',
                'text' => 'text #2',
                'user.latest_article.name' => 'name #1',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreAnEmptyIntermediateRelationOfAMultiLevelRelatedAttribute(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            /**
             * Return the activity log options for the test model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'user.latestArticle.name']);
            }
        };

        $articleClass::create(['name' => 'article without a user']);

        $expectedChanges = [
            'attributes' => [
                'name' => 'article without a user',
                'user.latestArticle.name' => null,
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testWillStoreNoChangesWhenNotLoggingAttributes(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly([]);
            }
        };

        $article = new $articleClass;

        $article->name = 'updated name';

        $article->save();

        $this->assertEquals(collect(), $this->getLastActivity()->attribute_changes);
    }

    public function testWillStoreTheValuesWhenDeletingTheModel(): void
    {
        $article = $this->createArticle();

        $article->delete();

        $expectedChanges = collect([
            'old' => [
                'name' => 'my name',
                'text' => null,
            ],
        ]);

        $this->assertEquals('deleted', $this->getLastActivity()->description);
        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes);
    }

    public function testWillStoreTheValuesWhenDeletingTheModelWithSoftDeletes(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;
            use SoftDeletes;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text']);
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';
        $article->save();

        $article->delete();

        $expectedChanges = collect([
            'old' => [
                'name' => 'my name',
                'text' => null,
            ],
        ]);

        $this->assertEquals('deleted', $this->getLastActivity()->description);
        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes);

        $article->forceDelete();

        $expectedChanges = collect([
            'old' => [
                'name' => 'my name',
                'text' => null,
            ],
        ]);

        $activities = $article->activitiesAsSubject;

        $this->assertCount(3, $activities);
        $this->assertEquals('deleted', $this->getLastActivity()->description);
        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes);
    }

    public function testCanStoreTheChangesOfCollectionCastedProperties(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = ['json' => 'collection'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['json'])
                    ->logOnlyDirty();
            }
        };

        $article = $articleClass::create([
            'json' => ['value' => 'original'],
        ]);

        $article->json = collect(['value' => 'updated']);
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'json' => [
                    'value' => 'updated',
                ],
            ],
            'old' => [
                'json' => [
                    'value' => 'original',
                ],
            ],
        ];
        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreTheChangesOfArrayCastedProperties(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = ['json' => 'array'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['json'])
                    ->logOnlyDirty();
            }
        };

        $article = $articleClass::create([
            'json' => ['value' => 'original'],
        ]);

        $article->json = collect(['value' => 'updated']);
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'json' => [
                    'value' => 'updated',
                ],
            ],
            'old' => [
                'json' => [
                    'value' => 'original',
                ],
            ],
        ];
        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreTheChangesOfJsonCastedProperties(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = ['json' => 'json'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['json'])
                    ->logOnlyDirty();
            }
        };

        $article = $articleClass::create([
            'json' => ['value' => 'original'],
        ]);

        $article->json = collect(['value' => 'updated']);
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'json' => [
                    'value' => 'updated',
                ],
            ],
            'old' => [
                'json' => [
                    'value' => 'original',
                ],
            ],
        ];
        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseNothingAsLoggableAttributes(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $fillable = ['name', 'text'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->dontLogFillable();
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';
        $article->text = 'my text';
        $article->save();

        $expectedChanges = [];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseTextAsLoggableAttributes(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $fillable = ['name', 'text'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['text'])
                    ->dontLogFillable();
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';
        $article->text = 'my text';
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'text' => 'my text',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseFillableAsLoggableAttributes(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $fillable = ['name', 'text'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logFillable();
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'my name',
                'text' => null,
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseBothFillableAndLogAttributes(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $fillable = ['name'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['text'])
                    ->logFillable();
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';
        $article->text = 'my text';
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'my name',
                'text' => 'my text',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseWildcardForLoggableAttributes(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logAll();
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';

        CarbonImmutable::setTestNow(CarbonImmutable::create(2017, 1, 1, 12, 0, 0));
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'my name',
                'id' => $article->id,
                'created_at' => '2017-01-01T12:00:00.000000Z',
                'updated_at' => '2017-01-01T12:00:00.000000Z',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseWildcardWithRelation(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['*', 'user.name']);
            }
        };

        $user = User::create([
            'name' => 'user name',
        ]);

        CarbonImmutable::setTestNow(CarbonImmutable::create(2017, 1, 1, 12, 0, 0));

        $article = $articleClass::create([
            'name' => 'article name',
            'text' => 'article text',
            'user_id' => $user->id,
        ]);

        $expectedChanges = [
            'attributes' => [
                'id' => $article->id,
                'name' => 'article name',
                'text' => 'article text',
                'user_id' => $user->id,
                'created_at' => '2017-01-01T12:00:00.000000Z',
                'updated_at' => '2017-01-01T12:00:00.000000Z',
                'user.name' => 'user name',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseWildcardWhenUpdatingModel(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logAll()
                    ->logOnlyDirty();
            }
        };

        $user = User::create([
            'name' => 'user name',
        ]);

        CarbonImmutable::setTestNow(CarbonImmutable::create(2017, 1, 1, 12, 0, 0));
        $article = $articleClass::create([
            'name' => 'article name',
            'text' => 'article text',
            'user_id' => $user->id,
        ]);

        $article->name = 'changed name';
        CarbonImmutable::setTestNow(CarbonImmutable::create(2018, 1, 1, 12, 0, 0));
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'changed name',
                'updated_at' => '2018-01-01T12:00:00.000000Z',
            ],
            'old' => [
                'name' => 'article name',
                'updated_at' => '2017-01-01T12:00:00.000000Z',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreTheChangesWhenABooleanFieldIsChangedFromFalseToNull(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'text' => 'boolean',
            ];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logAll()
                    ->logOnlyDirty();
            }
        };

        $user = User::create([
            'name' => 'user name',
        ]);

        CarbonImmutable::setTestNow(CarbonImmutable::create(2017, 1, 1, 12, 0, 0));
        $article = $articleClass::create([
            'name' => 'article name',
            'text' => false,
            'user_id' => $user->id,
        ]);

        $article->text = null;
        CarbonImmutable::setTestNow(CarbonImmutable::create(2018, 1, 1, 12, 0, 0));
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'text' => null,
                'updated_at' => '2018-01-01T12:00:00.000000Z',
            ],
            'old' => [
                'text' => false,
                'updated_at' => '2017-01-01T12:00:00.000000Z',
            ],
        ];

        $this->assertSame($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseIgnoredAttributesWhileUpdating(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logAll()
                    ->logExcept(['name', 'updated_at']);
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';

        CarbonImmutable::setTestNow(CarbonImmutable::create(2017, 1, 1, 12, 0, 0));
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'id' => $article->id,
                'created_at' => '2017-01-01T12:00:00.000000Z',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
        $article->update(['name' => 'excluded', 'text' => 'included']);
        $changes = $this->lastActivity()->attribute_changes->all();
        $this->assertSame('included', $changes['attributes']['text']);
        $this->assertNull($changes['old']['text']);
        $this->assertArrayNotHasKey('name', $changes['attributes']);
        $this->assertArrayNotHasKey('name', $changes['old']);
    }

    public function testCanUseUnguardedAsLoggableAttributes(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $guarded = ['text', 'json'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logUnguarded()
                    ->logExcept(['id', 'created_at', 'updated_at', 'deleted_at']);
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';
        $article->text = 'my new text';
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'my name',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testWillStoreNoChangesWhenWildcardGuardAndLogUnguardedAttributes(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $guarded = ['*'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logUnguarded();
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';
        $article->text = 'my new text';
        $article->save();

        $this->assertEquals([], $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanLogUnguardedAttributesWhenModelUnguardIsCalledGlobally(): void
    {
        // Model without explicit $fillable or $guarded
        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logUnguarded()
                    ->logExcept(['id', 'created_at', 'updated_at', 'deleted_at']);
            }
        };

        // Globally unguard all models
        Model::unguard();

        try {
            $article = new $articleClass;
            $article->name = 'my name';
            $article->text = 'my text';
            $article->save();

            $expectedChanges = [
                'attributes' => [
                    'name' => 'my name',
                    'text' => 'my text',
                ],
            ];

            $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
        } finally {
            // Re-guard models
            Model::reguard();
        }
    }

    public function testCanUseHiddenAsLoggableAttributes(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $hidden = ['text'];

            protected array $fillable = ['name', 'text'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text']);
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';
        $article->text = 'my text';
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'my name',
                'text' => 'my text',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseOverloadedAsLoggableAttributes(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $fillable = ['name', 'text'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text', 'description']);
            }

            public function setDescriptionAttribute(mixed $value): void
            {
                $this->attributes['json'] = json_encode(
                    ['description' => $value],
                    JSON_THROW_ON_ERROR,
                );
            }

            public function getDescriptionAttribute(): mixed
            {
                return Arr::get(
                    json_decode($this->attributes['json'], true, flags: JSON_THROW_ON_ERROR),
                    'description',
                );
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';
        $article->text = 'my text';
        $article->description = 'my description';
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'my name',
                'text' => 'my text',
                'description' => 'my description',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseMutatedAsLoggableAttributes(): void
    {
        $userClass = new class extends User {
            use LogsActivity;

            protected array $fillable = ['name', 'text'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logAll();
            }

            public function setNameAttribute(string $value): void
            {
                $this->attributes['name'] = strtoupper($value);
            }
        };

        CarbonImmutable::setTestNow(CarbonImmutable::create(2017, 1, 1, 12, 0, 0));
        $user = new $userClass;
        $user->name = 'my name';
        $user->text = 'my text';
        $user->save();

        $expectedChanges = [
            'attributes' => [
                'id' => $user->id,
                'name' => 'MY NAME',
                'text' => 'my text',
                'created_at' => '2017-01-01T12:00:00.000000Z',
                'updated_at' => '2017-01-01T12:00:00.000000Z',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());

        $user->name = 'my name 2';
        $user->save();

        $expectedChanges = [
            'old' => [
                'id' => $user->id,
                'name' => 'MY NAME',
                'text' => 'my text',
                'created_at' => '2017-01-01T12:00:00.000000Z',
                'updated_at' => '2017-01-01T12:00:00.000000Z',
            ],
            'attributes' => [
                'id' => $user->id,
                'name' => 'MY NAME 2',
                'text' => 'my text',
                'created_at' => '2017-01-01T12:00:00.000000Z',
                'updated_at' => '2017-01-01T12:00:00.000000Z',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseAccessorAsLoggableAttributes(): void
    {
        $userClass = new class extends User {
            use LogsActivity;

            protected array $fillable = ['name', 'text'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logAll();
            }

            public function getNameAttribute(string $value): string
            {
                return strtoupper($value);
            }
        };

        CarbonImmutable::setTestNow(CarbonImmutable::create(2017, 1, 1, 12, 0, 0));
        $user = new $userClass;
        $user->name = 'my name';
        $user->text = 'my text';
        $user->save();

        $expectedChanges = [
            'attributes' => [
                'id' => $user->id,
                'name' => 'MY NAME',
                'text' => 'my text',
                'created_at' => '2017-01-01T12:00:00.000000Z',
                'updated_at' => '2017-01-01T12:00:00.000000Z',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());

        $user->name = 'my name 2';
        $user->save();

        $expectedChanges = [
            'old' => [
                'id' => $user->id,
                'name' => 'MY NAME',
                'text' => 'my text',
                'created_at' => '2017-01-01T12:00:00.000000Z',
                'updated_at' => '2017-01-01T12:00:00.000000Z',
            ],
            'attributes' => [
                'id' => $user->id,
                'name' => 'MY NAME 2',
                'text' => 'my text',
                'created_at' => '2017-01-01T12:00:00.000000Z',
                'updated_at' => '2017-01-01T12:00:00.000000Z',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseEncryptedAsLoggableAttributes(): void
    {
        $userClass = new class extends User {
            use LogsActivity;

            protected array $fillable = ['name', 'text'];

            protected array $encryptable = ['name', 'text'];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text']);
            }

            public function getAttributeValue(string $key): mixed
            {
                $value = parent::getAttributeValue($key);

                if (in_array($key, $this->encryptable, true)) {
                    $value = decrypt($value);
                }

                return $value;
            }

            public function setAttribute(string|int $key, mixed $value): mixed
            {
                if (in_array($key, $this->encryptable, true)) {
                    $value = encrypt($value);
                }

                return parent::setAttribute($key, $value);
            }
        };

        CarbonImmutable::setTestNow(CarbonImmutable::create(2017, 1, 1, 12, 0, 0));
        $user = new $userClass;
        $user->name = 'my name';
        $user->text = 'my text';
        $user->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'my name',
                'text' => 'my text',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());

        $user->name = 'my name 2';
        $user->save();

        $expectedChanges = [
            'old' => [
                'name' => 'my name',
                'text' => 'my text',
            ],
            'attributes' => [
                'name' => 'my name 2',
                'text' => 'my text',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseCastedAsLoggableAttribute(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'price' => 'float',
            ];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text', 'price'])
                    ->logOnlyDirty();
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';
        $article->text = 'my text';
        $article->price = '9.99';
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'my name',
                'text' => 'my text',
                'price' => 9.99,
            ],
        ];

        $changes = $this->getLastActivity()->attribute_changes->toArray();
        $this->assertSame($expectedChanges, $changes);
        $this->assertIsFloat($changes['attributes']['price']);

        $article->price = 19.99;
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'price' => 19.99,
            ],
            'old' => [
                'price' => 9.99,
            ],
        ];

        $changes = $this->getLastActivity()->attribute_changes->toArray();
        $this->assertSame($expectedChanges, $changes);
        $this->assertIsFloat($changes['attributes']['price']);

        $article->increment('price');
        $changes = $this->getLastActivity()->attribute_changes->toArray();
        $this->assertSame(19.99, $changes['old']['price']);
        $this->assertSame(20.99, $changes['attributes']['price']);
    }

    public function testCanUseNullableDateAsLoggableAttributes(): void
    {
        $userClass = new class extends User {
            use LogsActivity;
            use SoftDeletes;

            protected array $fillable = ['name', 'text'];

            protected array $dates = [
                'created_at',
                'updated_at',
                'deleted_at',
            ];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logAll();
            }
        };

        CarbonImmutable::setTestNow(CarbonImmutable::create(2017, 1, 1, 12, 0, 0));
        $user = new $userClass;
        $user->name = 'my name';
        $user->text = 'my text';
        $user->save();

        $expectedChanges = [
            'attributes' => [
                'id' => $user->getKey(),
                'name' => 'my name',
                'text' => 'my text',
                'created_at' => '2017-01-01T12:00:00.000000Z',
                'updated_at' => '2017-01-01T12:00:00.000000Z',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseCustomDateCastAsLoggableAttributes(): void
    {
        $userClass = new class extends User {
            use LogsActivity;

            protected array $fillable = ['name', 'text'];

            protected array $casts = [
                'created_at' => 'date:d.m.Y',
            ];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logAll();
            }
        };

        CarbonImmutable::setTestNow(CarbonImmutable::create(2017, 1, 1, 12, 0, 0));
        $user = new $userClass;
        $user->name = 'my name';
        $user->text = 'my text';
        $user->save();

        $expectedChanges = [
            'attributes' => [
                'id' => $user->getKey(),
                'name' => 'my name',
                'text' => 'my text',
                'created_at' => '01.01.2017',
                'updated_at' => '2017-01-01T12:00:00.000000Z',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanUseCustomImmutableDateCastAsLoggableAttributes(): void
    {
        $userClass = new class extends User {
            use LogsActivity;

            protected array $fillable = ['name', 'text'];

            protected array $casts = [
                'created_at' => 'immutable_date:d.m.Y',
            ];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logAll();
            }
        };

        CarbonImmutable::setTestNow(CarbonImmutable::create(2017, 1, 1, 12, 0, 0));
        $user = new $userClass;
        $user->name = 'my name';
        $user->text = 'my text';
        $user->save();

        $expectedChanges = [
            'attributes' => [
                'id' => $user->getKey(),
                'name' => 'my name',
                'text' => 'my text',
                'created_at' => '01.01.2017',
                'updated_at' => '2017-01-01T12:00:00.000000Z',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testCanStoreTheChangesOfJsonAttributes(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'json' => 'collection',
            ];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'json->data'])
                    ->logOnlyDirty();
            }
        };

        $article = new $articleClass;
        $article->json = ['data' => 'test'];
        $article->name = 'I am JSON';
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'I am JSON',
                'json' => [
                    'data' => 'test',
                ],
            ],
        ];

        $changes = $this->getLastActivity()->attribute_changes->toArray();

        $this->assertSame($expectedChanges, $changes);
    }

    public function testWillNotStoreChangesToUntrackedJson(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'json' => 'collection',
            ];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'json->data'])
                    ->logOnlyDirty();
            }
        };

        $article = new $articleClass;
        $article->json = ['unTracked' => 'test'];
        $article->name = 'a name';
        $article->save();

        $article->name = 'I am JSON';
        $article->json = ['unTracked' => 'different string'];
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'I am JSON',
            ],
            'old' => [
                'name' => 'a name',
            ],
        ];

        $changes = $this->getLastActivity()->attribute_changes->toArray();

        $this->assertSame($expectedChanges, $changes);
    }

    public function testWillReturnNullForMissingJsonAttribute(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'json' => 'collection',
            ];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'json->data->missing'])
                    ->logOnlyDirty();
            }
        };

        $jsonToStore = [];

        $article = new $articleClass;
        $article->json = $jsonToStore;
        $article->name = 'I am JSON';
        $article->save();

        data_set($jsonToStore, 'data.missing', 'I wasn\'t here');

        $article->json = $jsonToStore;
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'json' => [
                    'data' => [
                        'missing' => 'I wasn\'t here',
                    ],
                ],
            ],
            'old' => [
                'json' => [
                    'data' => [
                        'missing' => null,
                    ],
                ],
            ],
        ];

        $changes = $this->getLastActivity()->attribute_changes->toArray();

        $this->assertSame($expectedChanges, $changes);
    }

    public function testWillReturnAnArrayForSubKeyInJsonAttribute(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'json' => 'collection',
            ];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'json->data'])
                    ->logOnlyDirty();
            }
        };

        $jsonToStore = [
            'data' => [
                'data_a' => 1,
                'data_b' => 2,
                'data_c' => 3,
                'data_d' => 4,
                'data_e' => 5,
            ],
        ];

        $article = new $articleClass;
        $article->json = $jsonToStore;
        $article->name = 'I am JSON';
        $article->save();

        data_set($jsonToStore, 'data.data_c', 'I Got The Key');

        $article->json = $jsonToStore;
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'json' => [
                    'data' => [
                        'data_a' => 1,
                        'data_b' => 2,
                        'data_c' => 'I Got The Key',
                        'data_d' => 4,
                        'data_e' => 5,
                    ],
                ],
            ],
            'old' => [
                'json' => [
                    'data' => [
                        'data_a' => 1,
                        'data_b' => 2,
                        'data_c' => 3,
                        'data_d' => 4,
                        'data_e' => 5,
                    ],
                ],
            ],
        ];

        $changes = $this->getLastActivity()->attribute_changes->toArray();

        $this->assertSame($expectedChanges, $changes);
    }

    public function testWillAccessFurtherThanLevelOneJsonAttribute(): void
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            protected array $casts = [
                'json' => 'collection',
            ];

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'json->data->can->go->how->far'])
                    ->logOnlyDirty();
            }
        };

        $jsonToStore = [];
        // data_set($jsonToStore, 'data.can.go.how.far', 'Data');

        $article = new $articleClass;
        $article->json = $jsonToStore;
        $article->name = 'I am JSON';
        $article->save();

        data_set($jsonToStore, 'data.can.go.how.far', 'This far');

        $article->json = $jsonToStore;
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'json' => [
                    'data' => [
                        'can' => [
                            'go' => [
                                'how' => [
                                    'far' => 'This far',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'old' => [
                'json' => [
                    'data' => [
                        'can' => [
                            'go' => [
                                'how' => [
                                    'far' => null,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $changes = $this->getLastActivity()->attribute_changes->toArray();

        $this->assertSame($expectedChanges, $changes);
    }

    public function testCanExcludeAttributesGloballyViaConfigDefaultExceptAttributes(): void
    {
        config()->set('activity-log.default_except_attributes', ['text']);

        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text']);
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';
        $article->text = 'my text';
        $article->save();

        $expectedChanges = [
            'attributes' => [
                'name' => 'my name',
            ],
        ];

        $this->assertEquals($expectedChanges, $this->getLastActivity()->attribute_changes->toArray());
    }

    public function testMergesConfigDefaultExceptAttributesWithModelLogExcept(): void
    {
        config()->set('activity-log.default_except_attributes', ['text']);

        $articleClass = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logAll()
                    ->logExcept(['name']);
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';
        $article->text = 'my text';

        CarbonImmutable::setTestNow(CarbonImmutable::create(2017, 1, 1, 12, 0, 0));
        $article->save();

        $changes = $this->getLastActivity()->attribute_changes->toArray();

        // both 'name' (from logExcept) and 'text' (from config) should be excluded
        $this->assertArrayNotHasKey('name', $changes['attributes']);
        $this->assertArrayNotHasKey('text', $changes['attributes']);
        $this->assertArrayHasKey('id', $changes['attributes']);
    }

    /**
     * Create an article that logs only dirty name and text attributes.
     */
    protected function createDirtyArticle(): Article
    {
        $articleClass = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()
                    ->logOnly(['name', 'text'])
                    ->logOnlyDirty();
            }
        };

        $article = new $articleClass;
        $article->name = 'my name';
        $article->save();

        return $article;
    }

    /**
     * Get the latest activity changes as an array.
     *
     * @return array<string, mixed>
     */
    protected function lastChanges(): array
    {
        $activity = $this->getLastActivity();

        $this->assertNotNull($activity);
        $this->assertNotNull($activity->attribute_changes);

        return $activity->attribute_changes->toArray();
    }
}
