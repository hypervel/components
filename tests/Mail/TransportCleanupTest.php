<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mail;

use Hypervel\Core\Events\BeforeServerFork;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Mail\Mailer;
use Hypervel\Mail\MailManager;
use Hypervel\Mail\Transport\ArrayTransport;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Swoole\Server;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Process\Process;

use function dirname;
use function str_contains;
use function substr;
use function trim;

class TransportCleanupTest extends TestCase
{
    use VerifiesDoubles;

    protected bool $runTestsInCoroutine = false;

    public function testSuccessfulSmtpDeliveryExitsCleanlyAfterTheCommandCoroutineEnds(): void
    {
        $server = new Process([PHP_BINARY, __DIR__ . '/../Benchmarks/PooledConnections/Fixtures/smtp-server.php', '0']);
        $server->setTimeout(10);
        $server->start();

        try {
            $this->assertTrue($server->waitUntil(static fn () => str_contains($server->getOutput(), "\n")));
            $this->assertMatchesRegularExpression('/^READY \d+$/', $server->getOutput());
            $port = trim(substr($server->getOutput(), 6));

            $script = <<<'PHP'
                require 'vendor/autoload.php';

                $app = new Hypervel\Container\Container;
                $app->instance('config', new Hypervel\Config\Repository);
                $manager = new Hypervel\Mail\MailManager($app);
                $transport = $manager->createSymfonyTransport([
                    'transport' => 'smtp', 'host' => '127.0.0.1', 'port' => (int) $argv[1], 'timeout' => 3,
                ]);
                Hypervel\Coroutine\run(static function () use ($transport): void {
                    $email = (new Symfony\Component\Mime\Email)->from('from@example.test')->to('to@example.test')->text('test');
                    $transport->send($email);
                    echo 'sent';
                });
                PHP;
            $client = new Process([PHP_BINARY, '-r', $script, $port], dirname(__DIR__, 2));
            $client->setTimeout(10)->mustRun();

            $this->assertSame('sent', $client->getOutput());
        } finally {
            $server->stop(1);
        }
    }

    public function testReplacingAndPurgingDirectTransportsReleaseOnlyTheLastReferenceInACoroutine(): void
    {
        $stops = [];
        $manager = $this->managerWithRecordingTransport($stops);
        $clone = clone $manager->mailer('recording');
        $manager->forgetMailers();
        $this->assertSame([], $stops);

        $clone->setSymfonyTransport(new ArrayTransport);
        $this->assertSame([true], $stops);

        $manager->mailer('recording');
        $manager->purge('recording');
        $this->assertSame([true, true], $stops);
    }

    public function testForkClosesEachCompositeChildOnceAndKeepsItTrackedForReuse(): void
    {
        $stops = [];
        $manager = $this->managerWithRecordingTransport($stops);
        $mailer = $manager->build(['transport' => 'failover', 'mailers' => ['recording']]);
        $event = new BeforeServerFork(Double::for(Server::class)->strict());

        $this->app->make('events')->dispatch($event);
        $this->app->make('events')->dispatch($event);

        $this->assertSame([true, true], $stops);
        unset($mailer);
        $this->assertSame([true, true, true], $stops);
    }

    public function testMailerCanReleaseATransportWithAPropertyHook(): void
    {
        $stops = [];
        $manager = $this->managerWithRecordingTransport($stops);
        $mailer = new class('test', $this->app->make('view'), $manager->createSymfonyTransport(['transport' => 'recording'])) extends Mailer {
            protected TransportInterface $transport {
                set => $value;
            }
        };

        unset($mailer);

        $this->assertSame([true], $stops);
    }

    /**
     * Record the execution context used by both explicit stop and Symfony's destructor.
     */
    private function managerWithRecordingTransport(array &$stops): MailManager
    {
        config(['mail.mailers.recording' => ['transport' => 'recording']]);

        return (new MailManager($this->app))->extend('recording', static function () use (&$stops): EsmtpTransport {
            return new class($stops) extends EsmtpTransport {
                public function __construct(private array &$stops)
                {
                    parent::__construct();
                }

                public function stop(): void
                {
                    $this->stops[] = Coroutine::inCoroutine();
                }
            };
        });
    }
}
