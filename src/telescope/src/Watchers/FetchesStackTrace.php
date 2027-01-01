<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Di\Bootstrap\GenerateProxies;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Redactor;
use Hypervel\Support\Str;

use function array_merge;
use function debug_backtrace;

trait FetchesStackTrace
{
    private readonly string $vendorPath;

    /** @param array<string, mixed> $options */
    public function __construct(Redactor $redactor, PackageManifest $packages, array $options = [])
    {
        parent::__construct($redactor, $options);

        $this->vendorPath = $packages->resolvedVendorPath() . DIRECTORY_SEPARATOR;
    }

    /**
     * Find the first frame in the stack trace outside of Telescope/Hypervel.
     *
     * @param array<int, int> $forgetLines
     * @return null|array{file: string, line: int, ...}
     */
    protected function getCallerFromStackTrace(array $forgetLines = []): ?array
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);

        foreach ($forgetLines as $index) {
            unset($trace[$index]);
        }

        $paths = $this->ignoredPaths();
        $sources = GenerateProxies::proxySources();

        foreach ($trace as $frame) {
            // A generated AOP proxy runs its source file's code, so the source decides whether the frame is ignored.
            if (isset($frame['file']) && ! Str::contains($sources[$frame['file']] ?? $frame['file'], $paths)) {
                // @phpstan-ignore return.type (a frame with a file has a line)
                return $frame;
            }
        }

        return null;
    }

    /**
     * Get the file paths that should not be used by backtraces.
     *
     * @return array<int, string>
     */
    protected function ignoredPaths(): array
    {
        return array_merge(
            [$this->vendorPath . $this->ignoredVendorPath()],
            $this->options['ignore_paths'] ?? []
        );
    }

    /**
     * Choose the frame outside of either Telescope / Hypervel or all packages.
     */
    protected function ignoredVendorPath(): ?string
    {
        return ($this->options['ignore_packages'] ?? true) ? null : 'hypervel';
    }
}
