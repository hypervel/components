<?php

declare(strict_types=1);

namespace Hypervel\Foundation;

use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Contracts\Foundation\MaintenanceMode as MaintenanceModeContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Json;
use RuntimeException;

use function is_array;

class FileBasedMaintenanceMode implements MaintenanceModeContract
{
    public function __construct(protected Filesystem $files = new Filesystem)
    {
    }

    /**
     * Take the application down for maintenance.
     */
    public function activate(array $payload): void
    {
        $this->files->replace(
            $this->path(),
            Json::encode($payload, JSON_PRETTY_PRINT)
        );
    }

    /**
     * Take the application out of maintenance.
     */
    public function deactivate(): void
    {
        $path = $this->path();

        if ($this->files->exists($path)
            && ! $this->files->delete($path)
            && $this->files->exists($path)) {
            throw new RuntimeException("Unable to remove the maintenance mode file [{$path}].");
        }
    }

    /**
     * Determine if the application is currently down for maintenance.
     */
    public function active(): bool
    {
        return $this->files->exists($this->path());
    }

    /**
     * Get the data array which was provided when the application was placed into maintenance.
     *
     * @throws FileNotFoundException
     */
    public function data(): array
    {
        try {
            $contents = $this->files->get($this->path());
        } catch (FileNotFoundException $exception) {
            if ($this->active()) {
                throw $exception;
            }

            // The cached snapshot and middleware recheck activity for an empty payload.
            return [];
        }

        $data = Json::decode($contents);

        if (! is_array($data)) {
            throw new RuntimeException('The maintenance mode file does not contain a valid payload.');
        }

        return $data;
    }

    /**
     * Get the path where the file is stored that signals that the application is down for maintenance.
     */
    protected function path(): string
    {
        return storage_path('framework/down');
    }
}
