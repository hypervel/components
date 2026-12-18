<?php

declare(strict_types=1);

namespace Hypervel\Scout\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Scout\Contracts\UpdatesIndexSettings;
use Hypervel\Scout\EngineManager;
use Hypervel\Scout\Scout;
use Symfony\Component\Console\Attribute\AsCommand;

use function class_exists;
use function count;
use function in_array;
use function is_array;

/**
 * Sync configured index settings with the search engine.
 */
#[AsCommand(name: 'scout:sync-index-settings')]
class SyncIndexSettingsCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'scout:sync-index-settings
        {--driver= : The name of the search engine driver (Defaults to configuration value: `scout.driver`)}';

    /**
     * The console command description.
     */
    protected string $description = 'Sync your configured index settings with your search engine';

    /**
     * Execute the console command.
     */
    public function handle(EngineManager $manager, Repository $config): int
    {
        $driver = $this->option('driver');
        $driver = $driver === null || $driver === '' ? $manager->getDefaultDriver() : $driver;

        $engine = $manager->engine($driver);

        if (! $engine instanceof UpdatesIndexSettings) {
            $this->error("The \"{$driver}\" engine does not support updating index settings.");

            return self::FAILURE;
        }

        [$indexes, $owners] = Scout::prepareSyncIndexSettings(
            $config->array("scout.{$driver}.index-settings", []),
            $engine,
        );

        if (count($indexes) === 0) {
            $this->info("No index settings found for the \"{$driver}\" engine.");

            return self::SUCCESS;
        }

        foreach ($indexes as $name => $settings) {
            if (! is_array($settings)) {
                $name = $settings;
                $settings = [];
            }

            /** @var null|Model $model */
            $model = null;
            if (class_exists($name)) {
                $model = new $name;
            }

            $indexName = $this->indexName($name, $config);
            $owner = $model ?? ($owners[$indexName] ?? null);

            if ($owner instanceof Model
                && $config->boolean('scout.soft_delete')
                && in_array(SoftDeletes::class, class_uses_recursive($owner), true)) {
                $settings = $engine->configureSoftDeleteFilter($settings);
            }

            $settings = Scout::prepareIndexSettingsForOwner($settings, $model, $owner, $engine, $indexName);
            $engine->updateIndexSettings($indexName, $settings);

            $this->info("Settings for the [{$indexName}] index synced successfully.");
        }

        return self::SUCCESS;
    }

    /**
     * Get the fully-qualified index name for the given index.
     */
    protected function indexName(string $name, Repository $config): string
    {
        return Scout::resolveIndexName($name, $config);
    }
}
