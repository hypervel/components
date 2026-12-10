<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Support\Collection;
use Hypervel\View\Engines\CompilerEngine;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

use function dirname;
use function realpath;
use function rtrim;
use function str_starts_with;

#[AsCommand(name: 'view:cache')]
class ViewCacheCommand extends Command
{
    protected ?string $signature = 'view:cache';

    protected string $description = "Compile all of the application's Blade templates";

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $this->callSilent('view:clear');

        $this->paths()->each(function ($path) {
            $prefix = $this->output->isVeryVerbose() ? '<fg=yellow;options=bold>DIR</> ' : '';

            $this->components->task($prefix . $path, null, OutputInterface::VERBOSITY_VERBOSE);

            $this->compileViews($this->bladeFilesIn([$path]));
        });

        $this->newLine();

        $this->components->info('Blade templates cached successfully.');
    }

    /**
     * Compile the given view files.
     *
     * @param Collection<array-key, SplFileInfo> $views
     */
    protected function compileViews(Collection $views): void
    {
        /** @var CompilerEngine $engine */
        $engine = $this->hypervel->make('view')->getEngineResolver()->resolve('blade');

        $compiler = $engine->getCompiler();

        $views->map(function (SplFileInfo $file) use ($compiler) {
            $this->components->task('    ' . $file->getRelativePathname(), null, OutputInterface::VERBOSITY_VERY_VERBOSE);

            $compiler->compile($file->getRealPath());
        });

        if ($this->output->isVeryVerbose()) {
            $this->newLine();
        }
    }

    /**
     * Get the Blade files in the given path.
     *
     * @param array<int, string> $paths
     * @return Collection<string, SplFileInfo>
     */
    protected function bladeFilesIn(array $paths): Collection
    {
        $extensions = (new Collection($this->hypervel->make('view')->getExtensions()))
            ->filter(fn ($value) => $value === 'blade')
            ->keys()
            ->map(fn ($extension) => "*.{$extension}")
            ->all();

        return new Collection(
            Finder::create()
                ->in($paths)
                ->exclude('vendor')
                ->name($extensions)
                ->files()
        );
    }

    /**
     * Get all of the possible view paths.
     *
     * @return Collection<int, string>
     */
    protected function paths(): Collection
    {
        $finder = $this->hypervel->make('view')->getFinder();

        $paths = (new Collection($finder->getPaths()))->merge(
            (new Collection($finder->getHints()))->flatten()
        )->map(function (string $path): string {
            $path = realpath($path) ?: $path;

            return dirname($path) === $path ? $path : rtrim($path, DIRECTORY_SEPARATOR);
        })->unique();

        return $paths->reject(function (string $path) use ($paths): bool {
            // Trimming before appending preserves one boundary separator for filesystem roots.
            $boundary = rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

            return $paths->contains(
                fn (string $existing): bool => $existing !== $path
                    && str_starts_with(
                        $boundary,
                        rtrim($existing, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
                    )
            );
        })->values();
    }
}
