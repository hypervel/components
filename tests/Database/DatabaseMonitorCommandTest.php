<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Console\MonitorCommand;
use Hypervel\Database\Events\DatabaseBusy;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

class DatabaseMonitorCommandTest extends TestCase
{
    use VerifiesDoubles;

    public function testOmittingTheListChecksTheResolversDefaultConnection(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('threadCount')->returns(1);

        // The resolver's default can differ from the configured one inside a scoped default connection.
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->expects('getDefaultConnection')->returns('tenant');
        $resolver->expects('connection')->with('tenant')->returns($connection);

        $command = new MonitorCommand($resolver, Double::for(Dispatcher::class)->strict());
        $command->setHypervel($this->app);

        $this->assertSame(0, $command->run(new ArrayInput([]), new NullOutput));
    }

    public function testOmittingTheListFailsWithoutADefaultConnection(): void
    {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->expects('getDefaultConnection')->returns(null);
        $resolver->expects('connection')->never();

        $command = new MonitorCommand($resolver, Double::for(Dispatcher::class)->strict());
        $command->setHypervel($this->app);

        $this->assertSame(1, $command->run(new ArrayInput([]), new NullOutput));
    }

    public function testMonitorCommandPreservesConnectionNameZero(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('threadCount')->returns(1);

        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->expects('connection')->with('0')->returns($connection);

        $command = new MonitorCommand($resolver, Double::for(Dispatcher::class)->strict());
        $command->setHypervel($this->app);

        $this->assertSame(0, $command->run(new ArrayInput(['--databases' => '0']), new NullOutput));
    }

    /**
     * @param array<string, string> $input
     */
    #[TestWith([['--max' => 'many']])]
    #[TestWith([['--max' => '-1']])]
    #[TestWith([['--databases' => 'primary, ,replica']])]
    #[TestWith([['--databases' => '']])]
    public function testAnUnusableThresholdOrDatabaseListFailsBeforeAnyDatabaseIsRead(array $input): void
    {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $events = Double::for(Dispatcher::class)->strict();
        $command = new MonitorCommand($resolver, $events);
        $command->setHypervel($this->app);

        $this->assertSame(1, $command->run(new ArrayInput($input + ['--databases' => 'primary']), new NullOutput));
        $resolver->unused();
        $events->unused();
    }

    public function testADatabaseAtTheThresholdIsBusyAndOneWithoutACountIsNot(): void
    {
        $counted = Double::for(Connection::class)->strict();
        $counted->expects('threadCount')->returns(0);
        $uncounted = Double::for(Connection::class)->strict();
        $uncounted->expects('threadCount')->returns(null);
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->expects('connection')->with('primary')->returns($counted);
        $resolver->expects('connection')->with('embedded')->returns($uncounted);
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(DatabaseBusy::class)->returns(true);
        $events->expects('dispatch')->with(Argument::satisfies(
            static fn (DatabaseBusy $event): bool => $event->connectionName === 'primary'
                && $event->connections === 0
        ));
        $command = new MonitorCommand($resolver, $events);
        $command->setHypervel($this->app);
        $output = new BufferedOutput;

        $this->assertSame(0, $command->run(new ArrayInput([
            '--databases' => 'primary, embedded',
            '--max' => '0',
        ]), $output));
        $this->assertMatchesRegularExpression('/primary \.+ \[0\] ALERT\s+embedded \.+ UNAVAILABLE/', $output->fetch());
    }

    public function testBusyEventIsNotDispatchedWithoutListeners(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('threadCount')->returns(2);
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->expects('connection')->with('primary')->returns($connection);
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(DatabaseBusy::class)->returns(false);
        $events->expects('dispatch')->never();
        $command = new MonitorCommand($resolver, $events);
        $command->setHypervel($this->app);

        $this->assertSame(0, $command->run(new ArrayInput([
            '--databases' => 'primary',
            '--max' => '1',
        ]), new NullOutput));
    }

    public function testBusyEventIsDispatchedWithAListener(): void
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('threadCount')->returns(2);
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->expects('connection')->with('primary')->returns($connection);
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(DatabaseBusy::class)->returns(true);
        $events->expects('dispatch')->with(Argument::satisfies(
            static fn (DatabaseBusy $event): bool => $event->connectionName === 'primary'
                && $event->connections === 2
        ));
        $command = new MonitorCommand($resolver, $events);
        $command->setHypervel($this->app);

        $this->assertSame(0, $command->run(new ArrayInput([
            '--databases' => 'primary',
            '--max' => '1',
        ]), new NullOutput));
    }
}
