<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Contracts\Console\Kernel as ConsoleKernelContract;

/**
 * @method static \Hypervel\Foundation\Console\Kernel addCommandPaths(array<array-key, string> $paths)
 * @method static \Hypervel\Foundation\Console\Kernel addCommandRoutePaths(array<array-key, string> $paths)
 * @method static \Hypervel\Foundation\Console\Kernel addCommands(array<array-key, string> $commands)
 * @method static array<string, \Symfony\Component\Console\Command\Command> all()
 * @method static void alwaysUseDiscoveredCommands(null|(\Closure(): list<class-string<\Symfony\Component\Console\Command\Command>>) $callback)
 * @method static void bootstrap()
 * @method static void bootstrapWithoutBootingProviders()
 * @method static int call(string $command, array<array-key, mixed> $parameters = [], \Symfony\Component\Console\Output\OutputInterface|null $outputBuffer = null)
 * @method static int callInput(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface|null $outputBuffer = null)
 * @method static \Hypervel\Foundation\Console\ClosureCommand command(string $signature, \Closure $callback)
 * @method static \Hypervel\Support\CarbonImmutable|null commandStartedAt()
 * @method static null|array<int, string> discoveredCommands()
 * @method static \Symfony\Component\Console\Command\Command|null findCommand(string $name)
 * @method static void flushState()
 * @method static \Hypervel\Contracts\Console\Application getArtisan()
 * @method static int handle(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface|null $output = null)
 * @method static string output()
 * @method static \Hypervel\Foundation\Bus\PendingDispatch queue(string $command, array<array-key, mixed> $parameters = [])
 * @method static void registerCommand(\Symfony\Component\Console\Command\Command $command)
 * @method static \Hypervel\Console\Scheduling\Schedule resolveConsoleSchedule()
 * @method static void setArtisan(\Hypervel\Contracts\Console\Application|null $artisan)
 * @method static void terminate(\Symfony\Component\Console\Input\InputInterface $input, int $status)
 * @method static void whenCommandLifecycleIsLongerThan(\Carbon\CarbonInterval|\DateTimeInterface|int|float $threshold, (callable(\Hypervel\Support\CarbonImmutable, \Symfony\Component\Console\Input\InputInterface, int): mixed) $handler)
 *
 * @see \Hypervel\Foundation\Console\Kernel
 */
class Artisan extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return ConsoleKernelContract::class;
    }
}
