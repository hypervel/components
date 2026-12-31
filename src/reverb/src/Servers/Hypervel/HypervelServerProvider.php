<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Servers\Hypervel;

use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Core\Events\AfterWorkerStart;
use Hypervel\Core\Events\BeforeServerStart;
use Hypervel\Core\Swoole\StripedLock;
use Hypervel\Redis\RedisConfig;
use Hypervel\Reverb\Contracts\ServerProvider;
use Hypervel\Reverb\Protocols\Pusher\PusherPubSubIncomingMessageHandler;
use Hypervel\Reverb\Servers\Hypervel\Contracts\PubSubIncomingMessageHandler;
use Hypervel\Reverb\Servers\Hypervel\Contracts\PubSubProvider;
use Hypervel\Reverb\Servers\Hypervel\Contracts\SharedState;
use Hypervel\Reverb\Servers\Hypervel\Scaling\RedisPubSubProvider;
use Hypervel\Reverb\Servers\Hypervel\Scaling\RedisSharedState;
use Hypervel\Reverb\Servers\Hypervel\Scaling\SwooleTableSharedState;
use Hypervel\Support\Attributes\TestsOnly;
use InvalidArgumentException;
use Swoole\Table;

use function sprintf;

class HypervelServerProvider extends ServerProvider
{
    /**
     * Whether the server should publish events to Redis pub/sub.
     */
    protected bool $publishesEvents;

    /**
     * Create a new server provider instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        protected Container $app,
        protected array $config,
    ) {
        $this->publishesEvents = $this->config['scaling']['enabled'];
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $connectionName = $this->app->make('config')->string('reverb.redis_connection');
        if ($this->shouldPublishEvents()) {
            $connection = $this->app->make(RedisConfig::class)->connectionConfig($connectionName);
            if ($connection['cluster']['enabled'] ?? false) {
                throw new InvalidArgumentException(sprintf(
                    "Reverb scaling does not support Redis Cluster. Disable 'reverb.servers.reverb.scaling.enabled' or set 'database.redis.%s.cluster.enabled' to false.",
                    $connectionName,
                ));
            }

            $this->app->singleton(SharedState::class, static fn (Container $app) => new RedisSharedState(
                $app->make(RedisFactory::class)->connection($connectionName),
            ));
        } else {
            // Bound lazily so processes that never start the server allocate no shared
            // memory. boot() resolves it on BeforeServerStart, so the tables and the
            // striped locks exist before the fork and are shared by every worker.
            $this->app->singleton(SharedState::class, function (): SwooleTableSharedState {
                $table = new Table($this->config['swoole_shared_state']['rows']);
                $table->column('count', Table::TYPE_INT);
                $table->create();

                $lockTable = new Table($this->config['swoole_shared_state']['lock_rows']);
                $lockTable->column('locked_at', Table::TYPE_FLOAT);
                $lockTable->create();

                return new SwooleTableSharedState($table, $lockTable, new StripedLock);
            });
        }

        $this->app->singletonIf(
            PubSubIncomingMessageHandler::class,
            fn (): PusherPubSubIncomingMessageHandler => new PusherPubSubIncomingMessageHandler,
        );

        $this->app->singleton(PubSubProvider::class, fn (Container $app) => new RedisPubSubProvider(
            $app->make(PubSubIncomingMessageHandler::class),
            $app->make(RedisFactory::class)->connection($connectionName),
            $this->config['scaling']['channel'],
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $events = $this->app->make('events');

        if ($this->shouldNotPublishEvents()) {
            $events->listen(BeforeServerStart::class, function (): void {
                $this->app->make(SharedState::class);
            });
        }

        if ($this->subscribesToEvents()) {
            $events->listen(AfterWorkerStart::class, function (AfterWorkerStart $event) {
                if ($event->server->taskworker) {
                    return;
                }

                $this->app->make(PubSubProvider::class)->connect();
            });
        }
    }

    /**
     * Enable publishing of events.
     *
     * The flag persists on the cached server provider for the worker
     * lifetime and cannot be turned back off.
     */
    #[TestsOnly(whenShared: true)]
    public function withPublishing(): void
    {
        $this->publishesEvents = true;
    }

    /**
     * Determine whether the server should publish events.
     */
    public function shouldPublishEvents(): bool
    {
        return $this->publishesEvents;
    }
}
