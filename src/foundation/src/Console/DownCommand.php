<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Exception;
use Hypervel\Console\Command;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Foundation\Console\Concerns\RecyclesWorkers;
use Hypervel\Foundation\Events\MaintenanceModeEnabled;
use Hypervel\Foundation\Exceptions\RegisterErrorViewPaths;
use Hypervel\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

use function is_null;
use function is_numeric;
use function is_string;
use function sprintf;
use function trim;

#[AsCommand(name: 'down')]
class DownCommand extends Command
{
    use RecyclesWorkers;

    /**
     * The console command signature.
     */
    protected ?string $signature = 'down {--redirect= : The path that users should be redirected to}
                                 {--render= : The view that should be prerendered for display during maintenance mode}
                                 {--retry= : The number of seconds or the datetime after which the request may be retried}
                                 {--refresh= : The number of seconds after which the browser may refresh}
                                 {--secret= : The secret phrase that may be used to bypass maintenance mode}
                                 {--with-secret : Generate a random secret phrase that may be used to bypass maintenance mode}
                                 {--status=503 : The status code that should be used when returning the maintenance mode response}';

    /**
     * The console command description.
     */
    protected string $description = 'Put the application into maintenance / demo mode';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $stateCommitted = false;

        try {
            $wasAlreadyDown = $this->hypervel->maintenanceMode()->active();

            $downFilePayload = $this->getDownFilePayload();

            $this->hypervel->maintenanceMode()->activate($downFilePayload);
            $stateCommitted = true;

            // REMOVED: The pre-bootstrap maintenance.php stub; running workers serve maintenance responses through middleware.

            $exception = null;

            try {
                /** @var Dispatcher $events */
                $events = $this->hypervel->make('events');

                if ($events->hasListeners(MaintenanceModeEnabled::class)) {
                    $events->dispatch(new MaintenanceModeEnabled);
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

            $this->components->info(
                $wasAlreadyDown
                ? 'Maintenance mode options updated.'
                : 'Application is now in maintenance mode.'
            );

            if ($downFilePayload['secret'] !== null) {
                $this->components->info('You may bypass maintenance mode via [' . config()->nullableString('app.url') . "/{$downFilePayload['secret']}].");
            }
        } catch (Throwable $e) {
            try {
                report($e);
            } catch (Throwable) {
            }

            $this->components->error(sprintf(
                $stateCommitted
                    ? 'The application is in maintenance mode, but a follow-up operation failed: %s.'
                    : 'Failed to enter maintenance mode: %s.',
                $e->getMessage(),
            ));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Get the payload to be placed in the "down" file.
     *
     * @return array{except: array<int, string>, redirect: ?string, retry: null|int|string, refresh: mixed, secret: ?string, status: int, template: ?string}
     */
    protected function getDownFilePayload(): array
    {
        return [
            'except' => $this->excludedPaths(),
            'redirect' => $this->redirectPath(),
            'retry' => $this->getRetryTime(),
            'refresh' => $this->option('refresh'),
            'secret' => $this->getSecret(),
            'status' => (int) ($this->option('status') ?? 503),
            'template' => $this->option('render') ? $this->prerenderView() : null,
        ];
    }

    /**
     * Get the paths that should be excluded from maintenance mode.
     *
     * @return array<int, string>
     */
    protected function excludedPaths(): array
    {
        try {
            $appMiddleware = $this->hypervel->getNamespace() . 'Http\Middleware\PreventRequestsDuringMaintenance';

            return $this->hypervel->make($appMiddleware)->getExcludedPaths();
        } catch (Throwable) {
            try {
                return $this->hypervel->make(PreventRequestsDuringMaintenance::class)->getExcludedPaths();
            } catch (Throwable) {
                return [];
            }
        }
    }

    /**
     * Get the path that users should be redirected to.
     */
    protected function redirectPath(): ?string
    {
        if ($this->option('redirect') && $this->option('redirect') !== '/') {
            return '/' . trim($this->option('redirect'), '/');
        }

        return $this->option('redirect');
    }

    /**
     * Prerender the specified view for display during maintenance mode.
     */
    protected function prerenderView(): string
    {
        (new RegisterErrorViewPaths)();

        return view($this->option('render'), [
            'retryAfter' => $this->option('retry'),
        ])->render();
    }

    /**
     * Get the number of seconds or date/time the client should wait before retrying their request.
     */
    protected function getRetryTime(): int|string|null
    {
        $retry = $this->option('retry');

        if (is_numeric($retry) && $retry > 0) {
            return (int) $retry;
        }

        if (is_string($retry) && ! empty($retry)) {
            try {
                $date = CarbonImmutable::parse($retry);

                return $date->toRfc7231String();
            } catch (Exception) {
                return null;
            }
        }

        return null;
    }

    /**
     * Get the secret phrase that may be used to bypass maintenance mode.
     */
    protected function getSecret(): ?string
    {
        return match (true) {
            ! is_null($this->option('secret')) => $this->option('secret'),
            $this->option('with-secret') => Str::random(),
            default => null,
        };
    }
}
