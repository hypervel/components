<?php

declare(strict_types=1);

namespace Hypervel\Scout\Console\Traits;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Scout\Scout;

use function filter_var;
use function is_int;
use function is_string;

trait ResolvesImportChunkSize
{
    private function resolveImportChunkSize(Repository $config): int|false
    {
        $value = $this->option('chunk') ?? $config->integer('scout.chunk.searchable', Scout::DEFAULT_CHUNK_SIZE);
        $chunk = is_string($value) || is_int($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        if ($chunk === false) {
            $this->error('The chunk size must be a positive integer. Check --chunk or scout.chunk.searchable.');
        }

        return $chunk;
    }
}
