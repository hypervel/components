<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Support;

use Generator;
use Hypervel\PHPStan\Concerns\HasContainer;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\View\Factory as ViewFactory;
use Hypervel\View\ViewFinderInterface;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\File\FileHelper;
use RecursiveIteratorIterator;
use RegexIterator;
use SplFileInfo;

use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function is_dir;
use function iterator_to_array;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

use const DIRECTORY_SEPARATOR;

#[AutowiredService]
class ViewFileHelper
{
    use HasContainer;

    /**
     * The directories scanned for view usages.
     *
     * @var list<string>
     */
    private array $viewDirectories;

    /**
     * The directories whose views can be reported as unused, with their optional view namespace.
     *
     * @var list<array{directory: string, namespace: null|string}>
     */
    private array $namedViewDirectories;

    /**
     * Create a new view file helper instance.
     *
     * Configured directories replace the booted finder's paths and namespace hints for
     * the unused-view rule; the missing-translation rule always scans the finder's paths
     * and local module view directories. Upstream also names the views in namespace hint
     * directories as though they were root views. Package view namespaces stay scan-only
     * here, while local module views are named with their module namespace (<module>::<view>).
     *
     * @param list<non-empty-string> $viewDirectories
     */
    public function __construct(
        #[AutowiredParameter]
        array $viewDirectories,
        private FileHelper $fileHelper,
        private RuntimeInputs $runtimeInputs,
    ) {
        $hintDirectories = [];
        $namedDirectories = [];

        if ($viewDirectories === []) {
            $finder = $this->finder();

            foreach ($finder->getPaths() as $path) {
                $namedDirectories[] = [
                    'directory' => $this->fileHelper->absolutizePath($path),
                    'namespace' => null,
                ];
            }

            foreach ($this->localModuleViewDirectories() as $namespace => $path) {
                $namedDirectories[] = [
                    'directory' => $path,
                    'namespace' => $namespace,
                ];
            }

            $hintDirectories = array_merge(...array_values($finder->getHints()));
        } else {
            foreach ($viewDirectories as $path) {
                $namedDirectories[] = [
                    'directory' => $this->fileHelper->absolutizePath($path),
                    'namespace' => null,
                ];
            }
        }

        // View names are derived from these directories, so a relative directory is
        // resolved once to match the paths of the files found beneath it.
        $this->namedViewDirectories = $namedDirectories;
        $this->viewDirectories = array_values(array_unique([
            ...array_map(static fn (array $entry): string => $entry['directory'], $namedDirectories),
            ...array_map($this->fileHelper->absolutizePath(...), $hintDirectories),
        ]));
    }

    /**
     * Track the root view directories.
     *
     * The result cache runs the rule again when a view file in the root view directories changes.
     *
     * @param DependencyTracker&Scope $scope
     */
    public function trackRootViewDirectories(Scope $scope): void
    {
        $this->runtimeInputs->track($scope);
        $this->runtimeInputs->trackLinkedDirectories($scope, $this->rootViewDirectories(), '*.blade.php');
    }

    /**
     * Track every view directory.
     *
     * The result cache runs the rule again when a view file in any of the view directories changes.
     *
     * @param DependencyTracker&Scope $scope
     */
    public function trackAllViewDirectories(Scope $scope): void
    {
        $this->runtimeInputs->track($scope);
        $this->runtimeInputs->trackLinkedDirectories($scope, $this->viewDirectories, '*.blade.php');
    }

    /**
     * Get the view files in the root view directories.
     *
     * @return Generator<int, string, void, void>
     */
    public function getRootViewFilePaths(): Generator
    {
        foreach ($this->rootViewDirectories() as $path) {
            foreach ($this->getViews($path) as $view) {
                yield $view->getPathname();
            }
        }
    }

    /**
     * Get the view files in every view directory.
     *
     * @return Generator<int, string, void, void>
     */
    public function getAllViewFilePaths(): Generator
    {
        foreach ($this->viewDirectories as $viewDirectory) {
            foreach ($this->getViews($viewDirectory) as $view) {
                yield $view->getPathname();
            }
        }
    }

    /**
     * Get the names of the views that can be reported as unused.
     *
     * @return Generator<int, string, void, void>
     */
    public function getAllViewNames(): Generator
    {
        foreach ($this->namedViewDirectories as ['directory' => $viewDirectory, 'namespace' => $namespace]) {
            $prefix = rtrim($viewDirectory, '/') . DIRECTORY_SEPARATOR;

            foreach ($this->getViews($viewDirectory) as $view) {
                $relativePath = substr($view->getPathname(), strlen($prefix));

                // Vendor overrides and error pages are rendered through their view namespaces.
                // Upstream matches these directory names anywhere in the absolute path.
                if ($namespace === null
                    && (str_starts_with($relativePath, 'vendor' . DIRECTORY_SEPARATOR) || str_starts_with($relativePath, 'errors' . DIRECTORY_SEPARATOR))) {
                    continue;
                }

                $name = str_replace([DIRECTORY_SEPARATOR, '.blade.php'], ['.', ''], $relativePath);

                yield $namespace === null ? $name : "{$namespace}::{$name}";
            }
        }
    }

    /**
     * Get the application and local module view directories scanned as root view directories.
     *
     * @return list<string>
     */
    protected function rootViewDirectories(): array
    {
        return array_values(array_unique([
            ...array_map($this->fileHelper->absolutizePath(...), $this->finder()->getPaths()),
            ...array_values($this->localModuleViewDirectories()),
        ]));
    }

    /**
     * Get existing view directories of installed local modules, keyed by module name.
     *
     * @return array<string, string>
     */
    protected function localModuleViewDirectories(): array
    {
        $hints = $this->finder()->getHints();
        $directories = [];

        foreach ($this->getContainer()->make(ModuleRegistry::class)->all() as $module) {
            if ($module->local && isset($hints[$module->name]) && is_dir($viewsPath = $module->path('resources/views'))) {
                $directories[$module->name] = $this->fileHelper->absolutizePath($viewsPath);
            }
        }

        return $directories;
    }

    /**
     * Get the Blade view files beneath the given directory.
     *
     * @return SplFileInfo[]
     */
    protected function getViews(string $path): array
    {
        $absolutePath = $this->fileHelper->absolutizePath($path);

        if (! is_dir($absolutePath)) {
            return [];
        }

        // The view finder finds views through symlinked directories too.
        return iterator_to_array(
            new RegexIterator(
                new RecursiveIteratorIterator(RecursiveDirectoryIterator::followingLinks($absolutePath)),
                '/\.blade\.php$/i',
            ),
        );
    }

    /**
     * Get the booted application's view finder.
     */
    protected function finder(): ViewFinderInterface
    {
        /** @var ViewFactory $factory The canonical view binding is the standard factory. */
        $factory = $this->resolve('view');

        return $factory->getFinder();
    }
}
