<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Watchers;

use Closure;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Auth\User;
use Hypervel\Support\Facades\Event;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\Watchers\EventWatcher;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Telescope\FeatureTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Telescope\Dummies\DummyEvent;
use Telescope\Dummies\DummyEventListener;
use Telescope\Dummies\DummyEventSubscriber;
use Telescope\Dummies\DummyEventWithObject;
use Telescope\Dummies\DummyInvokableEventListener;
use Telescope\Dummies\DummyObject;
use Telescope\Dummies\IgnoredEvent;

#[WithConfig('telescope.watchers', [
    EventWatcher::class => [
        'enabled' => true,
        'ignore' => [
            IgnoredEvent::class,
        ],
    ],
])]
class EventWatcherTest extends FeatureTestCase
{
    public function testEventWatcherRegistersAnyEvents(): void
    {
        Event::listen(DummyEvent::class, function ($payload) {
        });

        event(new DummyEvent);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::EVENT, $entry->type);
        $this->assertSame(DummyEvent::class, $entry->content['name']);
    }

    public function testEventWatcherStoresPayloads(): void
    {
        Event::listen(DummyEvent::class, function ($payload) {
        });

        event(new DummyEvent('Telescope', 'Laravel', 'PHP'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::EVENT, $entry->type);
        $this->assertSame(DummyEvent::class, $entry->content['name']);
        $this->assertArrayHasKey('data', $entry->content['payload']);
        $this->assertContains('Telescope', $entry->content['payload']['data']);
        $this->assertContains('Laravel', $entry->content['payload']['data']);
        $this->assertContains('PHP', $entry->content['payload']['data']);
    }

    public function testClassNamedEventCanCarryANonObjectPayload(): void
    {
        Event::dispatch(DummyEvent::class, ['text']);

        $this->assertSame(['text'], $this->loadTelescopeEntries()->sole()->content['payload']);
    }

    public function testStringEventFormatsModelsAndObjectsConsistentlyAcrossArgumentPositions(): void
    {
        $user = (new User)->forceFill(['id' => 42, 'email' => 'private@example.com']);
        $object = new DummyObject;
        Event::dispatch('user.updated', [$user, $object, 'user' => $user, 'object' => $object]);

        $payload = $this->loadTelescopeEntries()->sole()->content['payload'];
        $this->assertSame(User::class . ':42', $payload[0]);
        $this->assertSame($payload[0], $payload['user']);
        $this->assertSame(['Telescope', 'Laravel', 'PHP'], $payload[1]['properties']);
        $this->assertSame($payload[1], $payload['object']);
    }

    public function testEventCredentialsAreMaskedInStorage(): void
    {
        Telescope::hideFields(['credentials.pin']);
        Event::dispatch('account.updated', [['current_password' => 'private'], (object) ['credentials' => ['pin' => '1234']]]);

        $payload = $this->loadTelescopeEntries()->sole()->content['payload'];
        $this->assertSame(['current_password' => '********'], $payload[0]);
        $this->assertSame('********', $payload[1]['properties']['credentials']['pin']);
    }

    public function testEventWatcherWithObjectPropertyCallsFormatForTelescopeMethodIfItExists(): void
    {
        Event::listen(DummyEventWithObject::class, function ($payload) {
        });

        event(new DummyEventWithObject);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::EVENT, $entry->type);
        $this->assertSame(DummyEventWithObject::class, $entry->content['name']);
        $this->assertArrayHasKey('thing', $entry->content['payload']);
        $this->assertSame(DummyObject::class, $entry->content['payload']['thing']['class']);
        $this->assertContains('Telescope', $entry->content['payload']['thing']['properties']);
        $this->assertContains('Laravel', $entry->content['payload']['thing']['properties']);
        $this->assertContains('PHP', $entry->content['payload']['thing']['properties']);
    }

    public function testEventWatcherRegistersEventsAndStoresPayloadsWithSubscriberMethods(): void
    {
        Event::listen(DummyEvent::class, DummyEventSubscriber::class . '@handleDummyEvent');

        event(new DummyEvent('Telescope', 'Laravel', 'PHP'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::EVENT, $entry->type);
        $this->assertSame(DummyEvent::class, $entry->content['name']);
        $this->assertArrayHasKey('data', $entry->content['payload']);
        $this->assertContains('Telescope', $entry->content['payload']['data']);
        $this->assertContains('Laravel', $entry->content['payload']['data']);
        $this->assertContains('PHP', $entry->content['payload']['data']);
    }

    public function testEventWatcherRegistersEventsAndStoresPayloadsWithSubscriberClasses(): void
    {
        Event::listen(DummyEvent::class, [DummyEventSubscriber::class, 'handleDummyEvent']);

        event(new DummyEvent('Telescope', 'Laravel', 'PHP'));

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::EVENT, $entry->type);
        $this->assertSame(DummyEvent::class, $entry->content['name']);
        $this->assertArrayHasKey('data', $entry->content['payload']);
        $this->assertContains('Telescope', $entry->content['payload']['data']);
        $this->assertContains('Laravel', $entry->content['payload']['data']);
        $this->assertContains('PHP', $entry->content['payload']['data']);
    }

    public function testEventWatcherIgnoreEvent(): void
    {
        event(new IgnoredEvent);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertNull($entry);
    }

    #[DataProvider('frameworkEventProvider')]
    public function testEventWatcherIgnoresFrameworkEventPrefixes(string $eventName): void
    {
        $this->app->make(EventWatcher::class)->recordEvent($eventName, []);

        $this->assertSame([], Telescope::getEntriesQueue());
    }

    public static function frameworkEventProvider(): array
    {
        return [
            ['Hypervel\Database\Events\QueryExecuted'],
            ['eloquent.created: App\Models\User'],
            ['bootstrapped: Hypervel\Foundation\Bootstrap\BootProviders'],
            ['bootstrapping: Hypervel\Foundation\Bootstrap\BootProviders'],
            ['creating: Hypervel\Log\Logger'],
            ['composing: dashboard'],
        ];
    }

    #[DataProvider('formatListenersProvider')]
    public function testFormatListeners(mixed $listener, string $formatted): void
    {
        Event::listen(DummyEvent::class, $listener);

        $method = new ReflectionMethod(EventWatcher::class, 'formatListeners');

        $this->assertSame(
            $formatted,
            $method->invoke($this->app->make(EventWatcher::class), DummyEvent::class)[0]['name'],
        );
    }

    public static function formatListenersProvider(): array
    {
        return [
            'class string' => [
                DummyEventListener::class,
                DummyEventListener::class . '@handle',
            ],
            'class string with method' => [
                DummyEventListener::class . '@handle',
                DummyEventListener::class . '@handle',
            ],
            'array class string and method' => [
                [DummyEventListener::class, 'handle'],
                DummyEventListener::class . '@handle',
            ],
            'array object and method' => [
                [new DummyEventListener, 'handle'],
                DummyEventListener::class . '@handle',
            ],
            'callable object' => [
                new DummyInvokableEventListener,
                DummyInvokableEventListener::class . '@__invoke',
            ],
            'anonymous callable object' => [
                $class = new class {
                    public function __invoke()
                    {
                    }
                },
                \get_class($class) . '@__invoke',
            ],
            'closure' => [
                function () {
                },
                \sprintf('Closure at %s[%s:%s]', __FILE__, __LINE__ - 2, __LINE__ - 1),
            ],
        ];
    }

    public function testClosureListenerPathContainingAtIsNotTreatedAsAClass(): void
    {
        $directory = ParallelTesting::tempDir('TelescopeEventWatcherTest@listener');
        $filesystem = new Filesystem;
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory);

        try {
            $path = $directory . '/listener.php';
            \file_put_contents($path, '<?php return static function (): void {};');

            /** @var Closure $listener */
            $listener = require $path;
            Event::listen(DummyEvent::class, $listener);

            $method = new ReflectionMethod(EventWatcher::class, 'formatListeners');
            $formatted = $method->invoke(
                $this->app->make(EventWatcher::class),
                DummyEvent::class,
            )[0];

            $this->assertStringContainsString('@listener', $formatted['name']);
            $this->assertFalse($formatted['queued']);
        } finally {
            $filesystem->deleteDirectory($directory);
        }
    }

    public function testPlainObjectPayloadRoundTripsAtTheMaximumNestingDepth(): void
    {
        $nested = $this->nestedValue(511);
        $payload = (new ReflectionMethod(EventWatcher::class, 'extractPayload'))->invoke(
            $this->app->make(EventWatcher::class),
            'custom-event',
            [(object) ['nested' => $nested]],
        );

        $this->assertSame($nested, $payload[0]['properties']['nested']);
    }

    public function testEventWatcherPurgesLiftedDeepPayloadWithoutLosingTheEntry(): void
    {
        $this->app->make(EventWatcher::class)->recordEvent('custom-event', [
            (object) ['nested' => $this->nestedValue(511)],
        ]);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::EVENT, $entry->type);
        $this->assertSame('custom-event', $entry->content['name']);
        $this->assertSame(Telescope::PURGED_VALUE, $entry->content['payload']);
        $this->assertSame([], $entry->content['listeners']);
    }

    public function testPlainObjectPayloadUsesPartialOutputAndInvalidUtf8Substitution(): void
    {
        $payload = (new ReflectionMethod(EventWatcher::class, 'extractPayload'))->invoke(
            $this->app->make(EventWatcher::class),
            'custom-event',
            [(object) ['number' => NAN, 'text' => "invalid\xB1"]],
        );

        $this->assertSame(['number' => 0, 'text' => 'invalid�'], $payload[0]['properties']);
    }

    public function testPlainObjectPayloadBeyondTheJsonNestingLimitIsPurged(): void
    {
        $payload = (new ReflectionMethod(EventWatcher::class, 'extractPayload'))->invoke(
            $this->app->make(EventWatcher::class),
            'custom-event',
            [(object) ['nested' => $this->nestedValue(513)]],
        );

        $this->assertSame(Telescope::PURGED_VALUE, $payload[0]['properties']);
    }

    private function nestedValue(int $depth): array
    {
        $value = 'leaf';

        for ($index = 0; $index < $depth; ++$index) {
            $value = ['value' => $value];
        }

        return $value;
    }
}

namespace Telescope\Dummies;

class DummyEvent
{
    public $data;

    public function __construct(...$payload)
    {
        $this->data = $payload;
    }

    public function handle()
    {
    }
}

class DummyEventWithObject
{
    public $thing;

    public function __construct()
    {
        $this->thing = new DummyObject;
    }
}

class DummyObject
{
    public function formatForTelescope(): array
    {
        return [
            'Telescope',
            'Laravel',
            'PHP',
        ];
    }
}

class DummyEventSubscriber
{
    public function handleDummyEvent($event)
    {
    }
}

class IgnoredEvent
{
    public function handle()
    {
    }
}

class DummyEventListener
{
    public function handle($event)
    {
    }
}

class DummyInvokableEventListener
{
    public function __invoke($event)
    {
    }
}
