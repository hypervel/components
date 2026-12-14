<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Ssh;

use Hypervel\Coroutine\Exceptions\ParallelExecutionException;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Ssh\Exceptions\ConnectionException;
use Hypervel\Tests\Integration\Ssh\Concerns\InteractsWithSshServer;
use Hypervel\Tests\Ssh\TestCase;

use function array_keys;
use function bin2hex;
use function escapeshellarg;
use function getmypid;
use function hrtime;
use function random_bytes;

class FanOutTest extends TestCase
{
    use InteractsWithRedis;
    use InteractsWithSshServer;

    /**
     * Assert fan-out preserves keys, duplicate targets, concurrency, and failed results.
     */
    public function testFanOutPreservesEveryCommandResultUnderItsCallerKey(): void
    {
        $serverB = $this->sshOneHopConnection('ssh-server-b');
        $serverC = $this->sshOneHopConnection('ssh-server-c');
        $marker = '/tmp/ssh-fanout-failure-' . getmypid() . '-' . bin2hex(random_bytes(6));
        $serverC->withoutHostKeyVerification()->run('touch ' . escapeshellarg($marker))->throw();

        try {
            $startedAt = hrtime(true);
            $results = $this->sshManager()->pool([
                'server-a' => $this->sshConnection(),
                7 => $this->sshConnection(),
                'server-b' => $serverB,
                'server-c' => $serverC,
            ])
                ->concurrency(4)
                ->withoutHostKeyVerification()
                ->run(
                    'sleep 1; if [ -f ' . escapeshellarg($marker)
                    . ' ]; then printf failed-target; exit 7; fi; hostname'
                );
            $durationSeconds = (hrtime(true) - $startedAt) / 1e9;
        } finally {
            $serverC->withoutHostKeyVerification()->run('rm -f ' . escapeshellarg($marker));
        }

        $this->assertSame(['server-a', 7, 'server-b', 'server-c'], array_keys($results));
        $this->assertLessThan(3.5, $durationSeconds);
        $this->assertTrue($results['server-a']->successful());
        $this->assertSame($results['server-a']->output(), $results[7]->output());
        $this->assertNotSame($results['server-a']->output(), $results['server-b']->output());
        $this->assertTrue($results['server-c']->failed());
        $this->assertSame(7, $results['server-c']->exitCode());
        $this->assertSame('failed-target', $results['server-c']->output());
    }

    /**
     * Assert transport failures aggregate keyed successes and throwables.
     */
    public function testFanOutTransportFailuresPreserveTheCompletedBatch(): void
    {
        try {
            $this->sshManager()->pool([
                'server-a' => $this->sshConnection(),
                'server-b' => $this->sshOneHopConnection('ssh-server-b'),
                'unreachable' => $this->sshConnectionTo('127.0.0.1', 1),
            ])
                ->concurrency(3)
                ->withoutHostKeyVerification()
                ->run('hostname');

            $this->fail('Expected fan-out to aggregate the unreachable target.');
        } catch (ParallelExecutionException $exception) {
            $this->assertEqualsCanonicalizing(['server-a', 'server-b'], array_keys($exception->getResults()));
            $this->assertSame(['unreachable'], array_keys($exception->getThrowables()));
            $this->assertInstanceOf(ConnectionException::class, $exception->getThrowables()['unreachable']);
            $this->assertNotSame(
                $exception->getResults()['server-a']->output(),
                $exception->getResults()['server-b']->output(),
            );
        }
    }
}
