<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\ActivityLog\Models\Activity as DefaultActivity;
use Hypervel\ActivityLog\Support\ActivityBuffer;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\ActivityLog\TestCase;

class CustomDatabaseConnectionActivityModelTest extends TestCase
{
    /**
     * Create the activity table on the custom configured connection.
     */
    protected function setUpInCoroutine(): void
    {
        parent::setUpInCoroutine();

        DB::usingConnection(
            'custom_connection_name',
            function (): void {
                $this->migrateActivityLogTable();
            },
        );
    }

    /**
     * Remove the custom connection's activity table.
     */
    protected function tearDownInCoroutine(): void
    {
        try {
            DB::usingConnection(
                'custom_connection_name',
                static function (): void {
                    Schema::dropIfExists('activity_log');
                },
            );
        } finally {
            parent::tearDownInCoroutine();
        }
    }

    public function testUsesTheDefaultDatabaseConnection(): void
    {
        $this->assertSame(DB::connection('sqlite'), (new DefaultActivity)->getConnection());
    }

    public function testUsesTheDatabaseConnectionFromACustomModel(): void
    {
        config()->set(
            'activity-log.activity_model',
            CustomDatabaseConnectionOnActivityModel::class,
        );

        $activity = activity()->log('Custom connection');

        $this->assertInstanceOf(CustomDatabaseConnectionOnActivityModel::class, $activity);
        $this->assertSame('custom_connection_name', $activity->getConnectionName());
        $this->assertSame(1, CustomDatabaseConnectionOnActivityModel::query()->count());
        $this->assertSame(0, DefaultActivity::query()->count());
    }

    public function testUsesTheCustomConnectionForBufferedWrites(): void
    {
        config()->set([
            'activity-log.activity_model' => CustomDatabaseConnectionOnActivityModel::class,
            'activity-log.buffer.enabled' => true,
        ]);

        $activity = activity()->log('Buffered custom connection');

        $this->assertInstanceOf(CustomDatabaseConnectionOnActivityModel::class, $activity);
        $this->assertSame(0, CustomDatabaseConnectionOnActivityModel::query()->count());

        $this->app->make(ActivityBuffer::class)->flush();

        $this->assertSame(1, CustomDatabaseConnectionOnActivityModel::query()->count());
        $this->assertSame(0, DefaultActivity::query()->count());
    }
}
