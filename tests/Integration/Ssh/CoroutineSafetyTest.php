<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Ssh;

use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\Session;
use Hypervel\Tests\Integration\Ssh\Concerns\InteractsWithSshServer;
use Hypervel\Tests\Ssh\TestCase;
use Swoole\Coroutine as SwooleCoroutine;
use Throwable;

use function Hypervel\Coroutine\parallel;
use function usleep;

class CoroutineSafetyTest extends TestCase
{
    use InteractsWithRedis;
    use InteractsWithSshServer;

    /**
     * Assert concurrent operations use separate sessions safely.
     */
    public function testConcurrentOperationsUseSeparateSessions(): void
    {
        [$first, $second] = parallel([
            fn () => $this->sshConnection()
                ->withoutHostKeyVerification()
                ->group('coroutine:first')
                ->run('printf first')
                ->output(),
            fn () => $this->sshConnection()
                ->withoutHostKeyVerification()
                ->group('coroutine:second')
                ->run('printf second')
                ->output(),
        ]);

        $this->assertSame('first', $first);
        $this->assertSame('second', $second);
    }

    /**
     * Assert scoped sessions do not leak into sibling coroutines.
     */
    public function testScopedSessionsDoNotLeakAcrossCoroutines(): void
    {
        [$first, $second] = $this->sshConnection()->withoutHostKeyVerification()->session(function (): array {
            return parallel([
                fn () => $this->sshConnection()->withoutHostKeyVerification()->session(function (Session $ssh): string {
                    usleep(5000);

                    return $ssh->run('printf first')->output();
                }),
                fn () => $this->sshConnection()->withoutHostKeyVerification()->session(function (Session $ssh): string {
                    usleep(5000);

                    return $ssh->run('printf second')->output();
                }),
            ], copyContext: true);
        });

        $this->assertSame('first', $first);
        $this->assertSame('second', $second);
    }

    /**
     * Assert releasing a governed session drains its production-interval refresher.
     */
    public function testGovernedSessionReleaseDrainsItsDefaultIntervalRefresher(): void
    {
        $coroutinesBeforeCheckout = SwooleCoroutine::stats()['coroutine_num'];
        $session = $this->sshConnection()->withoutHostKeyVerification()->connect();

        try {
            usleep(1000);

            $this->assertSame(30, $this->app->make('config')->integer('ssh.governance.lease_refresh_interval'));
            $this->assertSame($coroutinesBeforeCheckout + 1, SwooleCoroutine::stats()['coroutine_num']);
        } finally {
            $session->disconnect();
        }

        usleep(1000);

        $this->assertSame($coroutinesBeforeCheckout, SwooleCoroutine::stats()['coroutine_num']);
    }

    /**
     * Assert shared sessions fail before Swoole can hit its socket binding fatal.
     */
    public function testSharedSessionAcrossCoroutinesIsRejected(): void
    {
        $this->sshConnection()->withoutHostKeyVerification()->session(function (Session $ssh): void {
            [$exceptionClass] = parallel([
                function () use ($ssh): ?string {
                    try {
                        $ssh->run('printf shared');

                        return null;
                    } catch (Throwable $exception) {
                        return $exception::class;
                    }
                },
            ]);

            $this->assertSame(SshException::class, $exceptionClass);
        });
    }
}
