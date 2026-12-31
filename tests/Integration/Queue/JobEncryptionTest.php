<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Queue\JobEncryptionTest;

use Hypervel\Broadcasting\BroadcastEvent;
use Hypervel\Broadcasting\UniqueBroadcastEvent;
use Hypervel\Bus\Queueable;
use Hypervel\Contracts\Broadcasting\ShouldBeUnique;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Contracts\Encryption\DecryptException;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Queue\ShouldBeEncrypted;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Bus\Dispatchable;
use Hypervel\Queue\Attributes\CountCrashesAsExceptions;
use Hypervel\Queue\Attributes\FailOnTimeout;
use Hypervel\Queue\Attributes\RetryFor;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Bus;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Queue;
use Hypervel\Support\Str;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Tests\Integration\Queue\QueueTestCase;
use Override;

use function json_decode;
use function unserialize;

#[WithMigration]
#[WithMigration('queue')]
class JobEncryptionTest extends QueueTestCase
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $config->set('app.key', Str::random(32));
        $config->set('queue.default', 'database');
    }

    #[Override]
    protected function tearDown(): void
    {
        JobEncryptionTestEncryptedJob::$ran = false;
        JobEncryptionTestNonEncryptedJob::$ran = false;

        parent::tearDown();
    }

    public function testEncryptedJobPayloadIsStoredEncrypted(): void
    {
        Bus::dispatch(new JobEncryptionTestEncryptedJob);

        $this->assertNotEmpty(
            decrypt(json_decode(DB::table('jobs')->first()->payload)->data->command)
        );
    }

    public function testQueuedBroadcastsKeepEncryptionAndWorkerPolicy(): void
    {
        CarbonImmutable::setTestNow('2026-01-01 00:00:00');
        event(new EncryptedBroadcast);
        event(new UniqueEncryptedBroadcast);

        [$ordinary, $unique] = DB::table('jobs')->orderBy('id')->pluck('payload')->all();
        $ordinary = json_decode($ordinary);
        $unique = json_decode($unique);

        $this->assertInstanceOf(BroadcastEvent::class, unserialize(decrypt($ordinary->data->command)));
        $this->assertTrue($ordinary->failOnTimeout);
        $this->assertTrue($ordinary->countCrashesAsExceptions);
        $this->assertSame(now()->addSeconds(90)->getTimestamp(), $ordinary->retryUntil);
        $this->assertInstanceOf(UniqueBroadcastEvent::class, unserialize(decrypt($unique->data->command)));
        $this->assertSame(now()->addMinutes(10)->getTimestamp(), $unique->retryUntil);
    }

    public function testNonEncryptedJobPayloadIsStoredRaw(): void
    {
        Bus::dispatch(new JobEncryptionTestNonEncryptedJob);

        $this->expectExceptionObject(new DecryptException('The payload is invalid'));

        $this->assertInstanceOf(
            JobEncryptionTestNonEncryptedJob::class,
            unserialize(json_decode(DB::table('jobs')->first()->payload)->data->command)
        );

        decrypt(json_decode(DB::table('jobs')->first()->payload)->data->command);
    }

    public function testQueueCanProcessEncryptedJob(): void
    {
        Bus::dispatch(new JobEncryptionTestEncryptedJob);

        Queue::pop()->fire();

        $this->assertTrue(JobEncryptionTestEncryptedJob::$ran);
    }

    public function testQueueCanProcessUnEncryptedJob(): void
    {
        Bus::dispatch(new JobEncryptionTestNonEncryptedJob);

        Queue::pop()->fire();

        $this->assertTrue(JobEncryptionTestNonEncryptedJob::$ran);
    }
}

#[RetryFor(90)]
#[FailOnTimeout]
#[CountCrashesAsExceptions]
class EncryptedBroadcast implements ShouldBroadcast, ShouldBeEncrypted
{
    public function broadcastOn(): string
    {
        return 'updates';
    }
}

class UniqueEncryptedBroadcast extends EncryptedBroadcast implements ShouldBeUnique
{
    public function retryUntil(): CarbonImmutable
    {
        return CarbonImmutable::now()->addMinutes(10);
    }
}

class JobEncryptionTestEncryptedJob implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable;
    use Queueable;

    public static bool $ran = false;

    public function handle(): void
    {
        static::$ran = true;
    }
}

class JobEncryptionTestNonEncryptedJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public static bool $ran = false;

    public function handle(): void
    {
        static::$ran = true;
    }
}
