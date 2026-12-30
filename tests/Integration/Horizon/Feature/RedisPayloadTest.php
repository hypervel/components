<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Horizon\Feature;

use Hypervel\Broadcasting\BroadcastEvent;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Contracts\Mail\Mailable;
use Hypervel\Contracts\Queue\ShouldBeEncrypted;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Events\CallQueuedListener;
use Hypervel\Horizon\Contracts\Silenced;
use Hypervel\Horizon\JobPayload;
use Hypervel\Horizon\Tags;
use Hypervel\Mail\SendQueuedMailable;
use Hypervel\Notifications\SendQueuedNotifications;
use Hypervel\Queue\InvalidPayloadException;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\FakeEvent;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\FakeEventWithModel;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\FakeJobWithEloquentCollection;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\FakeJobWithEloquentModel;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\FakeJobWithTagsMethod;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\FakeListener;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\FakeListenerSilenced;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\FakeListenerWithDynamicTags;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\FakeListenerWithProperties;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\FakeListenerWithTypedProperties;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\FakeModel;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\FakeSilencedJob;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\SilencedMailable;
use Hypervel\Tests\Integration\Horizon\IntegrationTestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;
use StdClass;

use function get_class;
use function json_decode;
use function json_encode;

class RedisPayloadTest extends IntegrationTestCase
{
    use VerifiesDoubles;

    public function testTypeIsCorrectlyDetermined(): void
    {
        $JobPayload = new JobPayload(json_encode(['id' => '1']));

        $JobPayload->prepare(new BroadcastEvent(new StdClass));
        $this->assertSame('broadcast', $JobPayload->decoded['type']);

        $JobPayload->prepare(new CallQueuedListener('stdClass', 'method', [new StdClass]));
        $this->assertSame('event', $JobPayload->decoded['type']);

        $JobPayload->prepare(new SendQueuedMailable(Double::for(Mailable::class)->strict()));
        $this->assertSame('mail', $JobPayload->decoded['type']);

        $JobPayload->prepare(new SendQueuedNotifications([], new StdClass, ['mail']));
        $this->assertSame('notification', $JobPayload->decoded['type']);
    }

    public function testPreparationAndPublicationTimestampCanRunSeparately(): void
    {
        $payload = new JobPayload(json_encode(['id' => '1']));

        $this->assertSame($payload, $payload->prepareForQueueing(new FakeJobWithTagsMethod));
        $this->assertSame('job', $payload->decoded['type']);
        $this->assertSame(['first', 'second'], $payload->decoded['tags']);
        $this->assertFalse($payload->decoded['silenced']);
        $this->assertArrayNotHasKey('pushedAt', $payload->decoded);

        $this->assertSame($payload, $payload->markAsPushed());
        $this->assertIsNumeric($payload->decoded['pushedAt']);
    }

    public function testCombinedPreparationEncodesCustomizedMetadataOnce(): void
    {
        $payload = new class('{"id":"1"}') extends JobPayload {
            public int $writes = 0;

            /**
             * Count payload encoding operations.
             */
            public function set(array $values): static
            {
                ++$this->writes;

                return parent::set($values);
            }

            /**
             * Customize the payload type.
             */
            protected function determineType(mixed $job): string
            {
                return 'custom';
            }

            /**
             * Customize the payload tags.
             */
            protected function determineTags(mixed $job): array
            {
                return ['custom-tag'];
            }

            /**
             * Determine silencing from the customized tags.
             */
            protected function shouldBeSilenced(mixed $job, array $tags): bool
            {
                return $tags === ['custom-tag'];
            }
        };

        $payload->prepare(new StdClass);

        $this->assertSame(1, $payload->writes);
        $this->assertSame('custom', $payload->decoded['type']);
        $this->assertSame(['custom-tag'], $payload->decoded['tags']);
        $this->assertTrue($payload->decoded['silenced']);
        $this->assertIsNumeric($payload->decoded['pushedAt']);
        $this->assertSame($payload->decoded, json_decode($payload->value, true));

        $this->assertSame($payload, $payload->prepareForQueueing(null));
        $this->assertSame(1, $payload->writes);
    }

    public function testPreparingClassifiedPayloadWithoutOriginalJobPreservesMetadata(): void
    {
        $payload = new JobPayload(json_encode([
            'id' => '1',
            'type' => 'event',
            'tags' => ['stored-tag'],
            'silenced' => true,
        ]));

        $this->assertSame($payload, $payload->prepare(null));
        $this->assertSame('event', $payload->decoded['type']);
        $this->assertSame(['stored-tag'], $payload->decoded['tags']);
        $this->assertTrue($payload->decoded['silenced']);
        $this->assertIsNumeric($payload->decoded['pushedAt']);
    }

    public function testTagsAreCorrectlyDetermined(): void
    {
        $JobPayload = new JobPayload(json_encode(['id' => '1']));

        $first = new FakeModel;
        $first->id = 1;

        $second = new FakeModel;
        $second->id = 2;

        $JobPayload->prepare(new FakeJobWithEloquentModel($first, $second));
        $this->assertEquals([FakeModel::class . ':1', FakeModel::class . ':2'], $JobPayload->decoded['tags']);
    }

    public function testTagsAreCorrectlyGatheredFromCollections(): void
    {
        $JobPayload = new JobPayload(json_encode(['id' => '1']));

        $first = new FakeModel;
        $first->id = 1;

        $second = new FakeModel;
        $second->id = 2;

        $JobPayload->prepare(new FakeJobWithEloquentCollection(new EloquentCollection([$first, $second])));
        $this->assertEquals([FakeModel::class . ':1', FakeModel::class . ':2'], $JobPayload->decoded['tags']);
    }

    public function testTagsAreGatheredFromParentPrivateProperties(): void
    {
        $payload = new JobPayload(json_encode(['id' => '1']));

        $model = new FakeModel;
        $model->id = 1;

        $payload->prepare(new FakeJobWithInheritedPrivateModel($model));
        $this->assertSame([FakeModel::class . ':1'], $payload->decoded['tags']);
    }

    public function testTagsAreCorrectlyExtractedForListeners(): void
    {
        $JobPayload = new JobPayload(json_encode(['id' => '1']));

        $job = new CallQueuedListener(FakeListener::class, 'handle', [new FakeEvent]);

        $JobPayload->prepare($job);

        $this->assertEquals([
            'listenerTag1', 'listenerTag2', 'eventTag1', 'eventTag2',
        ], $JobPayload->decoded['tags']);
    }

    public function testTagsAreCorrectlyExtractedForListenersWithDynamicEventInformation(): void
    {
        $JobPayload = new JobPayload(json_encode(['id' => '1']));

        $job = new CallQueuedListener(FakeListenerWithDynamicTags::class, 'handle', [new FakeEvent]);

        $JobPayload->prepare($job);

        $this->assertEquals([
            'listenerTag1', FakeEvent::class, 'eventTag1', 'eventTag2',
        ], $JobPayload->decoded['tags']);
    }

    public function testTagsAreCorrectlyDeterminedForListeners(): void
    {
        $JobPayload = new JobPayload(json_encode(['id' => '1']));

        $job = new CallQueuedListener(FakeListenerWithProperties::class, 'handle', [new FakeEventWithModel(42)]);

        $JobPayload->prepare($job);

        $this->assertEquals([FakeModel::class . ':42'], $JobPayload->decoded['tags']);
    }

    public function testTagsAreCorrectlyDeterminedForListenersWithPropertyTypes(): void
    {
        $JobPayload = new JobPayload(json_encode(['id' => '1']));

        $job = new CallQueuedListener(FakeListenerWithTypedProperties::class, 'handle', [new FakeEventWithModel(21)]);

        $JobPayload->prepare($job);

        $this->assertEquals([FakeModel::class . ':21'], $JobPayload->decoded['tags']);
    }

    public function testListenerAndEventTagsCanMergeAutoTagEvents(): void
    {
        $JobPayload = new JobPayload(json_encode(['id' => '1']));

        $job = new CallQueuedListener(FakeListener::class, 'handle', [new FakeEventWithModel(5)]);

        $JobPayload->prepare($job);

        $this->assertEquals([
            'listenerTag1', 'listenerTag2', FakeModel::class . ':5',
        ], $JobPayload->decoded['tags']);
    }

    public function testTagsAreAddedToExisting(): void
    {
        $JobPayload = new JobPayload(json_encode(['id' => '1', 'tags' => ['mytag']]));

        $job = new CallQueuedListener(FakeListenerWithProperties::class, 'handle', [new FakeEventWithModel(42)]);

        $JobPayload->prepare($job);

        $this->assertEquals(['mytag', FakeModel::class . ':42'], $JobPayload->decoded['tags']);
    }

    public function testEncryptedJobsKeepEnvelopeTagsWithoutInspectingTheCommand(): void
    {
        config(['horizon.silenced_tags' => ['import', FakeModel::class . ':42']]);
        $event = new class(42) extends FakeEventWithModel implements ShouldBroadcast, ShouldBeEncrypted {
            public function broadcastOn(): string
            {
                return 'updates';
            }
        };
        $payload = (new JobPayload('{"id":"1"}'))->prepare(new BroadcastEvent($event));
        $this->assertSame([], $payload->tags());
        $this->assertFalse($payload->isSilenced());

        $job = new class implements ShouldBeEncrypted {
            public function tags(): never
            {
                throw new RuntimeException('Encrypted tag callback ran.');
            }
        };
        $payload = (new JobPayload('{"id":"2","tags":["import"]}'))->prepareForQueueing($job);
        $this->assertSame(['import'], $payload->tags());
        $this->assertTrue($payload->isSilenced());
    }

    public function testJobsCanHaveTagsMethodToOverrideAutoTagging(): void
    {
        $JobPayload = new JobPayload(json_encode(['id' => '1']));

        $JobPayload->prepare(new FakeJobWithTagsMethod);
        $this->assertEquals(['first', 'second'], $JobPayload->decoded['tags']);
    }

    public function testItDeterminesIfJobIsSilencedCorrectly(): void
    {
        $horizonConfig = config()->array('horizon');
        unset($horizonConfig['silenced'], $horizonConfig['silenced_tags']);
        config()->set('horizon', $horizonConfig);

        $JobPayload = new JobPayload(json_encode(['id' => '1']));

        $JobPayload->prepare(new BroadcastEvent(new class implements Silenced {}));
        $this->assertTrue($JobPayload->isSilenced());

        $JobPayload->prepare(new CallQueuedListener(FakeListenerSilenced::class, 'handle', [new FakeEventWithModel(42)]));
        $this->assertTrue($JobPayload->isSilenced());

        $JobPayload->prepare(new SendQueuedNotifications([], new class implements Silenced {}, ['mail']));
        $this->assertTrue($JobPayload->isSilenced());

        $JobPayload->prepare(new FakeSilencedJob);
        $this->assertTrue($JobPayload->isSilenced());

        $JobPayload->prepare(new BroadcastEvent(new class {}));
        $this->assertFalse($JobPayload->isSilenced());
    }

    public function testItDeterminesIfJobIsSilencedCorrectlyForMailable(): void
    {
        $JobPayload = new JobPayload(json_encode(['id' => '1']));

        $mailableMock = Double::for(SilencedMailable::class)->strict();
        config(['horizon.silenced' => [get_class($mailableMock)]]);
        $JobPayload->prepare(new SendQueuedMailable($mailableMock));
        $this->assertTrue($JobPayload->isSilenced());
    }

    public function testItDeterminesIfJobIsSilencedCorrectlyByTags(): void
    {
        $JobPayload = new JobPayload(json_encode(['id' => '1']));

        config(['horizon.silenced_tags' => ['first', 'noisy']]);
        $JobPayload->prepare(new FakeJobWithTagsMethod);
        $this->assertTrue($JobPayload->isSilenced());
    }

    public function testMalformedPayloadIsRejectedWithItsRawValue(): void
    {
        try {
            new JobPayload('{invalid');
            $this->fail('Expected the payload to be rejected.');
        } catch (InvalidPayloadException $e) {
            $this->assertStringContainsString('Unable to decode the Horizon job payload', $e->getMessage());
            $this->assertSame('{invalid', $e->value);
        }
    }

    public function testPayloadRequiresAnArrayWithAStringIdentifier(): void
    {
        foreach (['true', '{}', '{"id":1}'] as $payload) {
            try {
                new JobPayload($payload);
                $this->fail('Expected the payload to be rejected.');
            } catch (InvalidPayloadException $e) {
                $this->assertSame('The Horizon job payload does not contain a valid string identifier.', $e->getMessage());
                $this->assertSame($payload, $e->value);
            }
        }
    }

    public function testListenerTagFailureDoesNotLeakItsEventIntoLaterTagExtraction(): void
    {
        try {
            Tags::for(new CallQueuedListener(
                FailingListenerTags::class,
                'handle',
                [new FakeEvent],
            ));
            $this->fail('Expected listener tag extraction to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to extract listener tags.', $exception->getMessage());
        }

        $this->assertSame(['no-event'], Tags::for(new ListenerEventStateInspectingJob));
    }
}

class FailingListenerTags
{
    public function tags(FakeEvent $event): array
    {
        throw new RuntimeException('Unable to extract listener tags.');
    }
}

class ListenerEventStateInspectingJob
{
    public function tags(?object $event): array
    {
        return [$event === null ? 'no-event' : 'stale-event'];
    }
}

class FakeJobWithPrivateModel
{
    /**
     * Create a job holding its model privately.
     */
    public function __construct(private FakeModel $model)
    {
    }
}

class FakeJobWithInheritedPrivateModel extends FakeJobWithPrivateModel
{
}
