<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Console;

use Hypervel\Console\Command;
use Hypervel\Horizon\Contracts\MasterSupervisorRepository;
use Hypervel\Horizon\MasterSupervisor;
use Hypervel\Horizon\ProvisioningPlan;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon')]
class HorizonCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'horizon {--environment= : The environment name}';

    /**
     * The console command description.
     */
    protected string $description = 'Start a master supervisor in the foreground';

    /**
     * Execute the console command.
     */
    public function handle(MasterSupervisorRepository $masters): int
    {
        if ($masters->find(MasterSupervisor::name())) {
            $this->components->warn('A master supervisor is already running on this machine.');

            return self::SUCCESS;
        }

        $environment = $this->option('environment') ?? config()->nullableString('horizon.env') ?? config()->string('app.env');

        $master = (new MasterSupervisor($environment))->handleOutputUsing(function ($type, $line) {
            $this->output->write($line);
        });

        ProvisioningPlan::get(MasterSupervisor::name())->deploy($environment);

        $this->components->info('Horizon started successfully.');

        $this->trap(SIGINT, function () use ($master) {
            $this->output->writeln('');

            $this->components->info('Shutting down.');

            // The trap runs in another coroutine. Let the monitor loop shut down so it cannot recreate the master record.
            $master->requestTermination();
        });

        return $master->monitor();
    }
}
