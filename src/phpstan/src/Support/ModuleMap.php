<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Support;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\PHPStan\Concerns\HasContainer;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\File\FileHelper;
use RuntimeException;

use function realpath;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;

/**
 * Resolves module ownership and test-file boundaries for analyzed files and classes.
 *
 * Uses all installed modules (enabled or disabled) because static analysis checks
 * every module's source regardless of the environment it runs in.
 *
 * @internal
 */
#[AutowiredService]
class ModuleMap
{
    use HasContainer;

    private ?ModuleRegistry $cachedRegistry = null;

    /** @var array<string, array{module: null|Module, isTest: bool}> */
    private array $files = [];

    private ?string $testsPath = null;

    /**
     * Create a new module map instance.
     */
    public function __construct(
        private FileHelper $fileHelper,
        #[AutowiredParameter]
        private ?string $singleReflectionFile = null,
        #[AutowiredParameter]
        private ?string $singleReflectionInsteadOfFile = null,
    ) {
    }

    /**
     * Determine whether any modules are installed.
     */
    public function hasModules(): bool
    {
        return $this->registry()->all() !== [];
    }

    /**
     * Get the file currently being analyzed in the given scope, resolving traits to their own file.
     */
    public function fileForScope(Scope $scope): string
    {
        return $scope->getTraitReflection()?->getFileName() ?? $scope->getFile();
    }

    /**
     * Get the module that contains the given file path.
     */
    public function forFile(string $file): ?Module
    {
        return $this->fileInfo($file)['module'];
    }

    /**
     * Get the module that owns the given class name.
     */
    public function forClass(string $class): ?Module
    {
        return $this->registry()->forClass($class);
    }

    /**
     * Determine whether the given file lives under a module's or the application's tests directory.
     */
    public function isTestFile(string $file): bool
    {
        return $this->fileInfo($file)['isTest'];
    }

    /**
     * Get the application's root namespace, or null when the application declares none.
     */
    public function applicationNamespace(): ?string
    {
        try {
            return $this->getContainer()->make(Application::class)->getNamespace();
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * Resolve and cache the module and test-file classification for a file path.
     *
     * @return array{module: null|Module, isTest: bool}
     */
    private function fileInfo(string $file): array
    {
        $registry = $this->registry();

        if (isset($this->files[$file])) {
            return $this->files[$file];
        }

        $path = $this->resolvePath($file);
        $module = $registry->forPath($path);

        if ($module !== null) {
            $isTest = str_starts_with($path, $module->path('tests') . DIRECTORY_SEPARATOR);
        } else {
            $this->testsPath ??= $this->resolvePath($this->getContainer()->make(Application::class)->projectPath('tests'));
            $isTest = str_starts_with($path, $this->testsPath . DIRECTORY_SEPARATOR);
        }

        return $this->files[$file] = ['module' => $module, 'isTest' => $isTest];
    }

    /**
     * Get the booted application's module registry, clearing per-file caches when swapped.
     */
    private function registry(): ModuleRegistry
    {
        $registry = $this->getContainer()->make(ModuleRegistry::class);

        if ($registry !== $this->cachedRegistry) {
            $this->cachedRegistry = $registry;
            $this->files = [];
            $this->testsPath = null;
        }

        return $registry;
    }

    /**
     * Resolve editor-mode temporary paths and symlinks to a canonical filesystem path.
     */
    private function resolvePath(string $file): string
    {
        $normalized = $this->fileHelper->normalizePath($file);

        if ($normalized === $this->singleReflectionFile) {
            $normalized = $this->singleReflectionInsteadOfFile ?? $normalized;
        }

        $real = realpath($normalized);

        return $real !== false ? $real : $normalized;
    }
}
