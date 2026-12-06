<?php

declare(strict_types=1);

namespace Hypervel\Tests\Server;

use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Core\Events\BeforeMainServerStart;
use Hypervel\Core\Events\BeforeServerStart;
use Hypervel\Server\Event;
use Hypervel\Server\Server;
use Hypervel\Server\ServerConfig;
use Hypervel\Server\ServerInterface;
use Hypervel\Server\ServerManager;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Log\LoggerInterface;
use Swoole\Exception as SwooleException;

use function array_map;
use function defined;

class ServerNativeTest extends TestCase
{
    use VerifiesDoubles;

    protected bool $runTestsInCoroutine = false;

    // A real Swoole\Server owns process-global native lifecycle state that a reusable
    // PHPUnit worker must not inherit. On the 6.2.2 floor the symptom is concrete: the
    // discarded server leaves SwooleG.server set, and later coroutine timers never fire.
    #[RunInSeparateProcess]
    public function testSecondarySettingsFailureStopsConfigurationBeforePublication(): void
    {
        if (! defined('SWOOLE_SSL')) {
            $this->markTestSkipped('Swoole was not compiled with SSL support.');
        }

        $events = [];
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->with(BeforeMainServerStart::class)->returns(true);
        $dispatcher->expects('hasListeners')->with(BeforeServerStart::class)->returns(true);
        $dispatcher->expects('dispatch')->times(2)->resolves(
            static function (object $event) use (&$events): null {
                $events[] = $event;

                return null;
            },
        );
        $container = Double::for(Container::class, override: true)->strict();
        $container->expects('has')->never();
        $server = new ServerNativeTestServer(
            $container->instance(),
            Double::for(LoggerInterface::class)->strict(),
            $dispatcher,
        );

        try {
            $server->init(new ServerConfig([
                'servers' => [
                    [
                        'name' => 'http',
                        'type' => ServerInterface::SERVER_HTTP,
                        'host' => '127.0.0.1',
                        'port' => 0,
                    ],
                    [
                        'name' => 'tls',
                        'type' => ServerInterface::SERVER_BASE,
                        'host' => '127.0.0.1',
                        'port' => 0,
                        'sock_type' => SWOOLE_SOCK_TCP | SWOOLE_SSL,
                        'settings' => [
                            'ssl_sni_certs' => ['example.test' => 'not-an-array'],
                        ],
                        'callbacks' => [
                            Event::ON_RECEIVE => static function (): void {
                            },
                            Event::ON_BEFORE_START => [ServerNativeBeforeStartCallback::class, 'handle'],
                        ],
                    ],
                ],
            ]));

            $this->fail('No exception was thrown.');
        } catch (SwooleException $exception) {
            $this->assertSame('invalid SNI_cert setting', $exception->getMessage());
        }

        $this->assertSame(
            [BeforeMainServerStart::class, BeforeServerStart::class],
            array_map(static fn (object $event): string => $event::class, $events),
        );
        $this->assertFalse(ServerManager::has('tls'));
        $this->assertNull($server->getServer()->ports[1]->getCallback(Event::ON_RECEIVE));
    }
}

class ServerNativeTestServer extends Server
{
    /**
     * Keep unrelated native callbacks out of the configuration test.
     */
    protected function defaultCallbacks(): array
    {
        return [];
    }
}

class ServerNativeBeforeStartCallback
{
    /**
     * Accept the secondary server startup callback.
     */
    public function handle(): void
    {
    }
}
