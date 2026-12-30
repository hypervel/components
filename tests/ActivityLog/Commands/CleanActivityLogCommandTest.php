<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Commands;

use Hypervel\ActivityLog\Models\Activity;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\ActivityLog\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function range;

class CleanActivityLogCommandTest extends TestCase
{
    /**
     * Prepare the clean command fixtures.
     */
    protected function setUpInCoroutine(): void
    {
        parent::setUpInCoroutine();

        CarbonImmutable::setTestNow('2016-01-01 00:00:00');
        config()->set('activity-log.clean_after_days', 31);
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

    public function testCanCleanTheActivityLog(): void
    {
        foreach (range(1, 60) as $index) {
            Activity::create([
                'description' => "item {$index}",
                'created_at' => CarbonImmutable::now()->subDays($index)->startOfDay(),
            ]);
        }

        $this->assertCount(60, Activity::all());

        $this->assertSame(0, Artisan::call('activity-log:clean'));

        $this->assertCount(31, Activity::all());

        $cutOffDate = CarbonImmutable::now()->subDays(31)->format('Y-m-d H:i:s');

        $this->assertCount(0, Activity::where('created_at', '<', $cutOffDate)->get());
    }

    #[TestWith([1])]
    #[TestWith([7])]
    public function testCanAcceptDaysAsOptionToOverrideConfigSetting(int $days): void
    {
        foreach (range(1, 60) as $index) {
            Activity::create([
                'description' => "item {$index}",
                'created_at' => CarbonImmutable::now()->subDays($index)->startOfDay(),
            ]);
        }

        $this->assertCount(60, Activity::all());

        $this->assertSame(0, Artisan::call('activity-log:clean', ['--days' => $days]));

        $this->assertCount($days, Activity::all());

        $cutOffDate = CarbonImmutable::now()->subDays($days)->format('Y-m-d H:i:s');

        $this->assertCount(0, Activity::where('created_at', '<', $cutOffDate)->get());
    }

    #[DataProvider('invalidDays')]
    public function testDoesNotCleanTheActivityLogWhenDaysConfigValueIsInvalid(mixed $days): void
    {
        config()->set('activity-log.clean_after_days', $days);

        foreach (range(1, 60) as $index) {
            Activity::create([
                'description' => "item {$index}",
                'created_at' => CarbonImmutable::now()->subDays($index)->startOfDay(),
            ]);
        }

        $this->assertCount(60, Activity::all());

        $result = $this->artisan('activity-log:clean');

        $this->assertSame(1, $result->exitCode());
        $this->assertStringContainsString('activity-log.clean_after_days', $result->output());
        $this->assertCount(60, Activity::all());
    }

    public function testCanCleanOnlyASpecificLog(): void
    {
        foreach (range(1, 60) as $index) {
            Activity::create([
                'log_name' => 'my-log',
                'description' => "item {$index}",
                'created_at' => CarbonImmutable::now()->subDays($index)->startOfDay(),
            ]);
        }

        foreach (range(1, 60) as $index) {
            Activity::create([
                'log_name' => 'other-log',
                'description' => "item {$index}",
                'created_at' => CarbonImmutable::now()->subDays($index)->startOfDay(),
            ]);
        }

        $this->assertCount(120, Activity::all());

        Artisan::call('activity-log:clean', ['log' => 'my-log']);

        $this->assertSame(31, Activity::where('log_name', 'my-log')->count());
        $this->assertSame(60, Activity::where('log_name', 'other-log')->count());
    }

    #[DataProvider('invalidDays')]
    public function testDoesNotCleanTheActivityLogWhenDaysOptionValueIsInvalid(mixed $days): void
    {
        foreach (range(1, 60) as $index) {
            Activity::create([
                'description' => "item {$index}",
                'created_at' => CarbonImmutable::now()->subDays($index)->startOfDay(),
            ]);
        }

        $this->assertCount(60, Activity::all());

        $result = $this->artisan('activity-log:clean', ['--days' => $days]);

        $this->assertSame(1, $result->exitCode());
        $this->assertStringContainsString('The days option must be a positive integer.', $result->output());
        $this->assertCount(60, Activity::all());
    }

    /**
     * Provide invalid retention values.
     *
     * @return array<string, array{mixed}>
     */
    public static function invalidDays(): array
    {
        return [
            'boolean' => [false],
            'non-numeric string' => ['abc'],
            'fraction' => ['7.5'],
            'empty string' => [''],
            'zero' => [0],
            'negative' => [-1],
        ];
    }

    public function testRespectsARenamedCreatedAtColumnWhenLoggingAndCleaning(): void
    {
        Schema::table('activity_log', static function (Blueprint $table): void {
            $table->renameColumn('created_at', 'logged_at');
        });

        $activityClass = new class extends Activity {
            public const ?string CREATED_AT = 'logged_at';
        };

        config()->set('activity-log.activity_model', $activityClass::class);

        activity()->createdAt(CarbonImmutable::now()->subDays(60))->log('old');
        activity()->log('recent');

        $this->assertSame(
            CarbonImmutable::now()->subDays(60)->toDateString(),
            $activityClass::query()->orderBy('id')->firstOrFail()->logged_at->toDateString(),
        );

        Artisan::call('activity-log:clean');

        $this->assertSame(['recent'], $activityClass::query()->pluck('description')->all());
    }
}
