<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Connectors;

use Closure;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\Connectors\BastionConnector;
use Hypervel\Ssh\Connectors\ConnectedSession;
use Hypervel\Ssh\Connectors\DirectConnector;
use Hypervel\Ssh\Connectors\JumpChain;
use Hypervel\Ssh\Contracts\Driver;
use Hypervel\Ssh\Exceptions\ConnectionException;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\SshManager;
use Hypervel\Ssh\Tunnel\Tunnel;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_map;
use function is_resource;

class BastionConnectorTest extends TestCase
{
    /**
     * Assert a bastion connection failure acquires no later resources.
     */
    public function testBastionConnectionFailureAcquiresNoLaterResources(): void
    {
        $scenario = new BastionConnectorTestScenario;
        $failure = new RuntimeException('bastion connection failed');
        $scenario->bastionConnectionFailure = $failure;

        try {
            $scenario->connect();
            $this->fail('Expected the bastion connection to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertSame(['bastion-connect'], $scenario->order);
        }
    }

    /**
     * Assert tunnel creation failure disconnects the bastion.
     */
    public function testTunnelCreationFailureDisconnectsTheBastion(): void
    {
        $scenario = new BastionConnectorTestScenario;
        $failure = new RuntimeException('tunnel failed');
        $scenario->tunnelFailure = $failure;

        try {
            $scenario->connect();
            $this->fail('Expected tunnel creation to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertSame(['bastion-connect', 'tunnel', 'bastion-disconnect'], $scenario->order);
        }
    }

    /**
     * Assert bridge creation failure closes the tunnel and bastion.
     */
    public function testBridgeCreationFailureClosesEarlierResourcesInReverseOrder(): void
    {
        $scenario = new BastionConnectorTestScenario;
        $failure = new RuntimeException('bridge failed');
        $scenario->bridgeFailure = $failure;

        try {
            $scenario->connect();
            $this->fail('Expected bridge creation to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertSame([
                'bastion-connect',
                'tunnel',
                'bridge',
                'tunnel-close',
                'bastion-disconnect',
            ], $scenario->order);
        }
    }

    #[TestWith([null])]
    #[TestWith(['bridgeCleanupFailure'])]
    #[TestWith(['tunnelCloseFailure'])]
    #[TestWith(['bastionDisconnectFailure'])]
    public function testDestinationConnectionFailurePreservesContextAndReleasesEveryResource(?string $canceledCleanup): void
    {
        $scenario = new BastionConnectorTestScenario;
        $failure = new ConnectionException('destination failed');
        $scenario->destinationFailure = $failure;
        $scenario->bridgeCleanupFailure = new RuntimeException('bridge cleanup failed');
        $scenario->tunnelCloseFailure = new RuntimeException('tunnel close failed');
        $scenario->bastionDisconnectFailure = new RuntimeException('bastion disconnect failed');
        $cancellation = new RuntimeException('Cleanup canceled.', previous: new CanceledException('Canceled.'));
        if ($canceledCleanup !== null) {
            $scenario->{$canceledCleanup} = $cancellation;
        }

        try {
            $scenario->connect();
            $this->fail('Expected destination connection to fail.');
        } catch (RuntimeException $exception) {
            if ($canceledCleanup === null) {
                $this->assertSame($failure, $exception->getPrevious());
            } else {
                $this->assertSame($cancellation, $exception);
            }
            $this->assertSame([
                'bastion-connect',
                'tunnel',
                'bridge',
                'destination-connect',
                'bridge-cleanup',
                'tunnel-close',
                'bastion-disconnect',
            ], $scenario->order);
        }
    }

    /**
     * Assert a non-connection destination failure is not replaced.
     */
    public function testNonConnectionDestinationFailureRemainsPrimary(): void
    {
        $scenario = new BastionConnectorTestScenario;
        $failure = new RuntimeException('destination setup failed');
        $scenario->destinationFailure = $failure;

        try {
            $scenario->connect();
            $this->fail('Expected destination setup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertSame([
                'bastion-connect',
                'tunnel',
                'bridge',
                'destination-connect',
                'bridge-cleanup',
                'tunnel-close',
                'bastion-disconnect',
            ], $scenario->order);
        }
    }

    /**
     * Assert successful disconnect attempts every cleanup and throws the first failure.
     */
    public function testSuccessfulDisconnectAttemptsEveryCleanupAndThrowsTheFirstFailure(): void
    {
        $scenario = new BastionConnectorTestScenario;
        $failure = new RuntimeException('bridge cleanup failed');
        $scenario->bridgeCleanupFailure = $failure;
        $scenario->tunnelCloseFailure = new RuntimeException('tunnel close failed');
        $scenario->bastionDisconnectFailure = new RuntimeException('bastion disconnect failed');
        $connectedSession = $scenario->connect();

        $this->assertSame('operation-id', $scenario->bastionContext?->operationId);

        try {
            ($connectedSession->disconnectCallbacks()[0])();
            $this->fail('Expected cleanup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertSame([
                'bastion-connect',
                'tunnel',
                'bridge',
                'destination-connect',
                'bridge-cleanup',
                'tunnel-close',
                'bastion-disconnect',
            ], $scenario->order);
        } finally {
            if (is_resource($connectedSession->session())) {
                fclose($connectedSession->session());
            }
        }
    }

    /**
     * Assert each bastion reaches the driver with its recipe timeout overrides intact.
     */
    public function testBastionConnectionPreservesRecipeTimeoutOverrides(): void
    {
        $scenario = new BastionConnectorTestScenario;
        $scenario->bastionConnectTimeout = 11.0;
        $scenario->bastionAuthTimeout = 13.0;
        $connectedSession = $scenario->connect();

        try {
            $this->assertSame(11.0, $scenario->connectedBastion?->getConnectTimeout());
            $this->assertSame(13.0, $scenario->connectedBastion?->getAuthTimeout());
        } finally {
            ($connectedSession->disconnectCallbacks()[0])();

            if (is_resource($connectedSession->session())) {
                fclose($connectedSession->session());
            }
        }
    }

    /**
     * Assert flat and nested bastion routes are merged without erasing either route.
     */
    public function testBastionConnectionPreservesFlatAndNestedRoutes(): void
    {
        $manager = new BastionConnectorTestManager;
        $flatBastion = new PendingConnection($manager, 'flat.internal');
        $nestedOuterBastion = new PendingConnection($manager, 'nested-outer.internal');
        $nestedInnerBastion = (new PendingConnection($manager, 'nested-inner.internal'))
            ->through($nestedOuterBastion);
        $lastBastion = (new PendingConnection($manager, 'last.internal'))
            ->through($nestedInnerBastion);
        $scenario = new BastionConnectorTestScenario;
        $connectedSession = $scenario->connect([$flatBastion, $lastBastion]);

        try {
            $this->assertSame('last.internal', $scenario->connectedBastion?->host());
            $this->assertSame(
                ['flat.internal', 'nested-inner.internal'],
                array_map(
                    fn (PendingConnection $bastion): string => $bastion->host(),
                    $scenario->connectedBastion?->bastions() ?? [],
                ),
            );
            $this->assertSame(
                ['nested-outer.internal'],
                array_map(
                    fn (PendingConnection $bastion): string => $bastion->host(),
                    $scenario->connectedBastion?->bastions()[1]->bastions() ?? [],
                ),
            );
        } finally {
            ($connectedSession->disconnectCallbacks()[0])();

            if (is_resource($connectedSession->session())) {
                fclose($connectedSession->session());
            }
        }
    }
}

class BastionConnectorTestScenario
{
    /**
     * @var array<int, string>
     */
    public array $order = [];

    public ?Throwable $bastionConnectionFailure = null;

    public ?Throwable $tunnelFailure = null;

    public ?Throwable $bridgeFailure = null;

    public ?Throwable $destinationFailure = null;

    public ?Throwable $bridgeCleanupFailure = null;

    public ?Throwable $tunnelCloseFailure = null;

    public ?Throwable $bastionDisconnectFailure = null;

    public ?OperationContext $bastionContext = null;

    public ?PendingConnection $connectedBastion = null;

    public ?float $bastionConnectTimeout = null;

    public ?float $bastionAuthTimeout = null;

    /**
     * Connect through the configured test scenario.
     *
     * @param null|array<int, PendingConnection> $bastions
     */
    public function connect(?array $bastions = null): ConnectedSession
    {
        $manager = new BastionConnectorTestManager;
        $destination = new PendingConnection($manager, 'node.internal');
        $bastion = new PendingConnection($manager, 'bastion.internal');

        if ($this->bastionConnectTimeout !== null) {
            $bastion->connectTimeout($this->bastionConnectTimeout);
        }

        if ($this->bastionAuthTimeout !== null) {
            $bastion->authTimeout($this->bastionAuthTimeout);
        }

        $connector = new BastionConnector(
            new BastionConnectorTestDriver($this),
            new BastionConnectorTestDirectConnector($this),
            new JumpChain($bastions ?? [$bastion]),
            Closure::fromCallable([$this, 'bridge']),
        );

        return $connector->connect($destination, new OperationContext('operation-id', null, 60, 30));
    }

    /**
     * Create a test loopback bridge.
     *
     * @return array{0: string, 1: int, 2: callable}
     */
    public function bridge(Tunnel $tunnel): array
    {
        $this->order[] = 'bridge';

        if ($this->bridgeFailure !== null) {
            throw $this->bridgeFailure;
        }

        return ['127.0.0.1', 2200, function (): void {
            $this->order[] = 'bridge-cleanup';

            if ($this->bridgeCleanupFailure !== null) {
                throw $this->bridgeCleanupFailure;
            }
        }];
    }
}

class BastionConnectorTestDriver implements Driver
{
    public function __construct(
        protected BastionConnectorTestScenario $scenario,
    ) {
    }

    /**
     * Connect to the test bastion.
     */
    public function connect(
        PendingConnection $connection,
        OperationContext $context,
        ?float $connectTimeout = null,
        ?float $authTimeout = null,
    ): Connection {
        $this->scenario->order[] = 'bastion-connect';
        $this->scenario->bastionContext = $context;
        $this->scenario->connectedBastion = $connection;

        if ($this->scenario->bastionConnectionFailure !== null) {
            throw $this->scenario->bastionConnectionFailure;
        }

        return new BastionConnectorTestConnection($this->scenario);
    }
}

class BastionConnectorTestConnection extends Connection
{
    public function __construct(
        protected BastionConnectorTestScenario $scenario,
    ) {
    }

    /**
     * Open the test tunnel.
     */
    public function tunnel(OperationContext $context, string $host, int $port): Tunnel
    {
        $this->scenario->order[] = 'tunnel';

        if ($this->scenario->tunnelFailure !== null) {
            throw $this->scenario->tunnelFailure;
        }

        return new Tunnel(fopen('php://temp', 'r+'), $host, $port, function (): void {
            $this->scenario->order[] = 'tunnel-close';

            if ($this->scenario->tunnelCloseFailure !== null) {
                throw $this->scenario->tunnelCloseFailure;
            }
        });
    }

    /**
     * Disconnect the test bastion.
     */
    public function disconnect(): void
    {
        $this->scenario->order[] = 'bastion-disconnect';

        if ($this->scenario->bastionDisconnectFailure !== null) {
            throw $this->scenario->bastionDisconnectFailure;
        }
    }
}

class BastionConnectorTestDirectConnector extends DirectConnector
{
    public function __construct(
        protected BastionConnectorTestScenario $scenario,
    ) {
    }

    /**
     * Connect to the test destination.
     */
    public function connectHost(PendingConnection $connection, string $host, int $port): mixed
    {
        $this->scenario->order[] = 'destination-connect';

        if ($this->scenario->destinationFailure !== null) {
            throw $this->scenario->destinationFailure;
        }

        return fopen('php://temp', 'r+');
    }
}

class BastionConnectorTestManager extends SshManager
{
    public function __construct()
    {
    }

    /**
     * Get the default SSH port.
     */
    public function defaultPort(): int
    {
        return 22;
    }
}
