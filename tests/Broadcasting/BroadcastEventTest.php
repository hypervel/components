<?php

declare(strict_types=1);

namespace Hypervel\Tests\Broadcasting;

use Exception;
use Hypervel\Broadcasting\BroadcastEvent;
use Hypervel\Broadcasting\InteractsWithBroadcasting;
use Hypervel\Broadcasting\UniqueBroadcastEvent;
use Hypervel\Bus\Queueable;
use Hypervel\Contracts\Broadcasting\Broadcaster;
use Hypervel\Contracts\Broadcasting\Factory as BroadcastingFactory;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Queue\Attributes\Backoff;
use Hypervel\Queue\Attributes\UniqueFor;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Throwable;

use function get_object_vars;

class BroadcastEventTest extends TestCase
{
    use VerifiesDoubles;

    public function testMagicFieldsDoNotConfigureTheBroadcastJob(): void
    {
        $event = new class extends TestBroadcastEvent {
            public function __isset(string $name): bool
            {
                return $name === 'uniqueId' || $name === 'afterCommit';
            }

            public function __get(string $name): string|bool
            {
                return $name === 'uniqueId' ? 'dynamic' : true;
            }
        };

        $job = new UniqueBroadcastEvent($event);
        $this->assertSame('', $job->uniqueId);
        $this->assertNull($job->afterCommit);
    }

    public function testUniqueBroadcastDefaultsOnlyUnsetOptions(): void
    {
        $event = new class extends TestBroadcastEventWithUniqueForAttribute {
            public ?bool $afterCommit;

            public string $uniqueId;

            public function uniqueFor(): ?int
            {
                return null;
            }
        };

        $job = new UniqueBroadcastEvent($event);
        $this->assertNull($job->afterCommit);
        $this->assertSame('', $job->uniqueId);
        $this->assertSame(0, $job->uniqueFor);

        $event->afterCommit = false;
        $event->uniqueId = '0';
        $job = new UniqueBroadcastEvent($event);
        $this->assertFalse($job->afterCommit);
        $this->assertSame('0', $job->uniqueId);
    }

    public function testUniqueBroadcastEventReadsUniqueForAttribute(): void
    {
        $job = new UniqueBroadcastEvent(new TestBroadcastEventWithUniqueForAttribute);

        $this->assertSame(60, $job->uniqueFor);
    }

    public function testUniqueBroadcastEventReadsInheritedUniqueForAttribute(): void
    {
        $job = new UniqueBroadcastEvent(new TestBroadcastEventWithInheritedUniqueFor);

        $this->assertSame(60, $job->uniqueFor);
    }

    public function testUniqueBroadcastEventUniqueForMethodOverridesAttribute(): void
    {
        $job = new UniqueBroadcastEvent(new TestBroadcastEventWithUniqueForMethod);

        $this->assertSame(120, $job->uniqueFor);
    }

    public function testUniqueBroadcastEventChildPropertyOverridesInheritedAttribute(): void
    {
        $job = new UniqueBroadcastEvent(new TestBroadcastEventWithUniqueForProperty);

        $this->assertSame(180, $job->uniqueFor);
    }

    public function testBasicEventBroadcastParameterFormatting(): void
    {
        $broadcaster = Double::for(Broadcaster::class)->strict();

        $broadcaster->expects('broadcast')->with(
            ['test-channel'],
            TestBroadcastEvent::class,
            ['firstName' => 'Taylor', 'lastName' => 'Otwell', 'collection' => ['foo' => 'bar']]
        );

        $manager = Double::for(BroadcastingFactory::class)->strict();

        $manager->expects('connection')->with(null)->returns($broadcaster);

        $event = new TestBroadcastEvent;

        (new BroadcastEvent($event))->handle($manager);
    }

    public function testManualParameterSpecification(): void
    {
        $broadcaster = Double::for(Broadcaster::class)->strict();

        $broadcaster->expects('broadcast')->with(
            ['test-channel'],
            TestBroadcastEventWithManualData::class,
            ['name' => 'Taylor', 'socket' => null]
        );

        $manager = Double::for(BroadcastingFactory::class)->strict();

        $manager->expects('connection')->with(null)->returns($broadcaster);

        $event = new TestBroadcastEventWithManualData;

        (new BroadcastEvent($event))->handle($manager);
    }

    public function testUninitializedPublicPropertiesAreOmittedFromThePayload(): void
    {
        $event = new class extends TestBroadcastEvent {
            use Queueable;

            public string $uninitialized;

            public ?string $optional = null;
        };

        $payload = get_object_vars($event);
        $payload['collection'] = ['foo' => 'bar'];

        $broadcaster = Double::for(Broadcaster::class)->strict();
        $broadcaster->expects('broadcast')->with(
            ['test-channel'],
            $event::class,
            Argument::satisfies(static fn (array $actual): bool => $actual == $payload),
        );
        $manager = Double::for(BroadcastingFactory::class)->strict();
        $manager->expects('connection')->with(null)->returns($broadcaster);

        (new BroadcastEvent($event))->handle($manager);
    }

    public function testSpecificBroadcasterGiven(): void
    {
        $broadcaster = Double::for(Broadcaster::class)->strict();

        $broadcaster->expects('broadcast');

        $manager = Double::for(BroadcastingFactory::class)->strict();

        $manager->expects('connection')->with('log')->returns($broadcaster);

        $event = new TestBroadcastEventWithSpecificBroadcaster;

        (new BroadcastEvent($event))->handle($manager);
    }

    public function testSpecificChannelsPerConnection(): void
    {
        $broadcaster = Double::for(Broadcaster::class)->strict();

        $broadcaster->expects('broadcast')->with(
            ['first-channel'],
            TestBroadcastEventWithChannelsPerConnection::class,
            ['firstName' => 'Taylor', 'lastName' => 'Otwell', 'collection' => ['foo' => 'bar']]
        );

        $broadcaster->expects('broadcast')->with(
            ['second-channel'],
            TestBroadcastEventWithChannelsPerConnection::class,
            ['firstName' => 'Taylor']
        );

        $manager = Double::for(BroadcastingFactory::class)->strict();

        $manager->expects('connection')->with('first_connection')->returns($broadcaster);
        $manager->expects('connection')->with('second_connection')->returns($broadcaster);

        $event = new TestBroadcastEventWithChannelsPerConnection;

        (new BroadcastEvent($event))->handle($manager);
    }

    public function testBroadcastAsStringIsUsedAsEventName(): void
    {
        $this->assertEventBroadcastsAs(
            new TestBroadcastEventWithStringName,
            'custom-name',
        );
    }

    public function testBroadcastAsBackedEnumResolvesToValue(): void
    {
        $this->assertEventBroadcastsAs(
            new TestBroadcastEventWithEnumName,
            'custom-enum-name',
        );
    }

    public function testBroadcastAsIntegerBackedEnumZeroResolvesToStringValue(): void
    {
        $this->assertEventBroadcastsAs(
            new TestBroadcastEventWithIntegerEnumName,
            '0',
        );
    }

    public function testBroadcastAsUnitEnumResolvesToName(): void
    {
        $this->assertEventBroadcastsAs(
            new TestBroadcastEventWithUnitEnumName,
            'Custom',
        );
    }

    public function testSingleStringChannelIsBroadcast(): void
    {
        $broadcaster = Double::for(Broadcaster::class)->strict();
        $broadcaster->expects('broadcast')
            ->with(['test-channel'], TestBroadcastEventWithStringChannel::class, Argument::type('array'));

        $manager = Double::for(BroadcastingFactory::class)->strict();
        $manager->expects('connection')->with(null)->returns($broadcaster);

        (new BroadcastEvent(new TestBroadcastEventWithStringChannel))->handle($manager);
    }

    public function testCloningPreservesEnumEventIdentity(): void
    {
        $job = new BroadcastEvent(TestBroadcastEventName::Custom);

        $clone = clone $job;

        $this->assertSame($job->event, $clone->event);
    }

    public function testCloningIsolatesOrdinaryEventObjects(): void
    {
        $job = new BroadcastEvent(new TestBroadcastEvent);

        $clone = clone $job;

        $this->assertNotSame($job->event, $clone->event);
    }

    public function testMiddlewareProxiesMiddlewareFromUnderlyingEvent(): void
    {
        $event = new class {
            /**
             * Get the middleware for the event.
             */
            public function middleware(): array
            {
                return ['foo', 'bar'];
            }
        };

        $job = new BroadcastEvent($event);

        $this->assertSame(['foo', 'bar'], $job->middleware());
    }

    public function testDeletesWhenMissingModelsByDefault(): void
    {
        $job = new BroadcastEvent(new TestBroadcastEvent);

        $this->assertTrue($job->deleteWhenMissingModels);
    }

    public function testDeletingWhenMissingModelsCanBeDisabled(): void
    {
        $event = new class {
            public bool $deleteWhenMissingModels = false;
        };

        $job = new BroadcastEvent($event);

        $this->assertFalse($job->deleteWhenMissingModels);
    }

    public function testMiddlewareProxiesFailedHandlerFromUnderlyingEvent(): void
    {
        $event = new class {
            public ?Throwable $failedWith = null;

            /**
             * Handle a job failure.
             */
            public function failed(?Throwable $e = null): void
            {
                $this->failedWith = $e;
            }
        };

        $job = new BroadcastEvent($event);

        $job->failed($exception = new Exception);

        $this->assertSame($exception, $event->failedWith);
    }

    public function testArrayBackoffIsReadFromTheUnderlyingEvent(): void
    {
        $job = new BroadcastEvent(new TestBroadcastEventWithArrayBackoff);

        $this->assertSame([1, 5, 10], $job->backoff);
    }

    public function testVariadicBackoffIsReadFromTheUnderlyingEvent(): void
    {
        $job = new BroadcastEvent(new TestBroadcastEventWithVariadicBackoff);

        $this->assertSame([1, 5, 10], $job->backoff);
    }

    /**
     * Assert an event uses the expected broadcast name.
     */
    protected function assertEventBroadcastsAs(object $event, string $name): void
    {
        $broadcaster = Double::for(Broadcaster::class)->strict();
        $broadcaster->expects('broadcast')->with(
            ['test-channel'],
            $name,
            ['firstName' => 'Taylor', 'lastName' => 'Otwell', 'collection' => ['foo' => 'bar']]
        );

        $manager = Double::for(BroadcastingFactory::class)->strict();
        $manager->expects('connection')->with(null)->returns($broadcaster);

        (new BroadcastEvent($event))->handle($manager);
    }
}

#[UniqueFor(60)]
class TestBroadcastEventWithUniqueForAttribute extends TestBroadcastEvent
{
}

class TestBroadcastEventWithInheritedUniqueFor extends TestBroadcastEventWithUniqueForAttribute
{
}

class TestBroadcastEventWithUniqueForMethod extends TestBroadcastEventWithUniqueForAttribute
{
    /**
     * Get the uniqueness lifetime.
     */
    public function uniqueFor(): int
    {
        return 120;
    }
}

class TestBroadcastEventWithUniqueForProperty extends TestBroadcastEventWithUniqueForAttribute
{
    public int $uniqueFor = 180;
}

class TestBroadcastEvent
{
    public string $firstName = 'Taylor';

    public string $lastName = 'Otwell';

    public ?Collection $collection = null;

    private string $title = 'Developer';

    /**
     * Create a new event instance.
     */
    public function __construct()
    {
        $this->collection = collect(['foo' => 'bar']);
    }

    /**
     * Get the channels the event should broadcast on.
     */
    public function broadcastOn(): array|string
    {
        return ['test-channel'];
    }
}

class TestBroadcastEventWithStringName extends TestBroadcastEvent
{
    /**
     * Get the broadcast event name.
     */
    public function broadcastAs(): string
    {
        return 'custom-name';
    }
}

class TestBroadcastEventWithEnumName extends TestBroadcastEvent
{
    /**
     * Get the broadcast event name.
     */
    public function broadcastAs(): TestBroadcastEventName
    {
        return TestBroadcastEventName::Custom;
    }
}

class TestBroadcastEventWithIntegerEnumName extends TestBroadcastEvent
{
    /**
     * Get the broadcast event name.
     */
    public function broadcastAs(): TestBroadcastIntegerEventName
    {
        return TestBroadcastIntegerEventName::Zero;
    }
}

class TestBroadcastEventWithUnitEnumName extends TestBroadcastEvent
{
    /**
     * Get the broadcast event name.
     */
    public function broadcastAs(): TestBroadcastUnitEventName
    {
        return TestBroadcastUnitEventName::Custom;
    }
}

class TestBroadcastEventWithStringChannel extends TestBroadcastEvent implements ShouldBroadcast
{
    /**
     * Get the channel the event should broadcast on.
     */
    public function broadcastOn(): string
    {
        return 'test-channel';
    }
}

enum TestBroadcastEventName: string
{
    case Custom = 'custom-enum-name';
}

enum TestBroadcastIntegerEventName: int
{
    case Zero = 0;
}

enum TestBroadcastUnitEventName
{
    case Custom;
}

class TestBroadcastEventWithManualData extends TestBroadcastEvent
{
    /**
     * Get the data to broadcast.
     */
    public function broadcastWith(): array
    {
        return ['name' => 'Taylor'];
    }
}

class TestBroadcastEventWithSpecificBroadcaster extends TestBroadcastEvent
{
    use InteractsWithBroadcasting;

    /**
     * Create a new event instance.
     */
    public function __construct()
    {
        $this->broadcastVia('log');
    }
}

class TestBroadcastEventWithChannelsPerConnection extends TestBroadcastEvent
{
    /**
     * Get the connections to broadcast on.
     */
    public function broadcastConnections(): array
    {
        return [
            'first_connection',
            'second_connection',
        ];
    }

    /**
     * Get the data to broadcast.
     */
    public function broadcastWith(): array
    {
        return [
            'first_connection' => [
                'firstName' => 'Taylor',
                'lastName' => 'Otwell',
                'collection' => ['foo' => 'bar'],
            ],
            'second_connection' => [
                'firstName' => 'Taylor',
            ],
        ];
    }

    /**
     * Get the channels the event should broadcast on.
     */
    public function broadcastOn(): array
    {
        return [
            'first_connection' => ['first-channel'],
            'second_connection' => ['second-channel'],
        ];
    }
}

#[Backoff([1, 5, 10])]
class TestBroadcastEventWithArrayBackoff extends TestBroadcastEvent
{
}

#[Backoff(1, 5, 10)]
class TestBroadcastEventWithVariadicBackoff extends TestBroadcastEvent
{
}
