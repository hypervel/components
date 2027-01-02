<?php

declare(strict_types=1);

namespace Hypervel\Scout\Engines\Concerns;

use Hypervel\Ai\Embeddings;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Exceptions\ScoutException;

use function class_exists;
use function filter_var;
use function get_debug_type;
use function is_array;
use function is_int;
use function is_string;
use function trim;
use function ucfirst;

trait ResolvesEmbeddings
{
    /**
     * @return array<string, mixed>
     */
    protected function modelSettings(Model $model): array
    {
        return $this->config['model-settings'][$model::class] ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    protected function embeddingSettings(Model $model): array
    {
        $settings = $this->modelSettings($model)['embedding'] ?? null;

        if (! is_array($settings)) {
            throw new ScoutException('No ' . ucfirst(self::NATIVE_EMBEDDING_DRIVER) . ' embedding settings have been configured for [' . $model::class . '].');
        }

        $field = self::EMBEDDING_FIELD;
        if (! is_string($settings[$field] ?? null) || trim($settings[$field]) === '') {
            throw new ScoutException(ucfirst(self::NATIVE_EMBEDDING_DRIVER) . " embedding settings must contain an [{$field}].");
        }

        $driver = $settings['driver'] ?? 'hypervel-ai';

        if ($driver === self::NATIVE_EMBEDDING_DRIVER) {
            return $settings;
        }

        if ($driver !== 'hypervel-ai') {
            $name = is_string($driver) ? $driver : get_debug_type($driver);
            throw new ScoutException("The [{$name}] " . ucfirst(self::NATIVE_EMBEDDING_DRIVER) . ' embedding driver is not supported.');
        }

        $dimensions = $settings['dimensions'] ?? null;
        if (is_string($dimensions)) {
            $dimensions = filter_var($dimensions, FILTER_VALIDATE_INT);
        }

        if (! is_int($dimensions) || $dimensions < 1) {
            throw new ScoutException(ucfirst(self::NATIVE_EMBEDDING_DRIVER) . ' embedding [dimensions] must be a positive integer.');
        }

        $settings['driver'] = $driver;
        $settings['dimensions'] = $dimensions;

        return $settings;
    }

    /**
     * @param array<string, mixed> $settings
     */
    protected function usesNativeEmbeddings(array $settings): bool
    {
        return $settings['driver'] === self::NATIVE_EMBEDDING_DRIVER;
    }

    /**
     * @param list<string> $inputs
     * @param array<string, mixed> $settings
     * @return array<int, array<int, float|int>>
     */
    protected function generateEmbeddings(array $inputs, array $settings): array
    {
        if (! class_exists(Embeddings::class)) {
            throw new ScoutException('Semantic search requires the Hypervel AI SDK. Please install the [hypervel/ai] package.');
        }

        return Embeddings::for($inputs)
            ->dimensions($settings['dimensions'])
            ->cache()
            ->generate($settings['provider'] ?? null, $settings['model'] ?? null)->embeddings;
    }
}
