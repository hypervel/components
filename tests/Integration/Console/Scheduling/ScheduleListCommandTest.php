<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Console\Scheduling\ScheduleListCommandTest;

use DateTimeZone;
use Hypervel\Console\Command;
use Hypervel\Console\Commands\ScheduleListCommand;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\ProcessUtils;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function array_column;
use function dirname;
use function json_decode;

class ScheduleListCommandTest extends TestCase
{
    public Schedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2023-01-01');
        ScheduleListCommand::resolveTerminalWidthUsing(fn () => 80);

        $this->schedule = $this->app->instance(Schedule::class, $this->app->make(Kernel::class)->resolveConsoleSchedule());
    }

    public function testDisplayEmptySchedule(): void
    {
        $this->artisan(ScheduleListCommand::class)
            ->assertSuccessful()
            ->assertOutputContains('No scheduled tasks have been defined.');
    }

    public function testDisplayEmptyScheduleAsJson(): void
    {
        $output = $this->artisan(ScheduleListCommand::class, ['--json' => true])->assertSuccessful()->output();

        $this->assertJson($output);
        $this->assertJsonStringEqualsJsonString('[]', $output);
    }

    #[TestWith([['--timezone' => 'Mars/Phobos'], 'The --timezone option must be a valid timezone, [Mars/Phobos] given.'])]
    #[TestWith([['--environment' => ['']], 'The --environment option requires a value.'])]
    public function testAnUnreadableOptionFailsEvenWhenNoTasksAreDefined(array $options, string $message): void
    {
        $this->artisan(ScheduleListCommand::class, $options)
            ->assertFailed()
            ->assertOutputContains($message);
    }

    public function testDisplaySchedule(): void
    {
        $this->schedule->command(FooCommand::class)->quarterly();
        $this->schedule->command('inspire')->twiceDaily(14, 18);
        $this->schedule->command('foobar', ['--a' => 'b'])->everyMinute();
        $this->schedule->job(FooJob::class)->everyMinute();
        $this->schedule->job(new FooParamJob('test'))->everyMinute();
        $this->schedule->job(FooJob::class)->name('foo-named-job')->everyMinute();
        $this->schedule->job(new FooParamJob('test'))->name('foo-named-param-job')->everyMinute();
        $this->schedule->command('inspire')->cron('0 9,17 * * *');
        $this->schedule->command('inspire')->cron("0 10\t* * *");
        $this->schedule->call(FooCall::class)->everyMinute();
        $this->schedule->call([FooCall::class, 'fooFunction'])->everyMinute();

        $this->schedule->call(fn () => '')->everyMinute();
        $closureLineNumber = __LINE__ - 1;
        $closureFilePath = __FILE__;

        $ns = __NAMESPACE__;

        $this->artisan(ScheduleListCommand::class)
            ->assertSuccessful()
            ->assertLinesInOrder([
                '  0 0     1 1-12/3 *  php artisan foo:command .... Next Due: 3 months from now',
                '  0 14,18 * *      *  php artisan inspire ........ Next Due: 14 hours from now',
                '  * *     * *      *  php artisan foobar --a=' . ProcessUtils::escapeArgument('b') . ' . Next Due: 1 minute from now',
                "  * *     * *      *  {$ns}\\FooJob  Next Due: 1 minute from now",
                "  * *     * *      *  {$ns}\\FooParamJob  Next Due: 1 minute from now",
                '  * *     * *      *  foo-named-job .............. Next Due: 1 minute from now',
                '  * *     * *      *  foo-named-param-job ........ Next Due: 1 minute from now',
                '  0 9,17  * *      *  php artisan inspire ......... Next Due: 9 hours from now',
                '  0 10    * *      *  php artisan inspire ........ Next Due: 10 hours from now',
                "  * *     * *      *  {$ns}\\FooCall  Next Due: 1 minute from now",
                "  * *     * *      *  Closure at: {$ns}\\FooCall::fooFunction  Next Due: 1 minute from now",
                '  * *     * *      *  Closure at: ' . $closureFilePath . ':' . $closureLineNumber . '  Next Due: 1 minute from now',
            ]);
    }

    public function testExplicitCallbackNamesSurviveBothFormats(): void
    {
        $names = ['0', 'Callback', 'Closure'];
        foreach ($names as $name) {
            $this->schedule->call(static fn () => null)->name($name);
        }

        $this->schedule->call(FooCall::class)->name('');

        $this->artisan(ScheduleListCommand::class, ['-v' => true])
            ->assertSuccessful()
            ->assertOutputContains('* * * * *  0 ')
            ->assertOutputContains(FooCall::class)
            ->assertOutputContains('⇁ 0')
            ->assertOutputMissing('Closure at:');

        $data = $this->artisan(ScheduleListCommand::class, ['--json' => true])->assertSuccessful()->json();
        $this->assertSame([...$names, FooCall::class], array_column($data, 'command'));
    }

    public function testDisplayScheduleAsJson(): void
    {
        $this->schedule->command(FooCommand::class)->quarterly();
        $task = $this->schedule->command('inspire')->twiceDaily(14, 18)->withoutOverlapping();
        $this->assertNotNull($task->mutex->acquire($task));
        $this->schedule->command('foobar', ['--a' => 'b'])->everyMinute();
        $this->schedule->job(FooJob::class)->everyMinute();
        $this->schedule->job(new FooParamJob('test'))->everyMinute();
        $this->schedule->job(FooJob::class)->name('foo-named-job')->everyMinute();
        $this->schedule->job(new FooParamJob('test'))->name('foo-named-param-job')->everyMinute();
        $this->schedule->command('inspire')->cron('0 9,17 * * *');
        $this->schedule->call(fn () => '')->everyMinute();
        $this->schedule->exec('echo hello')->everyMinute();

        $output = $this->artisan(ScheduleListCommand::class, ['--json' => true])->assertSuccessful()->output();

        $ns = __NAMESPACE__;

        $this->assertJson($output);
        $data = json_decode($output, true);

        $this->assertIsArray($data);
        $this->assertCount(10, $data);

        $this->assertSame('0 0 1 1-12/3 *', $data[0]['expression']);
        $this->assertNull($data[0]['repeat_seconds']);
        $this->assertSame('php artisan foo:command', $data[0]['command']);
        $this->assertSame('This is the description of the command.', $data[0]['description']);
        $this->assertStringContainsString('2023-04-01 00:00:00', $data[0]['next_due_date']);
        $this->assertSame('3 months from now', $data[0]['next_due_date_human']);
        $this->assertFalse($data[0]['has_mutex']);
        $this->assertTrue($data[1]['has_mutex']);
        $this->assertIsArray($data[0]['environments']);
        $this->assertEmpty($data[0]['environments']);
        $this->assertFalse($data[0]['on_one_server']);

        $this->assertSame('* * * * *', $data[2]['expression']);
        $this->assertSame('php artisan foobar --a=' . ProcessUtils::escapeArgument('b'), $data[2]['command']);
        $this->assertNull($data[2]['description']);
        $this->assertSame('1 minute from now', $data[2]['next_due_date_human']);

        $this->assertSame("{$ns}\\FooJob", $data[3]['command']);

        $this->assertSame('foo-named-job', $data[5]['command']);

        $this->assertStringContainsString('Closure at:', $data[8]['command']);
        $this->assertStringContainsString('ScheduleListCommandTest.php', $data[8]['command']);

        $this->assertSame('echo hello', $data[9]['command']);
    }

    public function testClosureLocationRemovesOnlyTheLeadingApplicationDirectory(): void
    {
        $root = ParallelTesting::tempDir('ScheduleListPaths');
        $base = $root . '/app';
        $path = $base . '/nested' . $base . '/task.php';
        $files = new Filesystem;
        $files->deleteDirectory($root);
        $originalBasePath = $this->app->basePath();

        try {
            $files->ensureDirectoryExists(dirname($path));
            $files->put($path, '<?php return static fn () => null;');
            $this->schedule->call(require $path)->everyMinute();
            $this->app->setBasePath($base);

            $result = $this->artisan(ScheduleListCommand::class, ['--json' => true])->assertSuccessful();

            $this->assertSame(
                'Closure at: nested' . $base . '/task.php:1',
                $result->json()[0]['command'],
            );
        } finally {
            $this->app->setBasePath($originalBasePath);
            $files->deleteDirectory($root);
        }
    }

    public function testDisplayScheduleAsJsonPreservesShellCommands(): void
    {
        $this->schedule->exec('grep -c "\<error\>" storage/logs/hypervel.log')->everyMinute();

        $data = $this->artisan(ScheduleListCommand::class, ['--json' => true])->assertSuccessful()->json();

        $this->assertSame('grep -c "\<error\>" storage/logs/hypervel.log', $data[0]['command']);
    }

    public function testDisplayScheduleAsJsonWithEnvironmentData(): void
    {
        $environment = 'production';
        $this->schedule->command(FooCommand::class)->quarterly()->environments($environment);

        $output = $this->artisan(ScheduleListCommand::class, ['--json' => true])->assertSuccessful()->output();

        $this->assertJson($output);
        $data = json_decode($output, true);
        $this->assertIsArray($data);
        $this->assertCount(1, $data);

        $this->assertIsArray($data[0]['environments']);
        $this->assertNotEmpty($data[0]['environments']);
        $this->assertContains($environment, $data[0]['environments']);
    }

    public function testDisplayScheduleAsJsonWithOnOneServerData(): void
    {
        $this->schedule->command(FooCommand::class)->quarterly()->onOneServer();
        $this->schedule->command('inspire')->everyMinute();
        $this->schedule->call(fn () => '')->name('foo-callback')->everyMinute()->onOneServer();

        $output = $this->artisan(ScheduleListCommand::class, ['--json' => true])->assertSuccessful()->output();

        $this->assertJson($output);
        $data = json_decode($output, true);

        $this->assertIsArray($data);
        $this->assertCount(3, $data);

        $this->assertSame([true, false, true], array_column($data, 'on_one_server'));
    }

    public function testDisplayScheduleWithSortAsJson(): void
    {
        $this->schedule->command(FooCommand::class)->quarterly();
        $this->schedule->command('inspire')->twiceDaily(14, 18);
        $this->schedule->command('foobar', ['--a' => 'b'])->everyMinute();

        $output = $this->artisan(ScheduleListCommand::class, [
            '--next' => true,
            '--json' => true,
        ])->assertSuccessful()->output();

        $this->assertJson($output);
        $data = json_decode($output, true);

        $this->assertIsArray($data);
        $this->assertCount(3, $data);

        $this->assertSame('* * * * *', $data[0]['expression']);
        $this->assertSame('1 minute from now', $data[0]['next_due_date_human']);
        $this->assertSame('php artisan foobar --a=' . ProcessUtils::escapeArgument('b'), $data[0]['command']);

        $this->assertSame('0 14,18 * * *', $data[1]['expression']);
        $this->assertSame('14 hours from now', $data[1]['next_due_date_human']);
        $this->assertSame('php artisan inspire', $data[1]['command']);

        $this->assertSame('0 0 1 1-12/3 *', $data[2]['expression']);
        $this->assertSame('3 months from now', $data[2]['next_due_date_human']);
        $this->assertSame('php artisan foo:command', $data[2]['command']);
    }

    public function testDisplayScheduleAsJsonWithTimezone(): void
    {
        $this->schedule->command('inspire')->daily();

        $output = $this->artisan(ScheduleListCommand::class, [
            '--timezone' => 'America/Chicago',
            '--json' => true,
        ])->assertSuccessful()->output();

        $this->assertJson($output);
        $data = json_decode($output, true);

        $this->assertIsArray($data);
        $this->assertCount(1, $data);
        $this->assertSame('America/Chicago', $data[0]['timezone']);
        $this->assertSame('UTC', $data[0]['expression_timezone']);
        $this->assertStringContainsString('-06:00', $data[0]['next_due_date']);
        $this->assertSame('php artisan inspire', $data[0]['command']);
    }

    public function testDisplayScheduleAsJsonUsesTheEventsOwnExpressionAndTimezone(): void
    {
        $this->schedule->command('inspire')->cron('0 9 * * *')->timezone('Europe/Zurich');
        $this->schedule->command('inspire')->cron('0 9 * * *')->timezone(new DateTimeZone('America/New_York'));
        $this->schedule->command('inspire')->cron('0 9 * * *');

        $data = $this->artisan(ScheduleListCommand::class, ['--json' => true])->assertSuccessful()->json();

        $this->assertCount(3, $data);

        $this->assertSame('0 9 * * *', $data[0]['expression']);
        $this->assertSame('Europe/Zurich', $data[0]['timezone']);
        $this->assertSame('2023-01-01 09:00:00 +01:00', $data[0]['next_due_date']);

        $this->assertSame('0 9 * * *', $data[1]['expression']);
        $this->assertSame('America/New_York', $data[1]['timezone']);
        $this->assertSame('2023-01-01 09:00:00 -05:00', $data[1]['next_due_date']);

        $this->assertSame('0 9 * * *', $data[2]['expression']);
        $this->assertSame('UTC', $data[2]['timezone']);
        $this->assertSame('2023-01-01 09:00:00 +00:00', $data[2]['next_due_date']);
    }

    #[DataProvider('daylightSavingTimeDatesProvider')]
    public function testDisplayScheduleAsJsonExpressionDoesNotChangeAcrossDaylightSavingTime(string $now): void
    {
        CarbonImmutable::setTestNow($now);

        $this->schedule->command('inspire')->cron('5 0 1-28 * *')->timezone('Europe/Amsterdam');
        $this->schedule->command('inspire')->cron('0 9 * * *')->timezone('Europe/Zurich');

        $data = $this->artisan(ScheduleListCommand::class, ['--json' => true])->assertSuccessful()->json();

        $this->assertSame(['5 0 1-28 * *', '0 9 * * *'], array_column($data, 'expression'));
        $this->assertSame(['Europe/Amsterdam', 'Europe/Zurich'], array_column($data, 'timezone'));
    }

    /**
     * Provide dates on either side of daylight saving time.
     */
    public static function daylightSavingTimeDatesProvider(): array
    {
        return [
            'summer time' => ['2026-09-30 12:00:00 UTC'],
            'winter time' => ['2026-10-28 12:00:00 UTC'],
        ];
    }

    #[WithConfig('app.schedule_timezone', 'Europe/Zurich')]
    public function testDisplayScheduleAsJsonUsesTheScheduleTimezone(): void
    {
        $this->schedule->command('inspire')->cron('0 9 * * *');

        $data = $this->artisan(ScheduleListCommand::class, ['--json' => true])->assertSuccessful()->json();

        $this->assertSame('0 9 * * *', $data[0]['expression']);
        $this->assertSame('Europe/Zurich', $data[0]['timezone']);
    }

    #[WithConfig('app.timezone', 'Europe/Zurich')]
    public function testDisplayScheduleAsJsonIgnoresTheAppTimezoneForEventsWithTheirOwnTimezone(): void
    {
        $this->schedule->command('inspire')->cron('0 9 * * *')->timezone('America/New_York');

        $data = $this->artisan(ScheduleListCommand::class, ['--json' => true])->assertSuccessful()->json();

        $this->assertSame('0 9 * * *', $data[0]['expression']);
        $this->assertSame('America/New_York', $data[0]['timezone']);
    }

    public function testDisplayScheduleAsJsonDoesNotSplitEventsIntoMultipleRows(): void
    {
        $this->schedule->command('inspire')->cron('0 0 1 1-12/3 *')->timezone('Asia/Tokyo');

        $data = $this->artisan(ScheduleListCommand::class, ['--json' => true])->assertSuccessful()->json();

        $this->assertCount(1, $data);
        $this->assertSame('0 0 1 1-12/3 *', $data[0]['expression']);
        $this->assertSame('Asia/Tokyo', $data[0]['timezone']);
    }

    public function testDisplayScheduleAsJsonConvertsEventsToTheTimezoneOption(): void
    {
        $this->schedule->command('inspire')->cron('0 9 * * *')->timezone('Europe/Zurich');
        $this->schedule->command('inspire')->daily();

        $data = $this->artisan(ScheduleListCommand::class, [
            '--timezone' => 'UTC',
            '--json' => true,
        ])->assertSuccessful()->json();

        // Hypervel preserves cron expressions in their evaluation timezone.
        $this->assertSame(['0 9 * * *', '0 0 * * *'], array_column($data, 'expression'));
        $this->assertSame(['Europe/Zurich', 'UTC'], array_column($data, 'expression_timezone'));
        $this->assertSame(['UTC', 'UTC'], array_column($data, 'timezone'));
        $this->assertSame('2023-01-01 08:00:00 +00:00', $data[0]['next_due_date']);
    }

    public function testDisplayScheduleSubMinuteUsesTheRequestedTimezone(): void
    {
        $this->schedule->command('inspire')->everyTenSeconds()->timezone('Europe/Zurich');

        $data = $this->artisan(ScheduleListCommand::class, [
            '--timezone' => 'America/Chicago',
            '--json' => true,
        ])->assertSuccessful()->json();

        $this->assertSame('2022-12-31 18:00:10 -06:00', $data[0]['next_due_date']);
        $this->assertSame('America/Chicago', $data[0]['timezone']);
    }

    public function testDisplayScheduleFallsBackToApplicationTimezoneWhenScheduleHasNone(): void
    {
        config()->set('app.timezone', 'America/Chicago');

        $schedule = new Schedule($this->app->make('cache'));
        $schedule->command('inspire')->daily();
        $this->app->instance(Schedule::class, $schedule);

        $data = $this->artisan(ScheduleListCommand::class, ['--json' => true])->assertSuccessful()->json();

        $this->assertSame('America/Chicago', $data[0]['expression_timezone']);
        $this->assertSame('America/Chicago', $data[0]['timezone']);
    }

    public function testDisplayScheduleKeepsTheRawExpressionInItsEvaluationTimezone(): void
    {
        // Rewriting cron expressions for display can change their meaning across DST and month boundaries.
        $this->schedule->command('inspire')->cron('0 1-23/2 * * *')->timezone('UTC');

        $data = $this->artisan(ScheduleListCommand::class, [
            '--timezone' => 'America/Chicago',
            '--json' => true,
        ])->assertSuccessful()->json();

        $this->assertSame('0 1-23/2 * * *', $data[0]['expression']);
        $this->assertSame('UTC', $data[0]['expression_timezone']);
        $this->assertSame('America/Chicago', $data[0]['timezone']);
    }

    public function testDisplayScheduleLabelsASeparateExpressionTimezone(): void
    {
        $this->schedule->command('inspire')->cron('0 1-23/2 * * *')->timezone('UTC');

        $this->artisan(ScheduleListCommand::class, ['--timezone' => 'America/Chicago'])
            ->assertSuccessful()
            ->assertOutputContains('0 1-23/2 * * * (UTC)');
    }

    public function testDisplayScheduleWithEnvironmentFilterAsJson(): void
    {
        $this->schedule->command(FooCommand::class)->environments('production')->everyMinute();
        $this->schedule->command('inspire')->environments('local')->everyTwoMinutes();
        $this->schedule->job(FooJob::class)->everyFiveMinutes();

        $output = $this->artisan(ScheduleListCommand::class, [
            '--environment' => 'production',
            '--json' => true,
        ])->assertSuccessful()->output();

        $this->assertJson($output);
        $data = json_decode($output, true);

        $this->assertIsArray($data);
        $this->assertCount(2, $data);

        $this->assertSame('* * * * *', $data[0]['expression']);
        $this->assertSame('php artisan foo:command', $data[0]['command']);
        $this->assertSame(['production'], $data[0]['environments']);

        $this->assertSame('*/5 * * * *', $data[1]['expression']);
        $this->assertSame(FooJob::class, $data[1]['command']);
        $this->assertSame([], $data[1]['environments']);
    }

    public function testDisplayScheduleWithMultipleEnvironmentFilterAsJson(): void
    {
        $this->schedule->command(FooCommand::class)->environments('production')->everyMinute();
        $this->schedule->command('foobar', ['--a' => 'b'])->environments(['staging', 'local'])->everyTwoMinutes();
        $this->schedule->command('inspire')->environments('local')->everyFiveMinutes();
        $this->schedule->job(FooJob::class)->everyTenMinutes();

        $output = $this->artisan('schedule:list --environment=staging --environment=local --json')->assertSuccessful()->output();

        $this->assertJson($output);
        $data = json_decode($output, true);

        $this->assertIsArray($data);
        $this->assertCount(3, $data);

        $this->assertSame('*/2 * * * *', $data[0]['expression']);
        $this->assertSame('php artisan foobar --a=' . ProcessUtils::escapeArgument('b'), $data[0]['command']);
        $this->assertSame(['staging', 'local'], $data[0]['environments']);

        $this->assertSame('*/5 * * * *', $data[1]['expression']);
        $this->assertSame('php artisan inspire', $data[1]['command']);
        $this->assertSame(['local'], $data[1]['environments']);

        $this->assertSame('*/10 * * * *', $data[2]['expression']);
        $this->assertSame(FooJob::class, $data[2]['command']);
        $this->assertSame([], $data[2]['environments']);
    }

    public function testDisplayScheduleAsJsonInVerboseMode(): void
    {
        $this->schedule->command(FooCommand::class)->quarterly();
        $this->schedule->command('inspire')->everyMinute();
        $this->schedule->call(fn () => '')->everyMinute();

        $output = $this->artisan(ScheduleListCommand::class, [
            '--json' => true,
            '-v' => true,
        ])->assertSuccessful()->output();

        $this->assertJson($output);
        $data = json_decode($output, true);

        $this->assertIsArray($data);
        $this->assertCount(3, $data);

        $this->assertSame('0 0 1 1-12/3 *', $data[0]['expression']);
        $this->assertSame('php artisan foo:command', $data[0]['command']);
        $this->assertSame('This is the description of the command.', $data[0]['description']);

        $this->assertSame('* * * * *', $data[1]['expression']);
        $this->assertSame('php artisan inspire', $data[1]['command']);

        $this->assertStringContainsString('Closure at:', $data[2]['command']);
        $this->assertStringContainsString('ScheduleListCommandTest.php', $data[2]['command']);
    }

    public function testDisplayScheduleWithSort(): void
    {
        $this->schedule->command(FooCommand::class)->quarterly();
        $this->schedule->command('inspire')->twiceDaily(14, 18);
        $this->schedule->command('foobar', ['--a' => 'b'])->everyMinute();
        $this->schedule->job(FooJob::class)->everyMinute();
        $this->schedule->job(new FooParamJob('test'))->everyMinute();
        $this->schedule->job(FooJob::class)->name('foo-named-job')->everyMinute();
        $this->schedule->job(new FooParamJob('test'))->name('foo-named-param-job')->everyMinute();
        $this->schedule->command('inspire')->cron('0 9,17 * * *');
        $this->schedule->command('inspire')->cron("0 10\t* * *");
        $this->schedule->call(FooCall::class)->everyMinute();
        $this->schedule->call([FooCall::class, 'fooFunction'])->everyMinute();

        $this->schedule->call(fn () => '')->everyMinute();
        $closureLineNumber = __LINE__ - 1;
        $closureFilePath = __FILE__;

        $ns = __NAMESPACE__;

        $this->artisan(ScheduleListCommand::class, ['--next' => true])
            ->assertSuccessful()
            ->assertLinesInOrder([
                '  * *     * *      *  php artisan foobar --a=' . ProcessUtils::escapeArgument('b') . ' . Next Due: 1 minute from now',
                "  * *     * *      *  {$ns}\\FooJob  Next Due: 1 minute from now",
                "  * *     * *      *  {$ns}\\FooParamJob  Next Due: 1 minute from now",
                '  * *     * *      *  foo-named-job .............. Next Due: 1 minute from now',
                '  * *     * *      *  foo-named-param-job ........ Next Due: 1 minute from now',
                "  * *     * *      *  {$ns}\\FooCall  Next Due: 1 minute from now",
                "  * *     * *      *  Closure at: {$ns}\\FooCall::fooFunction  Next Due: 1 minute from now",
                '  * *     * *      *  Closure at: ' . $closureFilePath . ':' . $closureLineNumber . '  Next Due: 1 minute from now',
                '  0 9,17  * *      *  php artisan inspire ......... Next Due: 9 hours from now',
                '  0 10    * *      *  php artisan inspire ........ Next Due: 10 hours from now',
                '  0 14,18 * *      *  php artisan inspire ........ Next Due: 14 hours from now',
                '  0 0     1 1-12/3 *  php artisan foo:command .... Next Due: 3 months from now',
            ]);
    }

    public function testDisplayScheduleInVerboseMode(): void
    {
        $this->schedule->command(FooCommand::class)->everyMinute();

        $this->artisan(ScheduleListCommand::class, ['-v' => true])
            ->assertSuccessful()
            ->assertOutputContains('Next Due: ' . now()->setMinutes(1)->format('Y-m-d H:i:s P'))
            ->assertLine('             ⇁ This is the description of the command.');
    }

    public function testDisplayScheduleSubMinute(): void
    {
        $this->schedule->command('inspire')->weekly()->everySecond();
        $this->schedule->command('inspire')->everyTwoSeconds();
        $this->schedule->command('inspire')->everyFiveSeconds();
        $this->schedule->command('inspire')->everyTenSeconds();
        $this->schedule->command('inspire')->everyFifteenSeconds();
        $this->schedule->command('inspire')->everyTwentySeconds();
        $this->schedule->command('inspire')->everyThirtySeconds();

        $this->artisan(ScheduleListCommand::class)
            ->assertSuccessful()
            ->assertLinesInOrder([
                '  * 0 * * 0 1s   php artisan inspire ............. Next Due: 1 second from now',
                '  * * * * * 2s   php artisan inspire ............ Next Due: 2 seconds from now',
                '  * * * * * 5s   php artisan inspire ............ Next Due: 5 seconds from now',
                '  * * * * * 10s  php artisan inspire ........... Next Due: 10 seconds from now',
                '  * * * * * 15s  php artisan inspire ........... Next Due: 15 seconds from now',
                '  * * * * * 20s  php artisan inspire ........... Next Due: 20 seconds from now',
                '  * * * * * 30s  php artisan inspire ........... Next Due: 30 seconds from now',
            ]);
    }

    public function testClosureCommandsMayBeScheduled(): void
    {
        $closure = function () {
        };

        Artisan::command('one', $closure)->weekly()->everySecond();
        Artisan::command('two', $closure)->everyTwoSeconds();
        Artisan::command('three', $closure)->everyFiveSeconds();
        Artisan::command('four', $closure)->everyTenSeconds();
        Artisan::command('five', $closure)->everyFifteenSeconds();
        Artisan::command('six', $closure)->everyTwentySeconds()->hourly();
        Artisan::command('six', $closure)->everyThreeHours()->everySecond();

        $this->artisan(ScheduleListCommand::class)
            ->assertSuccessful()
            ->assertLinesInOrder([
                '  * 0   * * 0 1s   php artisan one ............... Next Due: 1 second from now',
                '  * *   * * * 2s   php artisan two .............. Next Due: 2 seconds from now',
                '  * *   * * * 5s   php artisan three ............ Next Due: 5 seconds from now',
                '  * *   * * * 10s  php artisan four ............ Next Due: 10 seconds from now',
                '  * *   * * * 15s  php artisan five ............ Next Due: 15 seconds from now',
                '  0 *   * * * 20s  php artisan six ............. Next Due: 20 seconds from now',
                '  * */3 * * * 1s   php artisan six ............... Next Due: 1 second from now',
            ]);
    }
}

class FooCommand extends Command
{
    protected ?string $signature = 'foo:command';

    protected string $description = 'This is the description of the command.';
}

class FooJob
{
}

class FooParamJob
{
    public function __construct(string $param)
    {
    }
}

class FooCall
{
    public function __invoke(): void
    {
    }

    public static function fooFunction(): void
    {
    }
}
