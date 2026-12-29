<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Console;

use Hypervel\Console\Command;
use Hypervel\Horizon\Contracts\MasterSupervisorRepository;
use Hypervel\Horizon\MasterSupervisor;
use Hypervel\Horizon\ProvisioningPlan;
use Swoole\Process;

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
    public function handle(MasterSupervisorRepository $masters): void
    {
        if ($masters->find(MasterSupervisor::name())) {
            $this->components->warn('A master supervisor is already running on this machine.');
            return;
        }

        $environment = $this->option('environment') ?? config('horizon.env') ?? config('app.env');

        $master = (new MasterSupervisor($environment))->handleOutputUsing(function ($type, $line) {
            $this->output->write($line);
        });

        ProvisioningPlan::get(MasterSupervisor::name())->deploy($environment);

        $this->components->info('Horizon started successfully.');

        Process::signal(SIGINT, function () use ($master) {
            $this->output->writeln('');

            $this->components->info('Shutting down.');

            // The handler runs in its own coroutine. Let the monitor loop terminate,
            // so it cannot persist the master record again after it was removed.
            $master->requestTermination();
        });

        $master->monitor();
    }
}
