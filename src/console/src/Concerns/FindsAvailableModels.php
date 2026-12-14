<?php

declare(strict_types=1);

namespace Hypervel\Console\Concerns;

use Hypervel\Support\Collection;
use Symfony\Component\Finder\Finder;

use function is_dir;

trait FindsAvailableModels
{
    /**
     * Get a list of possible model names.
     *
     * @return array<int, string>
     */
    protected function findAvailableModels(?string $sourcePath = null): array
    {
        $sourcePath ??= app_path();
        $modelPath = is_dir($sourcePath . '/Models') ? $sourcePath . '/Models' : $sourcePath;

        if (! is_dir($modelPath)) {
            return [];
        }

        return (new Collection(Finder::create()->files()->depth(0)->in($modelPath)))
            ->map(fn ($file) => $file->getBasename('.php'))
            ->sort()
            ->values()
            ->all();
    }
}
