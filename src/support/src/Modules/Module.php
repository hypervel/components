<?php

declare(strict_types=1);

namespace Hypervel\Support\Modules;

use function array_key_first;
use function ltrim;
use function realpath;
use function rtrim;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function uksort;

class Module
{
    /**
     * The Composer package type that marks a package as a module.
     */
    public const string PACKAGE_TYPE = 'hypervel-module';

    /**
     * The module's root namespace, with a trailing backslash.
     */
    protected readonly string $namespace;

    /**
     * The directory of the module's root namespace.
     */
    protected readonly string $sourcePath;

    /**
     * The module's PSR-4 directories mapped to their namespace prefixes, deepest directory first.
     *
     * @var array<string, string>
     */
    protected readonly array $directories;

    /**
     * Create a new module instance.
     *
     * @param string $path the real path of the module's root directory
     * @param array<string, list<string>> $namespaces the PSR-4 prefixes mapped to directories relative to the root
     * @param list<string> $requires the names of the modules this module requires
     * @param list<string> $devRequires the names of the modules this module's tests require
     * @param list<class-string> $providers
     */
    public function __construct(
        public readonly string $name,
        public readonly string $package,
        public readonly ?string $version,
        protected readonly string $path,
        array $namespaces,
        public readonly array $requires = [],
        public readonly array $devRequires = [],
        public readonly array $providers = [],
        public readonly bool $local = true,
    ) {
        $namespace = array_key_first($namespaces);
        $directories = [];

        foreach ($namespaces as $prefix => $paths) {
            if (strlen($prefix) < strlen($namespace)) {
                $namespace = $prefix;
            }

            foreach ($paths as $directory) {
                $directories[$this->directory($directory) . '/'] ??= $prefix;
            }
        }

        uksort($directories, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $this->namespace = $namespace;
        $this->sourcePath = $this->directory($namespaces[$namespace][0]);
        $this->directories = $directories;
    }

    /**
     * Get the path to the module's root directory, or to a path inside it.
     */
    public function path(string $path = ''): string
    {
        return $path === '' ? $this->path : $this->path . '/' . ltrim($path, '/');
    }

    /**
     * Get the module's root namespace.
     */
    public function namespace(): string
    {
        return $this->namespace;
    }

    /**
     * Get the path to the directory of the module's root namespace, or to a path inside it.
     */
    public function sourcePath(string $path = ''): string
    {
        return $path === '' ? $this->sourcePath : $this->sourcePath . '/' . ltrim($path, '/');
    }

    /**
     * Get the class name that the module's autoloading gives the file at the given real path.
     *
     * @return null|class-string
     */
    public function classFromFile(string $file): ?string
    {
        if (! str_ends_with($file, '.php')) {
            return null;
        }

        foreach ($this->directories as $directory => $prefix) {
            if (str_starts_with($file, $directory)) {
                return $prefix . str_replace('/', '\\', substr($file, strlen($directory), -4));
            }
        }

        return null;
    }

    /**
     * Get the absolute path of a PSR-4 directory declared relative to the module root.
     */
    protected function directory(string $directory): string
    {
        $directory = $this->path . '/' . $directory;

        // Composer accepts forms such as "./src", which never match the real paths of the files inside.
        return realpath($directory) ?: rtrim($directory, '/');
    }
}
