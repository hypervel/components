<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Support\Modules\ModuleRegistry;
use RuntimeException;
use SplFileInfo;

use function array_key_exists;
use function class_exists;
use function dirname;
use function interface_exists;
use function realpath;
use function str_replace;
use function strlen;
use function substr;
use function trait_exists;

/** @internal */
final readonly class ClassDiscovery
{
    public function __construct(private ApplicationContract $app)
    {
    }

    /**
     * @param iterable<SplFileInfo> $files
     * @return iterable<class-string>
     */
    public function classes(iterable $files, ModuleRegistry $modules): iterable
    {
        foreach ($files as $file) {
            $path = $file->getRealPath();
            if ($path === false) {
                throw new RuntimeException("Cannot resolve the discovery path [{$file->getPathname()}].");
            }

            $class = $modules->classFromFile($path);
            if ($class === null) {
                $roots ??= $this->namespaceRoots();
                $directory = dirname($path);
                while ($directory !== DIRECTORY_SEPARATOR) {
                    if (array_key_exists($directory, $roots)) {
                        $namespace = $roots[$directory] ??= $this->app->getNamespace();
                        $class = $namespace . str_replace('/', '\\', substr($path, strlen($directory) + 1, -4));
                        break;
                    }
                    $directory = dirname($directory);
                }
            }

            if ($class === null) {
                throw new RuntimeException("No PSR-4 mapping for [{$path}].");
            }

            if (class_exists($class)) {
                yield $class;
            } elseif (! interface_exists($class, false) && ! trait_exists($class, false)) {
                throw new RuntimeException("Expected [{$class}] in [{$path}]. Check the namespace and class name.");
            }
        }
    }

    /** @return array<string, null|string> */
    private function namespaceRoots(): array
    {
        $roots = [];
        foreach (Composer::getLoader()->getPrefixesPsr4() as $namespace => $directories) {
            foreach ($directories as $directory) {
                $path = realpath($directory);
                if ($path !== false) {
                    $roots[$path] ??= $namespace;
                }
            }
        }

        // A disposable application can live outside the Composer installation.
        if (($path = realpath($this->app->path())) !== false) {
            $roots[$path] = null;
        }

        return $roots;
    }
}
