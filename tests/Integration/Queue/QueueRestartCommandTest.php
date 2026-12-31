<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Queue;

use Hypervel\Queue\Worker;
use Hypervel\Testbench\TestCase;

class QueueRestartCommandTest extends TestCase
{
    public function testBroadcastsRestartSignal(): void
    {
        $this->artisan('queue:restart')
            ->assertOutputContains('Broadcasting queue restart signal.')
            ->assertSuccessful();

        $this->assertNotNull($this->app->make('cache')->coordinationStore()->get('hypervel:queue:restart'));
    }

    public function testFailsWhenRestartingIsDisabled(): void
    {
        Worker::$restartable = false;

        $this->artisan('queue:restart')
            ->assertOutputContains('Queue restarting is currently disabled.')
            ->assertFailed();

        $this->assertNull($this->app->make('cache')->coordinationStore()->get('hypervel:queue:restart'));
    }
}
