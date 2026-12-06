<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Foundation\Console\Concerns\RecyclesWorkers;
use Hypervel\Foundation\Events\MaintenanceModeDisabled;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

use function sprintf;

#[AsCommand(name: 'up')]
class UpCommand extends Command
{
    use RecyclesWorkers;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'up';

    /**
     * The console command description.
     */
    protected string $description = 'Bring the application out of maintenance mode';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $stateCommitted = false;

        try {
            if (! $this->hypervel->maintenanceMode()->active()) {
                $this->components->info('Application is already up.');

                return self::SUCCESS;
            }

            $this->hypervel->maintenanceMode()->deactivate();
            $stateCommitted = true;

            $exception = null;

            try {
                /** @var Dispatcher $events */
                $events = $this->hypervel->make('events');

                if ($events->hasListeners(MaintenanceModeDisabled::class)) {
                    $events->dispatch(new MaintenanceModeDisabled);
                }
            } catch (Throwable $throwable) {
                $exception = $throwable;
            }

            try {
                $this->recycleWorkers();
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }

            if ($exception !== null) {
                throw $exception;
            }

            $this->components->info('Application is now live.');
        } catch (Throwable $e) {
            try {
                report($e);
            } catch (Throwable) {
            }

            $this->components->error(sprintf(
                $stateCommitted
                    ? 'The application is live, but a follow-up operation failed: %s.'
                    : 'Failed to disable maintenance mode: %s.',
                $e->getMessage(),
            ));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
