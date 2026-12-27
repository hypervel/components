<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Events\ConnectionEstablished;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;

class EventConnectionEstablishedTest extends DatabaseTestCase
{
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        // Suppress expected reconnection log output
        $config = $app->make('config');
        $config->set('app.stdout_log.level', []);
    }

    /**
     * Test that ConnectionEstablished fires when a connection is re-established.
     *
     * Dropping tables leaves the pooled connection open. Disconnect explicitly to test reconnection.
     */
    public function testConnectionEstablishedEventFiringOnReconnect(): void
    {
        // Get a connection and disconnect it to simulate a dropped connection
        $connection = DB::connection();
        $connection->disconnect();

        // Fake the event after disconnect (before reconnection happens)
        Event::fake([ConnectionEstablished::class]);
        Event::assertNotDispatched(ConnectionEstablished::class);

        // Run a query - this triggers the reconnector which re-establishes the connection
        $connection->select('SELECT 1');

        // Assert the event was dispatched during reconnection
        Event::assertDispatched(ConnectionEstablished::class);
    }
}
