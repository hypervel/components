<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue\Outbox;

use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Queue\Events\OutboxBusy;
use Hypervel\Queue\Outbox\DatabaseOutboxRepository;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ConsoleInput;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Output\BufferedOutput;

use function array_replace;
use function dirname;
use function json_decode;
use function json_encode;
use function serialize;
use function str_repeat;

class OutboxCommandsTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    /**
     * Configure an explicitly named in-process lock store.
     */
    protected function defineEnvironment(Application $app): void
    {
        $config = $app->make('config');
        $config->set('cache.default', 'worker-array');
        $config->set('queue.outbox.databases', [$config->string('database.default')]);
    }

    /**
     * Load only the shipped outbox schema.
     */
    protected function migrateFreshUsing(): array
    {
        return [
            '--realpath' => true,
            '--path' => dirname(__DIR__, 3) . '/src/testbench/hypervel/migrations/0001_01_01_000009_testbench_create_job_outbox_table.php',
        ];
    }

    public function testListingIsBoundedAndOmitsPayloadOptionsAndOwnershipTokens(): void
    {
        Date::setTestNow('2040-01-01 12:00:00');
        $error = str_repeat('Broker unavailable. ', 12) . "\nSecond error line.";
        $first = $this->insert(['last_error' => $error]);
        $this->insert();

        $output = $this->artisan('queue:outbox', ['--json' => true, '--limit' => 1])->assertSuccessful()->output();
        $rows = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(1, $rows);
        $this->assertSame($first, $rows[0]['uuid']);
        $this->assertSame('SendInvoice', $rows[0]['job']);
        $this->assertSame('eligible', $rows[0]['state']);
        $this->assertSame(Date::now()->getTimestamp(), $rows[0]['available_at']);
        $this->assertSame($error, $rows[0]['last_error']);
        $this->assertArrayNotHasKey('payload', $rows[0]);
        $this->assertArrayNotHasKey('options', $rows[0]);
        $this->assertArrayNotHasKey('lease_token', $rows[0]);
        $this->assertStringNotContainsString('private-content', $output);

        $output = $this->artisan('queue:outbox', ['--limit' => 1])->assertSuccessful()->output();
        $this->assertStringContainsString('2040-01-01 12:00:00', $output);
        $this->assertStringContainsString(Str::limit(Str::before($error, "\n"), 80), $output);
        $this->assertStringNotContainsString('Second error line.', $output);
        $this->assertStringNotContainsString($error, $output);
    }

    #[TestWith([1001])]
    #[TestWith([0])]
    #[TestWith(['10foo'])]
    public function testListingRejectsALimitOutsideItsBounds(int|string $limit): void
    {
        $this->artisan('queue:outbox', ['--limit' => $limit])
            ->assertOutputContains('The --limit option must be an integer between 1 and 1000.')
            ->assertExitCode(1);
    }

    #[TestWith(['--max', 'abc'])]
    #[TestWith(['--max', ''])]
    #[TestWith(['--age', '-1'])]
    public function testMonitorRejectsAThresholdThatIsNotAWholeNumberBeforeAlerting(string $option, string $value): void
    {
        $this->insert();
        $seen = [];
        $this->app->make('events')->listen(OutboxBusy::class, static function (OutboxBusy $event) use (&$seen): void { $seen[] = $event; });

        $this->artisan('queue:outbox-monitor', [$option => $value])
            ->assertOutputContains("The {$option} option must be an integer of at least 0.")
            ->assertExitCode(1);

        $this->assertSame([], $seen);
    }

    public function testMonitorReportsDistinctStatesAndAlertsOnlyForEligibleAge(): void
    {
        Date::setTestNow('2040-01-01 12:00:00');
        $now = Date::now()->getTimestamp();
        $this->insert(['available_at' => $now + 60]);
        $this->insert(['available_at' => $now + 60, 'attempts' => 1, 'lease_token' => (string) Str::uuid()]);
        $this->insert(['available_at' => $now + 60, 'attempts' => 1]);
        $seen = [];
        $this->app->make('events')->listen(OutboxBusy::class, static function (OutboxBusy $event) use (&$seen): void { $seen[] = $event; });

        $result = $this->artisan('queue:outbox-monitor', ['--json' => true, '--age' => 10])->assertSuccessful();
        $statistics = $result->json()[0];
        $this->assertSame(3, $statistics['total']);
        $this->assertSame(0, $statistics['eligible']);
        $this->assertSame(1, $statistics['delayed']);
        $this->assertSame(1, $statistics['leased']);
        $this->assertSame(1, $statistics['retrying']);
        $this->assertSame('OK', $statistics['status']);
        $this->assertSame([], $seen);

        $this->insert(['available_at' => $now - 20]);
        $this->insert(['available_at' => $now - 1, 'attempts' => 2]);
        $result = $this->artisan('queue:outbox-monitor', ['--json' => true, '--age' => 10])->assertSuccessful();
        $statistics = $result->json()[0];
        $this->assertSame(2, $statistics['eligible']);
        $this->assertSame(1, $statistics['retrying']);
        $this->assertSame($statistics['total'], $statistics['eligible'] + $statistics['delayed'] + $statistics['leased'] + $statistics['retrying']);
        $this->assertCount(1, $seen);
        $this->assertSame(5, $seen[0]->size);
        $this->assertSame(20, $seen[0]->oldestEligibleAge);
    }

    public function testRetryAllPreservesAttemptHistoryAndExcludesLiveAndNeverAttemptedRows(): void
    {
        Date::setTestNow('2040-01-01 12:00:00');
        $now = Date::now()->getTimestamp();
        $retry = $this->insert(['attempts' => 5, 'available_at' => $now + 500, 'last_error' => 'Broker offline']);
        $live = $this->insert(['attempts' => 1, 'available_at' => $now + 500, 'lease_token' => (string) Str::uuid()]);
        $new = $this->insert(['available_at' => $now + 500]);

        $this->assertSame(0, Artisan::call('queue:outbox-retry', ['uuid' => ['all']]));
        $row = DB::table('job_outbox')->where('uuid', $retry)->first();
        $this->assertSame($now, (int) $row->available_at);
        $this->assertSame(5, (int) $row->attempts);
        $this->assertNull($row->last_error);
        $this->assertSame($now + 500, (int) DB::table('job_outbox')->where('uuid', $live)->value('available_at'));
        $this->assertSame($now + 500, (int) DB::table('job_outbox')->where('uuid', $new)->value('available_at'));
        $this->assertSame(1, Artisan::call('queue:outbox-retry', ['uuid' => [$live, $new, 'missing']]));
        $this->assertSame(0, Artisan::call('queue:outbox-retry', ['uuid' => [$retry], '--database' => DB::connection()->getName()]));
    }

    #[TestWith(['queue:outbox-retry all --database'])]
    #[TestWith(['queue:outbox-forget message --force --database'])]
    public function testBareDatabaseCannotSearchEveryOutboxSource(string $command): void
    {
        $repository = Double::for(DatabaseOutboxRepository::class)->strict();
        $repository->expects('getDatabases')->never();
        $this->app->instance(DatabaseOutboxRepository::class, $repository);
        $this->assertSame(1, Artisan::call($command));
        $this->assertStringContainsString('The --database option requires a value.', Artisan::output());
    }

    public function testRetryRefusesCrossSourceUuidAmbiguityBeforeMutation(): void
    {
        $repository = Double::for(DatabaseOutboxRepository::class)->strict();
        $repository->expects('getDatabases')->returns(['first', 'second']);
        $repository->expects('find')->with('first', 'same')->returns((object) ['id' => 1]);
        $repository->expects('find')->with('second', 'same')->returns((object) ['id' => 2]);
        $this->app->instance(DatabaseOutboxRepository::class, $repository);

        $this->artisan('queue:outbox-retry', ['uuid' => ['same']])
            ->assertOutputContains('Outbox message [same] exists on multiple databases. Select one using --database.')
            ->assertExitCode(1);
    }

    #[TestWith([[]])]
    #[TestWith([['all', 'another']])]
    public function testRetryRejectsAnEmptyOrMixedSelection(array $uuids): void
    {
        $this->artisan('queue:outbox-retry', ['uuid' => $uuids])
            ->assertOutputContains('Specify one or more job UUIDs, or "all" by itself.')
            ->assertExitCode(1);
    }

    public function testForgetRequiresConfirmationAndRefusesLiveLeases(): void
    {
        $uuid = $this->insert(['attempts' => 1, 'lease_token' => (string) Str::uuid(), 'available_at' => Date::now()->getTimestamp() + 60]);
        $prompt = 'Are you sure you want to run this command?';
        $input = (new ConsoleInput)->confirm($prompt, false);

        $this->artisan('queue:outbox-forget', ['uuid' => $uuid], input: $input)->assertOutputContains('Command cancelled.')->assertExitCode(1);
        $this->assertDatabaseHas('job_outbox', ['uuid' => $uuid]);
        $this->artisan('queue:outbox-forget', ['uuid' => $uuid], input: (new ConsoleInput)->confirm($prompt, true))->assertExitCode(1);
        $this->assertDatabaseHas('job_outbox', ['uuid' => $uuid]);

        $kernel = $this->app->make(Kernel::class);
        $output = new BufferedOutput;
        $this->assertSame(1, $kernel->call('queue:outbox-forget', ['uuid' => $uuid, '--no-interaction' => true], $output));
        $this->assertStringContainsString('Command cancelled.', $output->fetch());
        $this->assertSame(1, $kernel->call('queue:outbox-forget', ['uuid' => $uuid, '--no-interaction' => true, '--force' => true]));
        $this->assertDatabaseHas('job_outbox', ['uuid' => $uuid]);

        DB::table('job_outbox')->where('uuid', $uuid)->update(['available_at' => Date::now()->getTimestamp() - 1]);
        $this->assertSame(0, $kernel->call('queue:outbox-forget', ['uuid' => $uuid, '--no-interaction' => true, '--force' => true]));
        $this->assertDatabaseMissing('job_outbox', ['uuid' => $uuid]);
    }

    #[DataProvider('lockReplacement')]
    public function testForgetReleasesOnlyItsExactUniqueOwnerWithoutHydratingOtherData(bool $replaced): void
    {
        $cache = Cache::store('worker-array');
        $lock = $cache->lock('unique-key');
        $this->assertTrue($lock->get());
        $uuid = $this->insert(['payload' => json_encode([
            'data' => ['command' => 'Do not deserialize this job.'],
            'hypervel:log:context' => ['hidden' => [
                'hypervel:queue:unique:cache-store' => serialize('worker-array'),
                'hypervel:queue:unique:key' => serialize('unique-key'),
                'hypervel:queue:unique:owner' => serialize($lock->owner()),
                'unrelated' => 'Do not hydrate this context.',
            ]],
        ], JSON_THROW_ON_ERROR)]);

        if ($replaced) {
            $lock->release();
            $replacement = $cache->lock('unique-key');
            $this->assertTrue($replacement->get());
        }

        $input = (new ConsoleInput)->confirm('Are you sure you want to run this command?', true);

        $this->artisan('queue:outbox-forget', ['uuid' => $uuid], input: $input)
            ->assertExitCode(0);
        $this->assertDatabaseMissing('job_outbox', ['uuid' => $uuid]);
        $this->assertSame(! $replaced, $cache->lock('unique-key')->get());
    }

    /**
     * Cover current ownership and a later dispatch's replacement lock.
     */
    public static function lockReplacement(): array
    {
        return [[false], [true]];
    }

    public function testForgetReportsUnresolvableOwnershipAfterDeletingWithoutGuessingTheDefaultStore(): void
    {
        $cache = Cache::store('worker-array');
        $lock = $cache->lock('unique-key');
        $this->assertTrue($lock->get());
        $uuid = $this->insert(['payload' => json_encode([
            'hypervel:log:context' => ['hidden' => [
                'hypervel:queue:unique:cache-store' => serialize(null),
                'hypervel:queue:unique:key' => serialize('unique-key'),
                'hypervel:queue:unique:owner' => serialize($lock->owner()),
            ]],
        ], JSON_THROW_ON_ERROR)]);
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')->with(Argument::type(LogicException::class), Argument::satisfies(fn (array $context): bool => $context['job_uuid'] === $uuid));
        $this->app->instance(ExceptionHandler::class, $exceptions);

        $input = (new ConsoleInput)->confirm('Are you sure you want to run this command?', true);

        $this->artisan('queue:outbox-forget', ['uuid' => $uuid], input: $input)
            ->assertOutputContains('was deleted, but unique-lock cleanup failed')
            ->assertExitCode(1);
        $this->assertDatabaseMissing('job_outbox', ['uuid' => $uuid]);
        $this->assertFalse($cache->lock('unique-key')->get());
    }

    /**
     * Insert an operational row using the shipped repository and schema.
     */
    protected function insert(array $attributes = []): string
    {
        $uuid = (string) Str::uuid();
        $now = Date::now()->getTimestamp();
        $this->app->make(DatabaseOutboxRepository::class)->insert(DB::connection(), [array_replace([
            'uuid' => $uuid,
            'connection' => 'redis',
            'queue' => 'invoices',
            'payload' => '{"displayName":"SendInvoice","data":{"command":"private-content"}}',
            'options' => '{"private-content":true}',
            'deliver_at' => null,
            'attempts' => 0,
            'available_at' => $now,
            'lease_token' => null,
            'last_error' => null,
            'created_at' => $now,
        ], $attributes)]);

        return $uuid;
    }
}
