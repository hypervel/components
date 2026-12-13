<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\Eloquent;

use Closure;
use Hypervel\Coroutine\WaitGroup;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SerializationPass;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Engine\Channel;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function Hypervel\Coroutine\go;
use function Hypervel\Coroutine\parallel;
use function sort;
use function usleep;

/**
 * Tests that Model's scoped state methods use Context (per-coroutine storage)
 * rather than static properties (process-global), so concurrent requests
 * don't interfere with each other.
 */
class ModelCoroutineSafetyTest extends DatabaseTestCase
{
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('tmp_users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamps();
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        CoroutineTestUser::$eventLog = [];
    }

    public function testWithoutEventsDisablesEventsWithinCallback(): void
    {
        CoroutineTestUser::creating(function (CoroutineTestUser $user) {
            CoroutineTestUser::$eventLog[] = 'creating:' . $user->name;
        });

        CoroutineTestUser::create(['name' => 'Normal', 'email' => 'normal@example.com']);
        $this->assertContains('creating:Normal', CoroutineTestUser::$eventLog);

        CoroutineTestUser::$eventLog = [];

        Model::withoutEvents(function () {
            CoroutineTestUser::create(['name' => 'Silent', 'email' => 'silent@example.com']);
        });

        $this->assertNotContains('creating:Silent', CoroutineTestUser::$eventLog);
        $this->assertEmpty(CoroutineTestUser::$eventLog);

        CoroutineTestUser::create(['name' => 'AfterSilent', 'email' => 'after@example.com']);
        $this->assertContains('creating:AfterSilent', CoroutineTestUser::$eventLog);
    }

    public function testWithoutEventsRestoresStateAfterException(): void
    {
        $this->assertFalse(Model::eventsDisabled());
        $expectedException = new RuntimeException('Test exception');
        $eventsDisabledInsideCallback = null;
        $caughtException = null;

        try {
            Model::withoutEvents(function () use ($expectedException, &$eventsDisabledInsideCallback): never {
                $eventsDisabledInsideCallback = Model::eventsDisabled();

                throw $expectedException;
            });
        } catch (RuntimeException $exception) {
            $caughtException = $exception;
        }

        $this->assertSame($expectedException, $caughtException);
        $this->assertTrue($eventsDisabledInsideCallback);
        $this->assertFalse(Model::eventsDisabled());
    }

    public function testWithoutEventsSupportsNesting(): void
    {
        $this->assertFalse(Model::eventsDisabled());

        Model::withoutEvents(function () {
            $this->assertTrue(Model::eventsDisabled());

            Model::withoutEvents(function () {
                $this->assertTrue(Model::eventsDisabled());
            });

            $this->assertTrue(Model::eventsDisabled());
        });

        $this->assertFalse(Model::eventsDisabled());
    }

    public function testWithoutEventsIsCoroutineIsolated(): void
    {
        $channel = new Channel(2);
        $waiter = new WaitGroup;

        $waiter->add(1);
        go(function () use ($channel, $waiter) {
            Model::withoutEvents(function () use ($channel) {
                $channel->push(['coroutine' => 1, 'disabled' => Model::eventsDisabled()]);
                usleep(50000);
            });
            $waiter->done();
        });

        $waiter->add(1);
        go(function () use ($channel, $waiter) {
            usleep(10000);
            $channel->push(['coroutine' => 2, 'disabled' => Model::eventsDisabled()]);
            $waiter->done();
        });

        $waiter->wait();
        $channel->close();

        $results = [];
        while (($result = $channel->pop()) !== false) {
            $results[$result['coroutine']] = $result['disabled'];
        }

        $this->assertTrue($results[1], 'Coroutine 1 should have events disabled');
        $this->assertFalse($results[2], 'Coroutine 2 should have events enabled (isolated context)');
    }

    public function testWithoutBroadcastingDisablesBroadcastingWithinCallback(): void
    {
        $this->assertTrue(Model::isBroadcasting());

        Model::withoutBroadcasting(function () {
            $this->assertFalse(Model::isBroadcasting());
        });

        $this->assertTrue(Model::isBroadcasting());
    }

    public function testWithoutBroadcastingRestoresStateAfterException(): void
    {
        $this->assertTrue(Model::isBroadcasting());
        $expectedException = new RuntimeException('Test exception');
        $broadcastingInsideCallback = null;
        $caughtException = null;

        try {
            Model::withoutBroadcasting(function () use ($expectedException, &$broadcastingInsideCallback): never {
                $broadcastingInsideCallback = Model::isBroadcasting();

                throw $expectedException;
            });
        } catch (RuntimeException $exception) {
            $caughtException = $exception;
        }

        $this->assertSame($expectedException, $caughtException);
        $this->assertFalse($broadcastingInsideCallback);
        $this->assertTrue(Model::isBroadcasting());
    }

    public function testWithoutBroadcastingSupportsNesting(): void
    {
        $this->assertTrue(Model::isBroadcasting());

        Model::withoutBroadcasting(function () {
            $this->assertFalse(Model::isBroadcasting());

            Model::withoutBroadcasting(function () {
                $this->assertFalse(Model::isBroadcasting());
            });

            $this->assertFalse(Model::isBroadcasting());
        });

        $this->assertTrue(Model::isBroadcasting());
    }

    public function testWithoutBroadcastingIsCoroutineIsolated(): void
    {
        $channel = new Channel(2);
        $waiter = new WaitGroup;

        $waiter->add(1);
        go(function () use ($channel, $waiter) {
            Model::withoutBroadcasting(function () use ($channel) {
                $channel->push(['coroutine' => 1, 'broadcasting' => Model::isBroadcasting()]);
                usleep(50000);
            });
            $waiter->done();
        });

        $waiter->add(1);
        go(function () use ($channel, $waiter) {
            usleep(10000);
            $channel->push(['coroutine' => 2, 'broadcasting' => Model::isBroadcasting()]);
            $waiter->done();
        });

        $waiter->wait();
        $channel->close();

        $results = [];
        while (($result = $channel->pop()) !== false) {
            $results[$result['coroutine']] = $result['broadcasting'];
        }

        $this->assertFalse($results[1], 'Coroutine 1 should have broadcasting disabled');
        $this->assertTrue($results[2], 'Coroutine 2 should have broadcasting enabled (isolated context)');
    }

    public function testWithoutTouchingDisablesTouchingWithinCallback(): void
    {
        $this->assertFalse(Model::isIgnoringTouch(CoroutineTestUser::class));

        Model::withoutTouching(function () {
            $this->assertTrue(Model::isIgnoringTouch(CoroutineTestUser::class));
        });

        $this->assertFalse(Model::isIgnoringTouch(CoroutineTestUser::class));
    }

    public function testWithoutTouchingOnSpecificModels(): void
    {
        $this->assertFalse(Model::isIgnoringTouch(CoroutineTestUser::class));

        Model::withoutTouchingOn([CoroutineTestUser::class], function () {
            $this->assertTrue(Model::isIgnoringTouch(CoroutineTestUser::class));
        });

        $this->assertFalse(Model::isIgnoringTouch(CoroutineTestUser::class));
    }

    public function testWithoutTouchingRestoresStateAfterException(): void
    {
        $this->assertFalse(Model::isIgnoringTouch(CoroutineTestUser::class));
        $expectedException = new RuntimeException('Test exception');
        $ignoringTouchInsideCallback = null;
        $caughtException = null;

        try {
            Model::withoutTouching(function () use ($expectedException, &$ignoringTouchInsideCallback): never {
                $ignoringTouchInsideCallback = Model::isIgnoringTouch(CoroutineTestUser::class);

                throw $expectedException;
            });
        } catch (RuntimeException $exception) {
            $caughtException = $exception;
        }

        $this->assertSame($expectedException, $caughtException);
        $this->assertTrue($ignoringTouchInsideCallback);
        $this->assertFalse(Model::isIgnoringTouch(CoroutineTestUser::class));
    }

    public function testWithoutTouchingSupportsNesting(): void
    {
        $this->assertFalse(Model::isIgnoringTouch(CoroutineTestUser::class));

        Model::withoutTouching(function () {
            $this->assertTrue(Model::isIgnoringTouch(CoroutineTestUser::class));

            Model::withoutTouching(function () {
                $this->assertTrue(Model::isIgnoringTouch(CoroutineTestUser::class));
            });

            $this->assertTrue(Model::isIgnoringTouch(CoroutineTestUser::class));
        });

        $this->assertFalse(Model::isIgnoringTouch(CoroutineTestUser::class));
    }

    public function testWithoutTouchingIsCoroutineIsolated(): void
    {
        $channel = new Channel(2);
        $waiter = new WaitGroup;

        $waiter->add(1);
        go(function () use ($channel, $waiter) {
            Model::withoutTouching(function () use ($channel) {
                $channel->push([
                    'coroutine' => 1,
                    'ignoring' => Model::isIgnoringTouch(CoroutineTestUser::class),
                ]);
                usleep(50000);
            });
            $waiter->done();
        });

        $waiter->add(1);
        go(function () use ($channel, $waiter) {
            usleep(10000);
            $channel->push([
                'coroutine' => 2,
                'ignoring' => Model::isIgnoringTouch(CoroutineTestUser::class),
            ]);
            $waiter->done();
        });

        $waiter->wait();
        $channel->close();

        $results = [];
        while (($result = $channel->pop()) !== false) {
            $results[$result['coroutine']] = $result['ignoring'];
        }

        $this->assertTrue($results[1], 'Coroutine 1 should be ignoring touch');
        $this->assertFalse($results[2], 'Coroutine 2 should NOT be ignoring touch (isolated context)');
    }

    public function testWithoutTimestampsDisablesTimestampsWithinCallback(): void
    {
        $this->assertFalse(Model::isIgnoringTimestamps(CoroutineTestUser::class));

        Model::withoutTimestamps(function () {
            $this->assertTrue(Model::isIgnoringTimestamps(CoroutineTestUser::class));
        });

        $this->assertFalse(Model::isIgnoringTimestamps(CoroutineTestUser::class));
    }

    public function testWithoutTimestampsRestoresStateAfterException(): void
    {
        $this->assertFalse(Model::isIgnoringTimestamps(CoroutineTestUser::class));
        $expectedException = new RuntimeException('Test exception');
        $ignoringTimestampsInsideCallback = null;
        $caughtException = null;

        try {
            Model::withoutTimestamps(function () use ($expectedException, &$ignoringTimestampsInsideCallback): never {
                $ignoringTimestampsInsideCallback = Model::isIgnoringTimestamps(CoroutineTestUser::class);

                throw $expectedException;
            });
        } catch (RuntimeException $exception) {
            $caughtException = $exception;
        }

        $this->assertSame($expectedException, $caughtException);
        $this->assertTrue($ignoringTimestampsInsideCallback);
        $this->assertFalse(Model::isIgnoringTimestamps(CoroutineTestUser::class));
    }

    public function testWithoutTimestampsSupportsNesting(): void
    {
        $this->assertFalse(Model::isIgnoringTimestamps(CoroutineTestUser::class));

        Model::withoutTimestamps(function () {
            $this->assertTrue(Model::isIgnoringTimestamps(CoroutineTestUser::class));

            Model::withoutTimestamps(function () {
                $this->assertTrue(Model::isIgnoringTimestamps(CoroutineTestUser::class));
            });

            $this->assertTrue(Model::isIgnoringTimestamps(CoroutineTestUser::class));
        });

        $this->assertFalse(Model::isIgnoringTimestamps(CoroutineTestUser::class));
    }

    public function testWithoutTimestampsIsCoroutineIsolated(): void
    {
        $channel = new Channel(2);
        $waiter = new WaitGroup;

        $waiter->add(1);
        go(function () use ($channel, $waiter) {
            Model::withoutTimestamps(function () use ($channel) {
                $channel->push([
                    'coroutine' => 1,
                    'ignoring' => Model::isIgnoringTimestamps(CoroutineTestUser::class),
                ]);
                usleep(50000);
            });
            $waiter->done();
        });

        $waiter->add(1);
        go(function () use ($channel, $waiter) {
            usleep(10000);
            $channel->push([
                'coroutine' => 2,
                'ignoring' => Model::isIgnoringTimestamps(CoroutineTestUser::class),
            ]);
            $waiter->done();
        });

        $waiter->wait();
        $channel->close();

        $results = [];
        while (($result = $channel->pop()) !== false) {
            $results[$result['coroutine']] = $result['ignoring'];
        }

        $this->assertTrue($results[1], 'Coroutine 1 should be ignoring timestamps');
        $this->assertFalse($results[2], 'Coroutine 2 should NOT be ignoring timestamps (isolated context)');
    }

    public function testWithoutAutomaticallyEagerLoadingRelationshipsRestoresNestedStateAfterException(): void
    {
        Model::automaticallyEagerLoadRelationships();
        $expectedException = new RuntimeException('Test exception');
        $caughtException = null;

        try {
            $result = Model::withoutAutomaticallyEagerLoadingRelationships(function () use ($expectedException, &$caughtException) {
                try {
                    Model::withoutAutomaticallyEagerLoadingRelationships(function () use ($expectedException): never {
                        $this->assertFalse(Model::isAutomaticallyEagerLoadingRelationships());

                        throw $expectedException;
                    });
                } catch (RuntimeException $exception) {
                    $caughtException = $exception;
                }

                $this->assertFalse(Model::isAutomaticallyEagerLoadingRelationships());

                return 'result';
            });

            $this->assertSame('result', $result);
            $this->assertSame($expectedException, $caughtException);
            $this->assertTrue(Model::isAutomaticallyEagerLoadingRelationships());
        } finally {
            Model::automaticallyEagerLoadRelationships(false);
        }
    }

    public function testWithoutAutomaticallyEagerLoadingRelationshipsIsCoroutineIsolated(): void
    {
        Model::automaticallyEagerLoadRelationships();

        try {
            [$suppressed, $isolated] = parallel([
                fn () => Model::withoutAutomaticallyEagerLoadingRelationships(function () {
                    usleep(50000);

                    return Model::isAutomaticallyEagerLoadingRelationships();
                }),
                function () {
                    usleep(10000);

                    return Model::isAutomaticallyEagerLoadingRelationships();
                },
            ]);

            $this->assertFalse($suppressed, 'Coroutine 1 should not automatically eager load relationships');
            $this->assertTrue($isolated, 'Coroutine 2 should keep the boot setting (isolated context)');
            $this->assertTrue(Model::isAutomaticallyEagerLoadingRelationships());
        } finally {
            Model::automaticallyEagerLoadRelationships(false);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSerializingTheSameModelInOverlappingCoroutinesKeepsBothRelationTrees(bool $copyContext): void
    {
        // The test's coroutine has a recursion guard of its own before the others start. A plain
        // conversion would not give it one: a model without loaded relations is not guarded.
        (new RecursionTestModel)->runRecursionGuard(static fn () => null);

        $model = new class extends Model {
            public ?Closure $onSerialize = null;

            public function attributesToArray(): array
            {
                $callback = $this->onSerialize;
                $this->onSerialize = null;
                $callback?->__invoke();

                return parent::attributesToArray();
            }
        };
        $model->setRawAttributes(['id' => 5]);
        $model->setRelation('self', $model);
        $entered = new Channel(1);
        $resume = new Channel(1);
        $model->onSerialize = static function () use ($entered, $resume): void {
            $entered->push(true);
            $resume->pop(2);
        };

        $results = parallel([
            fn () => $model->toArray(),
            static function () use ($model, $entered, $resume): array {
                $entered->pop(2);

                try {
                    return $model->toArray();
                } finally {
                    $resume->push(true);
                }
            },
        ], copyContext: $copyContext);

        $expected = ['id' => 5, 'self' => ['id' => 5]];
        $this->assertSame([$expected, $expected], $results);
    }

    public function testSerializationPassesStayInTheirCoroutine(): void
    {
        $convert = static function (): array {
            $passes = [];
            $children = [];
            $model = static function () use (&$passes, &$children): PassObservingModel {
                $model = new PassObservingModel;
                $model->whenSerialized = static function () use (&$passes, &$children): void {
                    $passes[] = SerializationPass::current();
                    $children[] = parallel([static fn () => SerializationPass::current()], copyContext: true)[0];
                    usleep(10000);
                };

                return $model;
            };

            (new Collection([$model(), $model()]))->toArray();

            return [$passes, $children];
        };

        [[$first, $firstChildren], [$second, $secondChildren], $outside] = parallel([
            $convert,
            $convert,
            static function (): ?SerializationPass {
                // The other two coroutines are in the middle of their conversions now.
                usleep(5000);
                $pass = null;
                $model = new PassObservingModel;
                $model->whenSerialized = static function () use (&$pass): void {
                    $pass = SerializationPass::current();
                };
                $model->toArray();

                return $pass;
            },
        ]);

        $this->assertInstanceOf(SerializationPass::class, $first[0]);
        $this->assertSame($first[0], $first[1]);
        $this->assertInstanceOf(SerializationPass::class, $second[0]);
        $this->assertSame($second[0], $second[1]);
        $this->assertNotSame($first[0], $second[0]);
        $this->assertSame([null, null], $firstChildren);
        $this->assertSame([null, null], $secondChildren);
        $this->assertNull($outside);
    }

    public function testWithoutRecursionIsCoroutineIsolated(): void
    {
        $model = new RecursionTestModel;
        $counter = $this->newRecursionCounter();
        $results = [];
        $channel = new Channel(2);
        $waiter = new WaitGroup;

        $callback = function () use ($counter): int {
            usleep(50000);
            return ++$counter->value;
        };

        $waiter->add(1);
        go(function () use ($model, $callback, $channel, $waiter): void {
            $channel->push([
                'coroutine' => 1,
                'result' => $model->runRecursionGuard($callback, -1),
            ]);
            $waiter->done();
        });

        $waiter->add(1);
        go(function () use ($model, $callback, $channel, $waiter): void {
            usleep(10000);
            $channel->push([
                'coroutine' => 2,
                'result' => $model->runRecursionGuard($callback, -1),
            ]);
            $waiter->done();
        });

        $waiter->wait();
        $channel->close();

        while (($result = $channel->pop()) !== false) {
            $results[$result['coroutine']] = $result['result'];
        }

        sort($results);

        $this->assertSame([1, 2], $results);
        $this->assertSame(2, $counter->value);
    }

    public function testAllStateMethodsAreCoroutineIsolated(): void
    {
        $channel = new Channel(2);
        $waiter = new WaitGroup;

        $waiter->add(1);
        go(function () use ($channel, $waiter) {
            Model::withoutEvents(function () use ($channel) {
                Model::withoutBroadcasting(function () use ($channel) {
                    Model::withoutTouching(function () use ($channel) {
                        Model::withoutTimestamps(function () use ($channel) {
                            $channel->push([
                                'coroutine' => 1,
                                'eventsDisabled' => Model::eventsDisabled(),
                                'broadcasting' => Model::isBroadcasting(),
                                'ignoringTouch' => Model::isIgnoringTouch(CoroutineTestUser::class),
                                'ignoringTimestamps' => Model::isIgnoringTimestamps(CoroutineTestUser::class),
                            ]);
                            usleep(50000);
                        });
                    });
                });
            });
            $waiter->done();
        });

        $waiter->add(1);
        go(function () use ($channel, $waiter) {
            usleep(10000);
            $channel->push([
                'coroutine' => 2,
                'eventsDisabled' => Model::eventsDisabled(),
                'broadcasting' => Model::isBroadcasting(),
                'ignoringTouch' => Model::isIgnoringTouch(CoroutineTestUser::class),
                'ignoringTimestamps' => Model::isIgnoringTimestamps(CoroutineTestUser::class),
            ]);
            $waiter->done();
        });

        $waiter->wait();
        $channel->close();

        $results = [];
        while (($result = $channel->pop()) !== false) {
            $results[$result['coroutine']] = $result;
        }

        $this->assertTrue($results[1]['eventsDisabled'], 'Coroutine 1: events should be disabled');
        $this->assertFalse($results[1]['broadcasting'], 'Coroutine 1: broadcasting should be disabled');
        $this->assertTrue($results[1]['ignoringTouch'], 'Coroutine 1: should be ignoring touch');
        $this->assertTrue($results[1]['ignoringTimestamps'], 'Coroutine 1: should be ignoring timestamps');

        $this->assertFalse($results[2]['eventsDisabled'], 'Coroutine 2: events should be enabled');
        $this->assertTrue($results[2]['broadcasting'], 'Coroutine 2: broadcasting should be enabled');
        $this->assertFalse($results[2]['ignoringTouch'], 'Coroutine 2: should NOT be ignoring touch');
        $this->assertFalse($results[2]['ignoringTimestamps'], 'Coroutine 2: should NOT be ignoring timestamps');
    }

    private function newRecursionCounter(): object
    {
        return new class {
            public int $value = 0;
        };
    }
}

class CoroutineTestUser extends Model
{
    protected ?string $table = 'tmp_users';

    protected array $fillable = ['name', 'email'];

    public static array $eventLog = [];
}

class PassObservingModel extends Model
{
    public ?Closure $whenSerialized = null;

    public function attributesToArray(): array
    {
        $this->whenSerialized?->__invoke();

        return parent::attributesToArray();
    }
}

class RecursionTestModel extends Model
{
    public function runRecursionGuard(callable $callback, mixed $default = null): mixed
    {
        return $this->withoutRecursion($callback, $default);
    }
}
