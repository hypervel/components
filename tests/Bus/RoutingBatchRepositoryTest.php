<?php

declare(strict_types=1);

namespace Hypervel\Tests\Bus;

use Hypervel\Bus\Batch;
use Hypervel\Bus\BatchFactory;
use Hypervel\Bus\DatabaseBatchRepository;
use Hypervel\Bus\PendingBatch;
use Hypervel\Bus\RoutingBatchRepository;
use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Queue\Factory as QueueFactory;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class RoutingBatchRepositoryTest extends TestCase
{
    use VerifiesDoubles;

    public function testFailoverConnectionWithIntBackedEnumSyncTargetRoutesToDatabaseRepository(): void
    {
        $container = new Container;
        $config = new ConfigRepository([
            'queue' => [
                'default' => 'redis',
                'batching' => ['driver' => 'redis'],
                'connections' => [
                    'failover' => [
                        'driver' => 'failover',
                        'connections' => [IntBackedFailoverConnection::Sync],
                    ],
                    '1' => ['driver' => 'sync'],
                ],
            ],
        ]);

        $batch = Double::for(Batch::class)->strict();
        $pending = (new PendingBatch($container, new Collection))->onConnection('failover');

        $databaseRepository = Double::for(DatabaseBatchRepository::class)->strict();
        $databaseRepository->expects('store')->with($pending)->returns($batch);
        $container->instance(DatabaseBatchRepository::class, $databaseRepository);

        $repository = new RoutingBatchRepository(
            new BatchFactory(Double::for(QueueFactory::class)->strict()),
            Double::for(ConnectionResolverInterface::class)->strict(),
            'job_batches',
            null,
            'job_batch_results',
            $container,
            $config,
        );

        $this->assertSame($batch, $repository->store($pending));
    }
}

enum IntBackedFailoverConnection: int
{
    case Sync = 1;
}
