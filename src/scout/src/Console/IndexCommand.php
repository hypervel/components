<?php

declare(strict_types=1);

namespace Hypervel\Scout\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Scout\Contracts\UpdatesIndexSettings;
use Hypervel\Scout\EngineManager;
use Hypervel\Scout\Exceptions\NotSupportedException;
use Hypervel\Scout\Scout;

use function class_exists;
use function in_array;

/**
 * Create a search index.
 */
class IndexCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'scout:index
        {name : The name of the index}
        {--k|key= : The name of the primary key}';

    /**
     * The console command description.
     */
    protected string $description = 'Create an index';

    /**
     * Execute the console command.
     */
    public function handle(EngineManager $manager, Repository $config): int
    {
        $engine = $manager->engine();

        $options = [];

        $key = $this->option('key');

        if ($key !== null && $key !== '') {
            $options = ['primaryKey' => $key];
        }

        $modelName = (string) $this->argument('name');

        /** @var null|Model $model */
        $model = class_exists($modelName) ? new $modelName : null;

        $name = $this->indexName($modelName, $config);

        $owner = Scout::guardIndexCreation($model, $engine, $name);

        try {
            $engine->createIndex($name, $options);
            $message = "Requested index [{$name}].";
        } catch (NotSupportedException) {
            $message = "Index [{$name}] is created automatically. No settings to apply.";
        }

        if ($engine instanceof UpdatesIndexSettings) {
            $driver = $config->string('scout.driver');

            $settings = $config->nullableArray("scout.{$driver}.index-settings.{$modelName}", null)
                ?? $config->nullableArray("scout.{$driver}.index-settings.{$name}", null)
                ?? [];

            if ($owner instanceof Model
                && $config->boolean('scout.soft_delete')
                && in_array(SoftDeletes::class, class_uses_recursive($owner), true)) {
                $settings = $engine->configureSoftDeleteFilter($settings);
            }

            $settings = Scout::prepareIndexSettingsForOwner($settings, $model, $owner, $engine, $name);

            if ($settings) {
                $engine->updateIndexSettings($name, $settings);
                $message = "Submitted settings for index [{$name}].";
            }
        }

        $this->info($message);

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
