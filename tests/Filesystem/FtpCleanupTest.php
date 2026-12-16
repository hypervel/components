<?php

declare(strict_types=1);

namespace Hypervel\Tests\Filesystem;

use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\RequiresFunction;
use Symfony\Component\Process\Process;

use function explode;
use function str_contains;
use function trim;

class FtpCleanupTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    #[RequiresFunction('ftp_connect')]
    public function testPurgeClosesAnIdleFtpConnectionAfterTheCommandCoroutineEnds(): void
    {
        $script = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            echo stream_socket_get_name($server, false), "\n";
            $client = stream_socket_accept($server, 5);
            stream_set_timeout($client, 5);
            fwrite($client, "220 Ready\r\n");

            while ($line = fgets($client)) {
                $command = strtok(trim($line), ' ');
                $reply = match ($command) {
                    'USER' => '230 Logged in',
                    'PWD' => '257 "/"',
                    'CWD' => '250 OK',
                    'SIZE' => '213 42',
                    'QUIT' => '221 Bye',
                    default => '200 OK',
                };
                fwrite($client, $reply . "\r\n");
                if ($command === 'QUIT') {
                    exit(0);
                }
            }
            exit(1);
            PHP;
        $server = new Process([PHP_BINARY, '-r', $script]);
        $server->setTimeout(10)->start();

        try {
            $this->assertTrue($server->waitUntil(static fn () => str_contains($server->getOutput(), "\n")));
            [$host, $port] = explode(':', trim($server->getOutput()));
            config(['filesystems.disks.remote' => [
                'driver' => 'ftp', 'host' => $host, 'port' => (int) $port, 'username' => 'test',
                'passive' => false, 'timeout' => 3, 'throw' => true,
            ]]);
            $filesystems = $this->app->make('filesystem');
            $this->runInCoroutine(fn () => $this->assertSame(42, $filesystems->disk('remote')->size('test.txt')));

            $filesystems->purge('remote');
            $this->assertSame(0, $server->wait(), $server->getErrorOutput());
        } finally {
            $server->stop(1);
        }
    }
}
