<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Commands;

use Hypervel\ActivityLog\Models\Activity;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Artisan;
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

        $exitCode = Artisan::call('activity-log:clean');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('activity-log.clean_after_days', Artisan::output());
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

        $exitCode = Artisan::call('activity-log:clean', ['--days' => $days]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('The days option must be a positive integer.', Artisan::output());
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
}
