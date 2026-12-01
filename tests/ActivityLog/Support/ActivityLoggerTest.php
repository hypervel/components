<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Support;

use Exception;
use Hypervel\ActivityLog\Actions\LogActivityAction;
use Hypervel\ActivityLog\Exceptions\CouldNotLogActivity;
use Hypervel\ActivityLog\Exceptions\InvalidConfiguration;
use Hypervel\ActivityLog\Facades\ActivityLog as ActivityFacade;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Models\Concerns\LogsActivity;
use Hypervel\ActivityLog\Support\CauserResolver;
use Hypervel\ActivityLog\Support\LogOptions;
use Hypervel\Database\Eloquent\JsonEncodingException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\ActivityLog\Enums\IntBackedEnum;
use Hypervel\Tests\ActivityLog\Enums\NonBackedEnum;
use Hypervel\Tests\ActivityLog\Enums\StringBackedEnum;
use Hypervel\Tests\ActivityLog\Models\Article;
use Hypervel\Tests\ActivityLog\Models\User;
use Hypervel\Tests\ActivityLog\TestCase;
use InvalidArgumentException;
use stdClass;

class ActivityLoggerTest extends TestCase
{
    protected string $activityDescription = 'My activity';

    public function testCanLogAnActivity(): void
    {
        activity()->log($this->activityDescription);

        $this->assertSame($this->activityDescription, $this->lastActivity()->description);
    }

    public function testCanLogAnActivityWithFacade(): void
    {
        ActivityFacade::log($this->activityDescription);

        $this->assertSame($this->activityDescription, $this->lastActivity()->description);
    }

    public function testFacadeCreatesIndependentActivityLoggers(): void
    {
        $first = ActivityFacade::logger()
            ->event('first')
            ->withProperty('builder', 'first');
        $second = ActivityFacade::logger()
            ->event('second')
            ->withProperty('builder', 'second');

        $this->assertNotSame($first, $second);

        $first->log('First activity');
        $second->log('Second activity');

        $activities = Activity::query()->orderBy('id')->get();

        $this->assertSame('first', $activities[0]->event);
        $this->assertSame('first', $activities[0]->getProperty('builder'));
        $this->assertSame('second', $activities[1]->event);
        $this->assertSame('second', $activities[1]->getProperty('builder'));
    }

    public function testCanLogMultipleConsecutiveActivities(): void
    {
        ActivityFacade::log($this->activityDescription);

        ActivityFacade::causedByAnonymous()
            ->event('created')
            ->log($this->activityDescription);

        $activity = $this->lastActivity();

        $this->assertSame($this->activityDescription, $activity->description);
        $this->assertSame('created', $activity->event);
        $this->assertNull($activity->causer_id);
        $this->assertNull($activity->causer_type);
    }

    public function testWillNotLogAnActivityWhenTheLogIsNotEnabled(): void
    {
        config()->set('activity-log.enabled', false);

        activity()->log($this->activityDescription);

        $this->assertNull($this->getLastActivity());
    }

    public function testWillLogActivityWithANullLogName(): void
    {
        config()->set('activity-log.default_log_name', null);

        activity()->log($this->activityDescription);

        $this->assertNull($this->lastActivity()->log_name);
    }

    public function testRejectsANullEnabledOption(): void
    {
        config()->set('activity-log.enabled', null);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Configuration value for key [activity-log.enabled] must be a boolean, NULL given.',
        );

        activity()->log($this->activityDescription);
    }

    public function testWillLogToTheDefaultLogByDefault(): void
    {
        activity()->log($this->activityDescription);

        $this->assertSame(config('activity-log.default_log_name'), $this->lastActivity()->log_name);
    }

    public function testCanLogAnActivityToASpecificLog(): void
    {
        $customLogName = 'secondLog';

        activity($customLogName)->log($this->activityDescription);
        $this->assertSame($customLogName, $this->lastActivity()->log_name);

        activity()->useLog($customLogName)->log($this->activityDescription);
        $this->assertSame($customLogName, $this->lastActivity()->log_name);
    }

    public function testCanLogAnActivityWithASubject(): void
    {
        $subject = Article::query()->firstOrFail();

        activity()
            ->performedOn($subject)
            ->log($this->activityDescription);

        $activity = Activity::query()->firstOrFail();

        $this->assertInstanceOf(Article::class, $activity->subject);
        $this->assertSame($subject->getKey(), $activity->subject?->getKey());
    }

    public function testCanLogAnActivityWithACauser(): void
    {
        $user = User::query()->firstOrFail();

        activity()
            ->causedBy($user)
            ->log($this->activityDescription);

        $activity = Activity::query()->firstOrFail();

        $this->assertInstanceOf(User::class, $activity->causer);
        $this->assertSame($user->getKey(), $activity->causer?->getKey());
    }

    public function testCanLogAnActivityWithACauserOtherThanUserModel(): void
    {
        $article = Article::query()->firstOrFail();

        activity()
            ->causedBy($article)
            ->log($this->activityDescription);

        $activity = Activity::query()->firstOrFail();

        $this->assertInstanceOf(Article::class, $activity->causer);
        $this->assertSame($article->getKey(), $activity->causer?->getKey());
    }

    public function testCanLogAnActivityWithACauserSetFromAnotherContext(): void
    {
        $causer = Article::query()->firstOrFail();
        $this->app->make(CauserResolver::class)->setCauser($causer);

        activity()->log($this->activityDescription);

        $activity = Activity::query()->firstOrFail();

        $this->assertInstanceOf(Article::class, $activity->causer);
        $this->assertSame($causer->getKey(), $activity->causer?->getKey());
    }

    public function testCanLogAnActivityWithACauserWhenThereIsNoWebGuard(): void
    {
        config()->set([
            'auth.guards.web' => null,
            'auth.guards.foo' => ['driver' => 'session', 'provider' => 'users'],
            'activity-log.default_auth_driver' => 'foo',
        ]);

        $user = User::query()->firstOrFail();
        Auth::guard('foo')->setUser($user);
        activity()->log($this->activityDescription);

        $activity = Activity::query()->firstOrFail();

        $this->assertInstanceOf(User::class, $activity->causer);
        $this->assertSame($user->getKey(), $activity->causer?->getKey());
    }

    public function testPreassignedCauserAndArrayPropertiesOnACustomActivity(): void
    {
        $user = User::query()->findOrFail(2);
        Auth::login($user);
        config(['activity-log.activity_model' => ActivityWithDefaultCauser::class]);

        $activity = activity()->withProperty('key', ['nested' => 'value'])->log('custom')->fresh();

        $this->assertSame(1, $activity->causer_id);
        $this->assertSame('value', $activity->getProperty('key.nested'));
    }

    public function testBackedEnumLogNamesWorkAcrossLoggerOptionsAndQueryScopes(): void
    {
        activity(StringBackedEnum::Published)->log('published');
        activity()->inLog(IntBackedEnum::Draft)->log('draft');
        $article = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->useLogName(StringBackedEnum::Draft);
            }
        };
        $article->name = 'example';
        $article->save();

        $this->assertSame('0', Activity::inLog(IntBackedEnum::Draft)->sole()->log_name);
        $this->assertSame(['published', '0'], Activity::inLog(StringBackedEnum::Published, IntBackedEnum::Draft)->orderBy('id')->pluck('log_name')->all());
        $this->assertSame(['published', 'draft'], Activity::inLog([StringBackedEnum::Published, 'draft'])->orderBy('id')->pluck('log_name')->all());
    }

    public function testCanLogActivityWithProperties(): void
    {
        activity()
            ->withProperties([
                'property' => [
                    'subProperty' => 'value',
                ],
            ])
            ->log($this->activityDescription);

        $activity = Activity::query()->firstOrFail();

        $this->assertInstanceOf(Collection::class, $activity->properties);
        $this->assertSame('value', $activity->getProperty('property.subProperty'));
    }

    public function testCanLogActivityWithNullProperties(): void
    {
        activity()
            ->withProperties(['property' => null])
            ->log($this->activityDescription);

        $activity = Activity::query()->firstOrFail();

        $this->assertInstanceOf(Collection::class, $activity->properties);
        $this->assertNull($activity->getProperty('property'));
    }

    public function testCanLogActivityWithASingleProperty(): void
    {
        activity()
            ->withProperty('key', 'value')
            ->log($this->activityDescription);

        $activity = Activity::query()->firstOrFail();

        $this->assertInstanceOf(Collection::class, $activity->properties);
        $this->assertSame('value', $activity->getProperty('key'));
        $this->assertSame('default value', $activity->getProperty('non_existent', 'default value'));
    }

    public function testCanTranslateAGivenCauserIdToAnObject(): void
    {
        $userId = User::query()->firstOrFail()->getKey();

        activity()
            ->causedBy($userId)
            ->log($this->activityDescription);

        $activity = Activity::query()->firstOrFail();

        $this->assertInstanceOf(User::class, $activity->causer);
        $this->assertSame($userId, $activity->causer?->getKey());
    }

    public function testWillThrowAnExceptionIfItCannotTranslateACauserId(): void
    {
        $this->expectException(CouldNotLogActivity::class);

        activity()->causedBy(999);
    }

    public function testWillUseTheLoggedInUserAsTheCauserByDefault(): void
    {
        $user = User::query()->findOrFail(1);

        Auth::login($user);

        activity()->log('hello poetsvrouwman');

        $activity = $this->lastActivity();

        $this->assertInstanceOf(User::class, $activity->causer);
        $this->assertSame($user->getKey(), $activity->causer?->getKey());
    }

    public function testCanLogActivityUsingAnAnonymousCauser(): void
    {
        activity()
            ->causedByAnonymous()
            ->log('hello poetsvrouwman');

        $this->assertNull($this->lastActivity()->causer_id);
        $this->assertNull($this->lastActivity()->causer_type);
    }

    public function testAnonymousCauserOverridesTheLoggedInUser(): void
    {
        Auth::login(User::query()->findOrFail(1));

        activity()
            ->byAnonymous()
            ->log('hello poetsvrouwman');

        $this->assertNull($this->lastActivity()->causer_id);
        $this->assertNull($this->lastActivity()->causer_type);
    }

    public function testCanReplaceThePlaceholders(): void
    {
        $article = Article::create(['name' => 'article name']);
        $causer = Article::create(['name' => 'user name']);

        activity()
            ->performedOn($article)
            ->causedBy($causer)
            ->withProperties(['key' => 'value', 'key2' => ['subkey' => 'subvalue']])
            ->log('Subject name is :subject.name, causer name is :causer.name and property key is :properties.key and sub key :properties.key2.subkey');

        $this->assertSame(
            'Subject name is article name, causer name is user name and property key is value and sub key subvalue',
            $this->lastActivity()->description,
        );
    }

    public function testCanReplacePlaceholdersWithObjectPropertiesAndAccessors(): void
    {
        $article = Article::create([
            'name' => 'article name',
            'user_id' => User::query()->firstOrFail()->getKey(),
        ]);

        $article->setAttribute('foo', new stdClass);
        $article->foo->bar = new stdClass;
        $article->foo->bar->baz = 'zal';

        activity()
            ->performedOn($article)
            ->withProperties(['key' => 'value', 'key2' => ['subkey' => 'subvalue']])
            ->log('Subject name is :subject.name, deeply nested property is :subject.foo.bar.baz, object :subject.foo, array :properties.key2, accessor property is :subject.owner_name');

        $this->assertSame(
            'Subject name is article name, deeply nested property is zal, object :subject.foo, array :properties.key2, accessor property is name 1',
            $this->lastActivity()->description,
        );
    }

    public function testCanLogAnActivityWithEvent(): void
    {
        $article = Article::create(['name' => 'article name']);

        activity()
            ->performedOn($article)
            ->event('create')
            ->log('test event');

        $this->assertSame('create', $this->lastActivity()->event);
    }

    public function testWillNotReplaceNonPlaceholders(): void
    {
        $description = 'hello: :hello';

        activity()->log($description);

        $this->assertSame($description, $this->lastActivity()->description);
    }

    public function testReturnsTheConfiguredCustomActivityModelAfterLogging(): void
    {
        $activityModel = new class extends Activity {
        };

        config()->set('activity-log.activity_model', $activityModel::class);

        $loggedActivity = activity()->log('test');

        $this->assertInstanceOf($activityModel::class, $loggedActivity);
    }

    public function testWillNotLogAnActivityWhenTheLogIsManuallyDisabled(): void
    {
        activity()->disableLogging();

        activity()->log($this->activityDescription);

        $this->assertNull($this->getLastActivity());
    }

    public function testWillLogAnActivityWhenTheLogIsManuallyEnabled(): void
    {
        config()->set('activity-log.enabled', false);

        activity()->enableLogging();
        activity()->log($this->activityDescription);

        $this->assertSame($this->activityDescription, $this->lastActivity()->description);
    }

    public function testAcceptsNullParameterForCausedBy(): void
    {
        $activity = activity()->causedBy(null)->log('nothing');

        $this->assertNotNull($activity);
    }

    public function testCanLogActivityWhenAttributesAreChangedWithTap(): void
    {
        $properties = [
            'property' => [
                'subProperty' => 'value',
            ],
        ];

        activity()
            ->tap(function (Activity $activity) use ($properties): void {
                $activity->setAttribute('properties', collect($properties));
                $activity->setAttribute('created_at', CarbonImmutable::yesterday()->startOfDay());
            })
            ->log($this->activityDescription);

        $activity = Activity::query()->firstOrFail();

        $this->assertInstanceOf(Collection::class, $activity->properties);
        $this->assertSame('value', $activity->getProperty('property.subProperty'));
        $this->assertSame(
            CarbonImmutable::yesterday()->startOfDay()->format('Y-m-d H:i:s'),
            $activity->created_at?->format('Y-m-d H:i:s'),
        );
    }

    public function testWillTapASubject(): void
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

        activity()
            ->on($model)
            ->log($this->activityDescription);

        $this->assertSame('my custom description', Activity::query()->firstOrFail()->description);
    }

    public function testWillLogACustomCreatedAtDateTime(): void
    {
        $activityDateTime = now()->subDays(10);

        activity()
            ->createdAt($activityDateTime)
            ->log('created');

        $this->assertSame(
            $activityDateTime->toAtomString(),
            Activity::query()->firstOrFail()->created_at?->toAtomString(),
        );
    }

    public function testCreatedAtUsesTheConfiguredCreatedAtColumn(): void
    {
        Schema::table('activity_log', static function (Blueprint $table): void {
            $table->timestamp('logged_at')->nullable();
        });
        config()->set(
            'activity-log.activity_model',
            LoggerActivityWithRenamedCreatedAt::class,
        );
        $activityDateTime = now()->subDays(10);

        activity()
            ->createdAt($activityDateTime)
            ->log('created');

        $activity = LoggerActivityWithRenamedCreatedAt::query()->firstOrFail();

        $this->assertSame(
            $activityDateTime->toAtomString(),
            $activity->logged_at?->toAtomString(),
        );
        $this->assertNull($activity->getRawOriginal('created_at'));
    }

    public function testCreatedAtRejectsAnActivityModelWithoutACreatedAtColumn(): void
    {
        config()->set(
            'activity-log.activity_model',
            LoggerActivityWithoutCreatedAtColumn::class,
        );

        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage(
            'The configured activity model [' . LoggerActivityWithoutCreatedAtColumn::class
            . '] does not define a created-at column.',
        );

        activity()->createdAt(now());
    }

    public function testWillDisableLogsForACallback(): void
    {
        $result = activity()->withoutLogging(function (): string {
            activity()->log('created');

            return 'hello';
        });

        $this->assertNull($this->getLastActivity());
        $this->assertSame('hello', $result);
    }

    public function testWillDisableLogsForACallbackWithoutAffectingPreviousState(): void
    {
        activity()->withoutLogging(function (): void {
            activity()->log('created');
        });

        $this->assertNull($this->getLastActivity());

        activity()->log('outer');

        $this->assertSame('outer', $this->lastActivity()->description);
    }

    public function testWillDisableLogsForACallbackWithoutAffectingDisabledState(): void
    {
        activity()->disableLogging();

        activity()->withoutLogging(function (): void {
            activity()->log('created');
            activity()->enableLogging();
        });

        $this->assertNull($this->getLastActivity());

        activity()->log('outer');

        $this->assertNull($this->getLastActivity());
    }

    public function testWillRestoreDisabledStateWhenTheCallbackThrows(): void
    {
        activity()->disableLogging();

        try {
            activity()->withoutLogging(function (): never {
                activity()->log('created');
                activity()->enableLogging();

                throw new Exception('OH NO');
            });
        } catch (Exception $exception) {
            $this->assertSame('OH NO', $exception->getMessage());
        }

        $this->assertNull($this->getLastActivity());

        activity()->log('outer');

        $this->assertNull($this->getLastActivity());
    }

    public function testLogsBackedEnumsInProperties(): void
    {
        activity()
            ->withProperties(['int_backed_enum' => IntBackedEnum::Draft])
            ->withProperty('string_backed_enum', StringBackedEnum::Published)
            ->log($this->activityDescription);

        $this->assertSame(0, $this->lastActivity()->properties['int_backed_enum']);
        $this->assertSame('published', $this->lastActivity()->properties['string_backed_enum']);
    }

    public function testDoesNotLogNonBackedEnumsInProperties(): void
    {
        $this->expectException(JsonEncodingException::class);

        activity()
            ->withProperty('non_backed_enum', NonBackedEnum::Published)
            ->log($this->activityDescription);
    }

    public function testCanModifyAnActivityUsingBeforeLogging(): void
    {
        LogActivityAction::beforeLogging(function (Activity $activity): void {
            $activity->setAttribute('description', 'modified by beforeLogging');
        });

        activity()->log('original description');

        $this->assertSame('modified by beforeLogging', $this->lastActivity()->description);
    }

    public function testCanRegisterMultipleBeforeLoggingCallbacks(): void
    {
        LogActivityAction::beforeLogging(function (Activity $activity): void {
            $activity->setAttribute(
                'properties',
                $activity->properties->put('first', true),
            );
        });

        LogActivityAction::beforeLogging(function (Activity $activity): void {
            $activity->setAttribute(
                'properties',
                $activity->properties->put('second', true),
            );
        });

        activity()->log('test');

        $activity = $this->lastActivity();

        $this->assertTrue($activity->getProperty('first'));
        $this->assertTrue($activity->getProperty('second'));
    }

    public function testCanUseBeforeLoggingViaTheFacade(): void
    {
        ActivityFacade::beforeLogging(function (Activity $activity): void {
            $activity->setAttribute(
                'properties',
                $activity->properties->put('from_facade', true),
            );
        });

        activity()->log('test');

        $this->assertTrue($this->lastActivity()->getProperty('from_facade'));
    }

    public function testRunsBeforeLoggingCallbacksForModelEventActivities(): void
    {
        LogActivityAction::beforeLogging(function (Activity $activity): void {
            $activity->setAttribute(
                'properties',
                $activity->properties->put('hook_ran', true),
            );
        });

        $article = new class extends Article {
            use LogsActivity;

            /**
             * Get the activity logging options for this model.
             */
            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults();
            }
        };

        $article->setAttribute('name', 'test');
        $article->save();

        $this->assertTrue($this->lastActivity()->getProperty('hook_ran'));
    }
}

class ActivityWithDefaultCauser extends Activity
{
    protected ?string $table = 'activity_log';

    protected array $attributes = ['causer_type' => User::class, 'causer_id' => 1];

    protected function casts(): array
    {
        return array_replace(parent::casts(), ['properties' => 'array']);
    }
}

class LoggerActivityWithRenamedCreatedAt extends Activity
{
    public const ?string CREATED_AT = 'logged_at';

    public const ?string UPDATED_AT = null;
}

class LoggerActivityWithoutCreatedAtColumn extends Activity
{
    public const ?string CREATED_AT = null;

    public const ?string UPDATED_AT = null;

    public bool $timestamps = false;
}
