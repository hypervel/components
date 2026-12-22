<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Closure;
use Hypervel\Broadcasting\AnonymousEvent;
use Hypervel\Broadcasting\BroadcastEvent;
use Hypervel\Broadcasting\Channel;
use Hypervel\Broadcasting\PendingBroadcast;
use Hypervel\Contracts\Broadcasting\Broadcaster;
use Hypervel\Contracts\Broadcasting\Factory as BroadcastingFactory;
use Hypervel\Contracts\Broadcasting\HasBroadcastChannel;
use Hypervel\Database\Eloquent\BroadcastableModelEventOccurred;
use Hypervel\Database\Eloquent\BroadcastsEvents;
use Hypervel\Database\Eloquent\BroadcastsEventsAfterCommit;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Http\Request;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\ExpectationFailedException;
use UnitEnum;

use function count;
use function is_null;

class DatabaseEloquentBroadcastingTest extends DatabaseTestCase
{
    /**
     * Create the tables used by the tests.
     */
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('test_eloquent_broadcasting_users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function testUnsetBroadcastOptionsIgnoreModelAttributesAndKeepTheCommitPolicy(): void
    {
        $model = new class extends Model {
            use BroadcastsEventsAfterCommit;

            public ?string $broadcastConnection;

            public ?string $broadcastQueue;

            public bool $broadcastAfterCommit;
        };
        $model->setRawAttributes([
            'broadcastConnection' => 'other',
            'broadcastQueue' => 'other',
            'broadcastAfterCommit' => false,
        ]);

        $event = $model->newBroadcastableModelEvent('created');
        $this->assertNull($event->connection);
        $this->assertNull($event->queue);
        $this->assertTrue($event->afterCommit);

        $model->broadcastAfterCommit = false;
        $this->assertFalse($model->newBroadcastableModelEvent('updated')->afterCommit);
    }

    public function testBasicBroadcasting(): void
    {
        Event::fake([BroadcastableModelEventOccurred::class]);

        $model = new TestEloquentBroadcastUser;
        $model->name = 'Taylor';
        $model->save();

        Event::assertDispatched(function (BroadcastableModelEventOccurred $event): bool {
            return $event->model instanceof TestEloquentBroadcastUser
                    && count($event->broadcastOn()) === 1
                    && $event->model->name === 'Taylor'
                    && $event->broadcastOn()[0]->name === "private-Hypervel.Tests.Integration.Database.TestEloquentBroadcastUser.{$event->model->id}";
        });
    }

    public function testChannelRouteFormatting(): void
    {
        $model = new TestEloquentBroadcastUser;

        $this->assertSame('Hypervel.Tests.Integration.Database.TestEloquentBroadcastUser.{testEloquentBroadcastUser}', $model->broadcastChannelRoute());
    }

    public function testBroadcastingOnModelTrashing(): void
    {
        Event::fake([BroadcastableModelEventOccurred::class]);

        $model = new SoftDeletableTestEloquentBroadcastUser;
        $model->name = 'Bean';
        $model->saveQuietly();

        $model->delete();

        Event::assertDispatched(function (BroadcastableModelEventOccurred $event): bool {
            return $event->model instanceof SoftDeletableTestEloquentBroadcastUser
                && $event->event() === 'trashed'
                && count($event->broadcastOn()) === 1
                && $event->model->name === 'Bean'
                && $event->broadcastOn()[0]->name === "private-Hypervel.Tests.Integration.Database.SoftDeletableTestEloquentBroadcastUser.{$event->model->id}";
        });

        $model->restore();

        Event::assertDispatched(fn (BroadcastableModelEventOccurred $event) => $event->model === $model && $event->event() === 'restored');
    }

    public function testBroadcastingForSpecificEventsOnly(): void
    {
        Event::fake([BroadcastableModelEventOccurred::class]);

        $model = new TestEloquentBroadcastUserOnSpecificEventsOnly;
        $model->name = 'James';
        $model->save();

        Event::assertDispatched(function (BroadcastableModelEventOccurred $event): bool {
            return $event->model instanceof TestEloquentBroadcastUserOnSpecificEventsOnly
                && $event->event() === 'created'
                && count($event->broadcastOn()) === 1
                && $event->model->name === 'James'
                && $event->broadcastOn()[0]->name === "private-Hypervel.Tests.Integration.Database.TestEloquentBroadcastUserOnSpecificEventsOnly.{$event->model->id}";
        });

        $model->name = 'Graham';
        $model->save();

        Event::assertNotDispatched(function (BroadcastableModelEventOccurred $event): bool {
            return $event->model instanceof TestEloquentBroadcastUserOnSpecificEventsOnly
                && $event->model->name === 'Graham'
                && $event->event() === 'updated';
        });
    }

    public function testBroadcastNameDefault(): void
    {
        Event::fake([BroadcastableModelEventOccurred::class]);

        $model = new TestEloquentBroadcastUser;
        $model->name = 'Mohamed';
        $model->save();

        Event::assertDispatched(function (BroadcastableModelEventOccurred $event): bool {
            return $event->model instanceof TestEloquentBroadcastUser
                && $event->model->name === 'Mohamed'
                && $event->broadcastAs() === 'TestEloquentBroadcastUserCreated'
                && $this->assertHandldedBroadcastableEvent($event, function (array $channels, string $eventName, array $payload): bool {
                    return $eventName === 'TestEloquentBroadcastUserCreated';
                });
        });
    }

    public function testBroadcastNameCanBeDefined(): void
    {
        Event::fake([BroadcastableModelEventOccurred::class]);

        $model = new TestEloquentBroadcastUserWithSpecificBroadcastName;
        $model->name = 'Nuno';
        $model->save();

        Event::assertDispatched(function (BroadcastableModelEventOccurred $event): bool {
            return $event->model instanceof TestEloquentBroadcastUserWithSpecificBroadcastName
                && $event->model->name === 'Nuno'
                && $event->broadcastAs() === 'foo'
                && $this->assertHandldedBroadcastableEvent($event, function (array $channels, string $eventName, array $payload): bool {
                    return $eventName === 'foo';
                });
        });

        $model->name = 'Dries';
        $model->save();

        Event::assertDispatched(function (BroadcastableModelEventOccurred $event): bool {
            return $event->model instanceof TestEloquentBroadcastUserWithSpecificBroadcastName
                && $event->model->name === 'Dries'
                && $event->broadcastAs() === 'TestEloquentBroadcastUserWithSpecificBroadcastNameUpdated'
                && $this->assertHandldedBroadcastableEvent($event, function (array $channels, string $eventName, array $payload): bool {
                    return $eventName === 'TestEloquentBroadcastUserWithSpecificBroadcastNameUpdated';
                });
        });
    }

    public function testBroadcastPayloadDefault(): void
    {
        Event::fake([BroadcastableModelEventOccurred::class]);

        $model = new TestEloquentBroadcastUser;
        $model->name = 'Nuno';
        $model->save();

        Event::assertDispatched(function (BroadcastableModelEventOccurred $event): bool {
            return $event->model instanceof TestEloquentBroadcastUser
                && $event->model->name === 'Nuno'
                && is_null($event->broadcastWith())
                && $this->assertHandldedBroadcastableEvent($event, function (array $channels, string $eventName, array $payload): bool {
                    return Arr::has($payload, ['model', 'connection', 'queue', 'socket']);
                });
        });
    }

    public function testBroadcastPayloadCanBeDefined(): void
    {
        Event::fake([BroadcastableModelEventOccurred::class]);

        $model = new TestEloquentBroadcastUserWithSpecificBroadcastPayload;
        $model->name = 'Dries';
        $model->save();

        Event::assertDispatched(function (BroadcastableModelEventOccurred $event): bool {
            return $event->model instanceof TestEloquentBroadcastUserWithSpecificBroadcastPayload
                && $event->model->name === 'Dries'
                && $event->broadcastWith() === ['foo' => 'bar']
                && $this->assertHandldedBroadcastableEvent($event, function (array $channels, string $eventName, array $payload): bool {
                    return Arr::has($payload, ['foo', 'socket']);
                });
        });

        $model->name = 'Graham';
        $model->save();

        Event::assertDispatched(function (BroadcastableModelEventOccurred $event): bool {
            return $event->model instanceof TestEloquentBroadcastUserWithSpecificBroadcastPayload
                && $event->model->name === 'Graham'
                && is_null($event->broadcastWith())
                && $this->assertHandldedBroadcastableEvent($event, function (array $channels, string $eventName, array $payload): bool {
                    return Arr::has($payload, ['model', 'connection', 'queue', 'socket']);
                });
        });
    }

    /**
     * Assert the event is broadcast with the expected channels and payload.
     */
    private function assertHandldedBroadcastableEvent(BroadcastableModelEventOccurred $event, Closure $closure): bool
    {
        $broadcaster = new class($closure) implements Broadcaster {
            public int $broadcasts = 0;

            /**
             * Create a broadcaster that checks each broadcast with the given callback.
             */
            public function __construct(protected Closure $closure)
            {
            }

            /**
             * Authenticate the incoming request for a given channel.
             */
            public function auth(Request $request): mixed
            {
                return null;
            }

            /**
             * Return the valid authentication response.
             */
            public function validAuthenticationResponse(Request $request, mixed $result): mixed
            {
                return null;
            }

            /**
             * Broadcast the given event.
             */
            public function broadcast(array $channels, string $event, array $payload = []): void
            {
                ++$this->broadcasts;

                if (! ($this->closure)($channels, $event, $payload)) {
                    throw new ExpectationFailedException('Broadcast arguments did not match.');
                }
            }

            /**
             * Register a channel authenticator.
             */
            public function channel(HasBroadcastChannel|string $channel, callable|string $callback, array $options = []): static
            {
                return $this;
            }

            /**
             * Get all of the registered channels.
             */
            public function getChannels(): Collection
            {
                return new Collection;
            }
        };

        $manager = new class($broadcaster) implements BroadcastingFactory {
            public array $requested = [];

            /**
             * Create a broadcasting factory that returns the given broadcaster.
             */
            public function __construct(protected Broadcaster $broadcaster)
            {
            }

            /**
             * Get a broadcaster implementation by name.
             */
            public function connection(UnitEnum|string|null $name = null): Broadcaster
            {
                $this->requested[] = $name;

                return $this->broadcaster;
            }

            /**
             * Begin broadcasting an event.
             */
            public function event(mixed $event = null): PendingBroadcast
            {
                throw new LogicException('Events cannot be broadcast.');
            }

            /**
             * Queue the given event for broadcast.
             */
            public function queue(mixed $event): void
            {
                throw new LogicException('Events cannot be queued.');
            }

            /**
             * Begin sending an anonymous broadcast to the given channels.
             */
            public function on(array|Channel|string $channels): AnonymousEvent
            {
                throw new LogicException('Anonymous events cannot be broadcast.');
            }

            /**
             * Begin sending an anonymous broadcast to the given private channel.
             */
            public function private(string $channel): AnonymousEvent
            {
                throw new LogicException('Anonymous events cannot be broadcast.');
            }

            /**
             * Begin sending an anonymous broadcast to the given presence channel.
             */
            public function presence(string $channel): AnonymousEvent
            {
                throw new LogicException('Anonymous events cannot be broadcast.');
            }
        };

        (new BroadcastEvent($event))->handle($manager);

        $this->assertSame(1, $broadcaster->broadcasts);
        $this->assertSame([null], $manager->requested);

        return true;
    }
}

class TestEloquentBroadcastUser extends Model
{
    use BroadcastsEvents;

    protected ?string $table = 'test_eloquent_broadcasting_users';
}

class SoftDeletableTestEloquentBroadcastUser extends Model
{
    use BroadcastsEvents;
    use SoftDeletes;

    protected ?string $table = 'test_eloquent_broadcasting_users';
}

class TestEloquentBroadcastUserOnSpecificEventsOnly extends Model
{
    use BroadcastsEvents;

    protected ?string $table = 'test_eloquent_broadcasting_users';

    /**
     * Get the channels for the model event.
     */
    public function broadcastOn(string $event): ?array
    {
        switch ($event) {
            case 'created':
                return [$this];
        }

        return null;
    }
}

class TestEloquentBroadcastUserWithSpecificBroadcastName extends Model
{
    use BroadcastsEvents;

    protected ?string $table = 'test_eloquent_broadcasting_users';

    /**
     * Get the custom broadcast name for the model event.
     */
    public function broadcastAs(string $event): ?string
    {
        switch ($event) {
            case 'created':
                return 'foo';
        }

        return null;
    }
}

class TestEloquentBroadcastUserWithSpecificBroadcastPayload extends Model
{
    use BroadcastsEvents;

    protected ?string $table = 'test_eloquent_broadcasting_users';

    /**
     * Get the custom broadcast payload for the model event.
     */
    public function broadcastWith(string $event): ?array
    {
        switch ($event) {
            case 'created':
                return ['foo' => 'bar'];
        }

        return null;
    }
}
