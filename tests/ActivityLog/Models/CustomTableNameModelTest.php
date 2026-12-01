<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\ActivityLog\Models\Activity as DefaultActivity;
use Hypervel\ActivityLog\Support\ActivityBuffer;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\ActivityLog\TestCase;

class CustomTableNameModelTest extends TestCase
{
    /**
     * Create the custom activity table.
     */
    protected function setUpInCoroutine(): void
    {
        parent::setUpInCoroutine();

        Schema::create('custom_table_name', function (Blueprint $table): void {
            $table->id();
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->nullableMorphs('subject');
            $table->string('event')->nullable();
            $table->nullableMorphs('causer');
            $table->jsonb('attribute_changes')->nullable();
            $table->jsonb('properties')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Remove the custom activity table.
     */
    protected function tearDownInCoroutine(): void
    {
        try {
            Schema::dropIfExists('custom_table_name');
        } finally {
            parent::tearDownInCoroutine();
        }
    }

    public function testUsesActivityLogAsTheDefaultTableName(): void
    {
        $this->assertSame('activity_log', (new DefaultActivity)->getTable());
    }

    public function testUsesTheTableNameFromACustomModel(): void
    {
        config()->set(
            'activity-log.activity_model',
            CustomTableNameOnActivityModel::class,
        );

        $activity = activity()
            ->createdAt(CarbonImmutable::parse('2000-01-01 00:00:00'))
            ->log('Custom table');

        $this->assertInstanceOf(CustomTableNameOnActivityModel::class, $activity);
        $this->assertSame('custom_table_name', $activity->getTable());
        $this->assertSame(1, CustomTableNameOnActivityModel::query()->count());
        $this->assertSame(0, DefaultActivity::query()->count());

        $deleted = $this->app
            ->make(ActivityLogConfiguration::class)
            ->cleanActivityLogAction()
            ->execute(1);

        $this->assertSame(1, $deleted);
        $this->assertSame(0, CustomTableNameOnActivityModel::query()->count());
    }

    public function testUsesTheCustomTableForBufferedWrites(): void
    {
        config()->set([
            'activity-log.activity_model' => CustomTableNameOnActivityModel::class,
            'activity-log.buffer.enabled' => true,
        ]);

        $activity = activity()->log('Buffered custom table');

        $this->assertInstanceOf(CustomTableNameOnActivityModel::class, $activity);
        $this->assertSame(0, CustomTableNameOnActivityModel::query()->count());

        $this->app->make(ActivityBuffer::class)->flush();

        $this->assertSame(1, CustomTableNameOnActivityModel::query()->count());
        $this->assertSame(0, DefaultActivity::query()->count());
    }
}
