<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Hypervel\Support\Attributes\BootOnly;

use function array_keys;
use function array_map;
use function array_merge;
use function array_values;

/** Shared by all providers and console commands in one application. */
final class ProviderRegistrations
{
    /** @var array<class-string, array<string, string>> */
    private array $publishes = [];

    /** @var array<string, array<class-string, array<string, string>>> */
    private array $publishGroups = [];

    /** @var array<string, true> */
    private array $migrationPaths = [];

    /** @var list<string> */
    public private(set) array $stubDirectories = [];

    /** @var array<string, string> */
    public private(set) array $optimizeCommands = [];

    /** @var array<string, string> */
    public private(set) array $optimizeClearCommands = [];

    /** @var array<string, string> */
    public private(set) array $reloadCommands = [];

    /**
     * Changes affect every subsequent publication in this application.
     *
     * @param class-string $provider
     * @param array<string, string> $paths
     * @param null|list<string>|string $groups
     */
    #[BootOnly]
    public function publish(string $provider, array $paths, array|string|null $groups = null, bool $updateMigrationDates = false): void
    {
        $groups = (array) $groups;

        foreach ($paths as $source => $destination) {
            $this->publishes[$provider][$source] = $destination;

            foreach ($groups as $group) {
                $this->publishGroups[$group][$provider][$source] = $destination;
            }

            if ($updateMigrationDates) {
                $this->migrationPaths[$source] = true;
            }
        }
    }

    /** @return array<string, string> */
    public function pathsToPublish(?string $provider = null, ?string $group = null): array
    {
        $paths = $group === null ? $this->publishes : ($this->publishGroups[$group] ?? []);

        return $provider === null ? array_merge(...array_values($paths)) : ($paths[$provider] ?? []);
    }

    /** @return list<string> */
    public function publishableProviders(): array
    {
        return array_keys($this->publishes);
    }

    public function updatesMigrationDates(string $source): bool
    {
        return isset($this->migrationPaths[$source]);
    }

    /** Shared by all stub publications in this application. */
    #[BootOnly]
    public function registerStubDirectory(string $directory): void
    {
        $this->stubDirectories[] = $directory;
    }

    /** @return list<string> */
    public function publishableGroups(): array
    {
        return array_map(strval(...), array_keys($this->publishGroups));
    }

    /** Changes the tasks run by all later optimize and clear commands. */
    #[BootOnly]
    public function optimize(string $key, ?string $optimize, ?string $clear): void
    {
        if ($optimize !== null) {
            $this->optimizeCommands[$key] = $optimize;
        }

        if ($clear !== null) {
            $this->optimizeClearCommands[$key] = $clear;
        }
    }

    /** Changes the tasks run by all later reload commands. */
    #[BootOnly]
    public function reload(string $key, string $reload): void
    {
        $this->reloadCommands[$key] = $reload;
    }
}
