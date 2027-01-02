<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Configuration;

use Closure;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Support\Composer;
use RuntimeException;
use UnexpectedValueException;

use function getcwd;
use function implode;
use function is_file;
use function realpath;
use function str_starts_with;

/** @internal Shared by development commands, tests and static analysis. */
final readonly class ApplicationEntry
{
    /** @param list<string> $checkedPaths */
    private function __construct(
        public string $root,
        public string $path,
        public bool $package,
        public array $checkedPaths,
    ) {
    }

    public static function discover(bool $fromComposerBinary = false, ?string $basePath = null): self
    {
        $working = $basePath ?? getcwd();
        if ($working === false) {
            throw new RuntimeException('Cannot determine the working directory.');
        }

        $roots = [$working];
        $root = realpath(Composer::rootPackage()['install_path']);
        if ($basePath === null && $root !== false && $root !== $working) {
            if (str_starts_with($working, $root . '/')) {
                $roots[] = $root;
            } elseif ($fromComposerBinary) {
                // Child commands can start in a disposable runtime outside the package.
                $roots = [$root];
            }
        }

        $checked = [];
        foreach ($roots as $directory) {
            foreach (['bootstrap/app.php', 'tests/app.php'] as $file) {
                $path = $directory . '/' . $file;
                $checked[] = $path;
                if (is_file($path)) {
                    return new self($directory, $path, $file === 'tests/app.php', $checked);
                }
            }
        }

        throw new RuntimeException('No bootstrap/app.php or tests/app.php found. Checked ' . implode(', ', $checked) . '.');
    }

    public function create(?string $runtimePath = null, bool $refreshPackages = false): Application
    {
        $entry = (new Filesystem)->getRequire($this->path);

        if ($this->package && ! $entry instanceof Closure) {
            throw new UnexpectedValueException("The package bootstrap file [{$this->path}] must return a closure accepting the runtime path.");
        }

        $app = $this->package ? $entry($runtimePath) : $entry;
        if (! $app instanceof Application) {
            $source = $this->package ? 'package bootstrap closure in' : 'application bootstrap file';
            throw new UnexpectedValueException("The {$source} [{$this->path}] must return the Hypervel application.");
        }

        if ($this->package) {
            $app->usePackageRoot($this->root, $refreshPackages);
        }

        return $app;
    }
}
