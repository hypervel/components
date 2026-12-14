<?php

declare(strict_types=1);

namespace Hypervel\Tests\Broadcasting;

use Ably\AblyRest;
use Ably\Channel;
use Ably\Channels;
use Ably\Models\Message;
use Closure;
use Hypervel\Broadcasting\Broadcasters\AblyBroadcaster;
use Hypervel\Broadcasting\Broadcasters\PusherBroadcaster;
use Hypervel\Broadcasting\Mercure\Hub;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\ObjectPool\Factory;
use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\ObjectPool\PoolDefinition;
use Hypervel\ObjectPool\PoolOptions;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Pusher\Pusher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mercure\Jwt\TokenProviderInterface;
use Symfony\Component\Mercure\Update;

use function array_map;
use function range;

class BroadcastConnectionReleaseTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Configure a pooled session that broadcasting can return before sending.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('database.connections.broadcast', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'pool' => ['testing_enabled' => true, 'max_connections' => 1],
        ]);
    }

    public function testPusherReleasesIdleSessionsAndPreservesTransactionsAndPins(): void
    {
        $observed = [];
        $pusher = Double::for(Pusher::class)->strict();
        $pusher->expects('trigger')->times(12)->resolves(function () use (&$observed): object {
            $observed[] = $this->borrowedConnections();
            DB::connection('broadcast')->selectOne('select 1');

            return (object) [];
        });
        $broadcaster = new PusherBroadcaster($this->app, $pusher);

        // Encrypted channels are triggered one at a time after the chunks.
        $channels = [...array_map(static fn (int $id): string => 'orders.' . $id, range(1, 201)), 'private-encrypted-orders'];
        $this->sendInEachScope(fn () => $broadcaster->broadcast($channels, 'created'));

        $this->assertSame([0, 0, 0, 0, 1, 1, 1, 1, 1, 1, 1, 1], $observed);
    }

    public function testAblyReleasesAfterPreparingTheMessage(): void
    {
        $observed = [];
        $ably = Double::for(AblyRest::class)->strict();
        $channel = Double::for(Channel::class)->strict();
        $channel->expects('publish')->times(3)->resolves(function () use (&$observed): void {
            $observed[] = $this->borrowedConnections();
        });
        $channel->expects('getCipherParams')->times(3)->returns(null);
        $ably->channels = Double::for(Channels::class)->strict();
        $ably->channels->expects('get')->times(3)->returns($channel);
        $ably->channels->expects('release')->times(3);
        $broadcaster = Double::for(new AblyBroadcaster($this->app, $ably))->passthru();
        $broadcaster->expects('buildAblyMessage')->times(3)->resolves(static function (): Message {
            DB::connection('broadcast')->selectOne('select 1');

            return new Message;
        });

        $this->sendInEachScope(fn () => $broadcaster->broadcast(['orders'], 'created'));

        $this->assertSame([0, 1, 1], $observed);
    }

    public function testMercureReleasesBeforeBorrowingItsHttpClient(): void
    {
        $observed = [];
        $token = Double::for(TokenProviderInterface::class)->strict();
        $token->allows('getJwt')->returns('test.token.signature');
        $hub = new Hub(
            new PoolDefinition('release-test', 'mercure', 'release-test', PoolOptions::fromArray([])),
            function () use (&$observed): MockHttpClient {
                $this->assertSame(0, $this->borrowedConnections());

                return new MockHttpClient(function () use (&$observed): MockResponse {
                    $observed[] = $this->borrowedConnections();

                    return new MockResponse('event-id');
                });
            },
            $this->app->make(Factory::class),
            $this->app->make(UrlGenerator::class),
            'https://hub.test/.well-known/mercure',
            $token,
        );

        $this->sendInEachScope(fn () => $hub->publish(new Update('orders', 'created')));

        $this->assertSame([0, 1, 1], $observed);
    }

    /**
     * Exercise ordinary sending and the two explicit session ownership scopes.
     */
    protected function sendInEachScope(Closure $send): void
    {
        $connection = DB::connection('broadcast');
        $connection->selectOne('select 1');
        $send();
        $connection->transaction($send);
        $connection->withPinnedSession(function () use ($connection, $send): void {
            $connection->selectOne('select 1');
            $send();
        });
    }

    /**
     * Observe database occupancy at the outbound transport boundary.
     */
    protected function borrowedConnections(): int
    {
        return $this->app->make(PoolManager::class)->pool('broadcast')->getBorrowedCount();
    }
}
