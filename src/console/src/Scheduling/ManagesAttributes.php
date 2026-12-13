<?php

declare(strict_types=1);

namespace Hypervel\Console\Scheduling;

use DateTimeZone;
use Hypervel\Support\Reflector;
use UnitEnum;

use function array_map;
use function array_merge_recursive;
use function func_get_args;
use function Hypervel\Support\enum_value;
use function is_array;

trait ManagesAttributes
{
    /**
     * The cron expression representing the event's frequency.
     */
    public string $expression = '* * * * *';

    /**
     * How often to repeat the event during a minute.
     */
    public ?int $repeatSeconds = null;

    /**
     * The timezone the date should be evaluated on.
     */
    public DateTimeZone|string|null $timezone = null;

    /**
     * The list of environments the command should run under.
     *
     * @var array<int, string>
     */
    public array $environments = [];

    /**
     * Indicates if the command should run in maintenance mode.
     */
    public bool $evenInMaintenanceMode = false;

    /**
     * Indicates if the command should run even when the scheduler is paused.
     */
    public bool $evenWhenPaused = false;

    /**
     * Indicates if the command should not overlap itself.
     */
    public bool $withoutOverlapping = false;

    /**
     * Indicates if the mutex should be released when the process receives a termination signal.
     */
    public bool $releaseOnTerminationSignals = true;

    /**
     * Indicates if the command should only be allowed to run on one server for each cron expression.
     */
    public bool $onOneServer = false;

    /**
     * The number of minutes the mutex should be valid.
     */
    public int $expiresAt = 1440;

    /**
     * Indicates if the command should run in the background.
     */
    public bool $runInBackground = false;

    /**
     * The array of filter callbacks.
     *
     * @var array<int, callable>
     */
    protected array $filters = [];

    /**
     * The array of reject callbacks.
     *
     * @var array<int, callable>
     */
    protected array $rejects = [];

    /**
     * The human-readable description of the event.
     */
    public ?string $description = null;

    /**
     * The arbitrary attributes stored with the event.
     *
     * @var array<array-key, mixed>
     */
    public array $attributes = [];

    // REMOVED: Laravel's user() / $user; coroutine tasks share the scheduler's OS user.

    /**
     * Limit the environments the command should run in.
     *
     * @param array<int, string|UnitEnum>|string|UnitEnum $environments
     * @return $this
     */
    public function environments(UnitEnum|array|string $environments): static
    {
        $this->environments = array_map(
            enum_value(...),
            is_array($environments) ? $environments : func_get_args()
        );

        return $this;
    }

    /**
     * State that the command should run even in maintenance mode.
     *
     * @return $this
     */
    public function evenInMaintenanceMode(): static
    {
        $this->evenInMaintenanceMode = true;

        return $this;
    }

    /**
     * State that the command should run even when the scheduler is paused.
     *
     * @return $this
     */
    public function evenWhenPaused(): static
    {
        $this->evenWhenPaused = true;

        return $this;
    }

    /**
     * Do not allow the event to overlap each other.
     *
     * The expiration time of the underlying cache lock may be specified in minutes.
     *
     * @return $this
     */
    public function withoutOverlapping(int $expiresAt = 1440, bool $releaseOnTerminationSignals = true): static
    {
        $this->withoutOverlapping = true;

        $this->expiresAt = $expiresAt;

        $this->releaseOnTerminationSignals = $releaseOnTerminationSignals;

        return $this->skip(function () {
            return $this->mutex->exists($this);
        });
    }

    /**
     * Allow the event to only run on one server for each cron expression.
     *
     * @return $this
     */
    public function onOneServer(): static
    {
        $this->onOneServer = true;

        return $this;
    }

    /**
     * State that the command should run in the background.
     *
     * @return $this
     */
    public function runInBackground(): static
    {
        $this->runInBackground = true;

        return $this;
    }

    /**
     * Register a callback to further filter the schedule.
     *
     * @return $this
     */
    public function when(bool|callable $callback): static
    {
        $this->filters[] = Reflector::isCallable($callback) ? $callback : function () use ($callback) {
            return $callback;
        };

        return $this;
    }

    /**
     * Register a callback to further filter the schedule.
     *
     * @return $this
     */
    public function skip(bool|callable $callback): static
    {
        $this->rejects[] = Reflector::isCallable($callback) ? $callback : function () use ($callback) {
            return $callback;
        };

        return $this;
    }

    /**
     * Set the human-friendly description of the event.
     *
     * @return $this
     */
    public function name(string $description): static
    {
        return $this->description($description);
    }

    /**
     * Set the human-friendly description of the event.
     *
     * @return $this
     */
    public function description(string $description): static
    {
        $this->description = $description;

        return $this;
    }

    /**
     * Set arbitrary attributes to store with the event.
     *
     * @param array<array-key, mixed> $attributes
     * @return $this
     */
    public function withAttributes(array $attributes): static
    {
        $this->attributes = array_merge_recursive($this->attributes, $attributes);

        return $this;
    }
}
