<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use Exception;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Horizon\Contracts\HorizonCommandQueue;
use Hypervel\Horizon\Events\MasterSupervisorDeployed;
use Hypervel\Horizon\MasterSupervisorCommands\AddSupervisor;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use InvalidArgumentException;

use function array_key_exists;
use function array_keys;
use function array_replace_recursive;
use function implode;
use function is_array;
use function posix_getpid;
use function str_contains;

class ProvisioningPlan
{
    /**
     * The raw provisioning plan.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    public array $plan;

    /**
     * The parsed provisioning plan.
     *
     * @var array<string, Collection<string, SupervisorOptions>>
     */
    public array $parsed;

    /**
     * Create a new provisioning plan instance.
     *
     * @param string $master the master supervisor's name
     * @param array<string, array<string, array<string, mixed>>> $plan
     * @param array<string, array<string, mixed>> $defaults
     */
    public function __construct(
        public string $master,
        array $plan,
        array $defaults = []
    ) {
        $this->plan = $this->applyDefaultOptions($plan, $defaults);
        $this->parsed = $this->toSupervisorOptions();
    }

    /**
     * Get the current provisioning plan.
     */
    public static function get(string $master): static
    {
        return new static(
            $master,
            config()->array('horizon.environments'),
            config()->array('horizon.defaults', []),
        );
    }

    /**
     * Apply the default supervisor options to each environment.
     *
     * @param array<string, array<string, array<string, mixed>>> $plan
     * @param array<string, array<string, mixed>> $defaults
     * @return array<string, array<string, array<string, mixed>>>
     */
    protected function applyDefaultOptions(array $plan, array $defaults = []): array
    {
        return collect($plan)->map(function ($plan) use ($defaults) {
            return array_replace_recursive($defaults, $plan);
        })->all();
    }

    /**
     * Get all of the defined environments for the provisioning plan.
     *
     * @return list<string>
     */
    public function environments(): array
    {
        return array_keys($this->parsed);
    }

    /**
     * Determine if the provisioning plan has a given environment.
     */
    public function hasEnvironment(string $environment): bool
    {
        return array_key_exists($environment, $this->parsed);
    }

    /**
     * Deploy a provisioning plan to the current machine.
     */
    public function deploy(string $environment): void
    {
        $supervisors = collect($this->parsed)->first(function ($_, $name) use ($environment) {
            return Str::is($name, $environment);
        });

        if (empty($supervisors)) {
            return;
        }

        foreach ($supervisors as $supervisor => $options) {
            if ($options->maxProcesses > 0) {
                $this->add($options);
            }
        }

        /** @var Dispatcher $events */
        $events = app('events');

        if ($events->hasListeners(MasterSupervisorDeployed::class)) {
            $events->dispatch(new MasterSupervisorDeployed($this->master));
        }
    }

    /**
     * Add a supervisor with the given options.
     */
    protected function add(SupervisorOptions $options): void
    {
        app(HorizonCommandQueue::class)->push(
            MasterSupervisor::commandQueueFor($this->master),
            AddSupervisor::class,
            $options->toArray()
        );
    }

    /**
     * Get the SupervisorOptions for a given environment and supervisor.
     */
    public function optionsFor(string $environment, string $supervisor): ?SupervisorOptions
    {
        return $this->parsed[$environment][$supervisor] ?? null;
    }

    /**
     * Convert the provisioning plan into an array of SupervisorOptions.
     *
     * @return array<string, Collection<string, SupervisorOptions>>
     */
    public function toSupervisorOptions(): array
    {
        return collect($this->plan)->mapWithKeys(function ($plan, $environment) {
            return [$environment => collect($plan)->mapWithKeys(function ($options, $supervisor) {
                return [$supervisor => $this->convert($supervisor, $options)];
            })];
        })->all();
    }

    /**
     * Convert the given array of options into a SupervisorOptions instance.
     *
     * @param array<string, mixed> $options
     */
    protected function convert(string $supervisor, array $options): SupervisorOptions
    {
        $options = collect($options)->mapWithKeys(function ($value, $key) {
            $key = $key === 'tries' ? 'max_tries' : $key;
            $key = $key === 'processes' ? 'max_processes' : $key;
            $value = $key === 'queue' && is_array($value) ? implode(',', $value) : $value;
            $value = $key === 'backoff' && is_array($value) ? implode(',', $value) : $value;

            return [Str::camel($key) => $value];
        })->all();

        if (isset($options['minProcesses']) && $options['minProcesses'] < 1) {
            throw new Exception("The value of [{$supervisor}.minProcesses] must be greater than 0.");
        }

        if ($supervisor === '' || str_contains($supervisor, ':')) {
            throw new InvalidArgumentException("The supervisor key [{$supervisor}] must be non-empty and cannot contain a colon.");
        }

        if (array_key_exists('name', $options)) {
            throw new InvalidArgumentException("Use the supervisor key [{$supervisor}] instead of a name option.");
        }

        $options['name'] = $this->master . ':' . $supervisor;
        $options['parentId'] = posix_getpid();

        return SupervisorOptions::fromArray($options);
    }
}
