<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Cache\Events\CacheFlushing;
use Hypervel\Cache\Redis\Console\Doctor\Checks\ConcurrencyCheck;
use Hypervel\Cache\Redis\Console\Doctor\Checks\HashStructuresCheck;
use Hypervel\Cache\Redis\Console\Doctor\Checks\IncrementDecrementCheck;
use Hypervel\Cache\Redis\Console\Doctor\Checks\SequentialOperationsCheck;
use Hypervel\Cache\Redis\Console\DoctorCommand;
use Hypervel\Cache\TagMode;
use Hypervel\Coroutine\Exceptions\ParallelExecutionException;
use Redis;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

use function array_keys;
use function str_starts_with;

class DoctorCommandTest extends RedisCacheIntegrationTestCase
{
    public function testDoctorHandlesNativeNumbersAndCleansOnlyItsOwnRegistryEntries(): void
    {
        config(['cache.stores.redis.connection' => $this->createRedisConnectionWithOptions('doctor', [
            'serializer' => Redis::SERIALIZER_JSON,
            'pack_ignore_numbers' => true,
        ], maxConnections: 1)]);
        config(['database.redis.doctor.pool.wait_timeout' => 0.25]);
        $this->setTagMode(TagMode::Any);
        $this->cache()->tags(['_doctor:test:leftover'])->put('_doctor:test:key', 'old', 60);
        $this->cache()->tags(['other'])->put('app:_doctor:test:key', 'keep', 60);

        $command = new class extends DoctorCommand {
            protected function getFunctionalChecks(): array
            {
                return [new HashStructuresCheck, new IncrementDecrementCheck, new SequentialOperationsCheck, new ConcurrencyCheck];
            }
        };
        $command->setHypervel($this->app);
        $output = new BufferedOutput;

        $status = $command->run(new ArrayInput(['--store' => 'redis']), $output);

        $this->assertSame(DoctorCommand::SUCCESS, $status, $output->fetch());
        $this->assertSame('keep', $this->cache()->get('app:_doctor:test:key'));
        $this->assertSame(['other'], array_keys($this->getAnyModeRegistry()));
    }

    public function testConcurrentFlushFailureFailsTheCommand(): void
    {
        $this->setTagMode(TagMode::All);
        $failure = new RuntimeException('Flush failed');
        $this->app->make('events')->listen(CacheFlushing::class, static function (CacheFlushing $event) use ($failure): void {
            if (str_starts_with($event->tags[0] ?? '', '_doctor:test:concurrent-flush-a-')) {
                throw $failure;
            }
        });
        $command = new class extends DoctorCommand {
            protected function getFunctionalChecks(): array
            {
                return [new ConcurrencyCheck];
            }
        };
        $command->setHypervel($this->app);

        try {
            $command->run(new ArrayInput(['--store' => 'redis']), new NullOutput);
            $this->fail('The doctor skipped a failed flush.');
        } catch (ParallelExecutionException $exception) {
            $this->assertContains($failure, $exception->getThrowables());
        }
    }
}
