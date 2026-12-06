<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Output;

use FilesystemIterator;
use Generator;
use Hypervel\Filesystem\Filesystem;
use Hypervel\SdkGenerator\Definition\PackageLayout;
use Hypervel\SdkGenerator\Exceptions\UnsafeOutputException;
use Hypervel\SdkGenerator\Generation\GeneratedSdk;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\StrictUnifiedDiffOutputBuilder;
use Throwable;

use function array_diff_assoc;
use function array_diff_key;
use function array_intersect_key;
use function array_keys;
use function basename;
use function bin2hex;
use function dirname;
use function file_exists;
use function hash;
use function implode;
use function is_dir;
use function is_link;
use function ksort;
use function random_bytes;
use function sort;
use function strlen;
use function substr;

class OutputManager
{
    /**
     * Use the filesystem boundary for writes and transactional replacement.
     */
    public function __construct(private readonly Filesystem $files)
    {
    }

    /**
     * Create a hidden staging sibling after verifying existing output ownership.
     */
    public function stage(PackageLayout $package, ?string &$previousManifest = null): string
    {
        $previousManifest = $this->validate($package)[Manifest::FILE] ?? null;
        $stage = dirname($package->output) . '/.' . basename($package->output) . '.hypervel-sdk-stage-' . bin2hex(random_bytes(8));
        $this->files->ensureDirectoryExists(dirname($stage));

        if (! $this->files->makeDirectory($stage)) {
            throw new UnsafeOutputException("Cannot create SDK staging directory [{$stage}].");
        }

        return $stage;
    }

    /**
     * Write a complete staged file without permitting an escaping artifact path.
     */
    public function write(string $stage, string $path, string $contents): void
    {
        if (! Manifest::validPath($path)) {
            throw new UnsafeOutputException("Invalid generated path [{$path}].");
        }

        $file = $stage . '/' . $path;
        $this->files->ensureDirectoryExists(dirname($file));

        if ($this->files->put($file, $contents) !== strlen($contents)) {
            throw new UnsafeOutputException("Cannot write complete SDK file [{$file}].");
        }
    }

    /**
     * Verify ownership while allowing definition and source provenance to change.
     *
     * @return array<string, string>
     */
    public function validate(PackageLayout $package): array
    {
        $this->backup($package);

        return $this->ownedFiles($package, $package->output);
    }

    /**
     * Compare staged bytes without treating unselected files as diagnostic deletions.
     *
     * @return array<string, 'changed'|'created'|'deleted'>
     */
    public function changes(GeneratedSdk $sdk): array
    {
        $current = $this->validate($sdk->package);
        $next = $sdk->manifest->files;

        if ($sdk->only === null) {
            $next[Manifest::FILE] = hash('xxh128', $sdk->manifest->json());
        } else {
            $current = array_intersect_key($current, $next);
        }

        $changes = [];

        foreach ($next as $path => $hash) {
            if (! isset($current[$path])) {
                $changes[$path] = 'created';
            } elseif ($current[$path] !== $hash) {
                $changes[$path] = 'changed';
            }
        }

        foreach (array_diff_key($current, $next) as $path => $hash) {
            $changes[$path] = 'deleted';
        }

        ksort($changes, SORT_STRING);

        return $changes;
    }

    /**
     * Yield one unified diff at a time rather than retaining an entire SDK diff.
     *
     * @param array<string, 'changed'|'created'|'deleted'> $changes
     * @return Generator<int, string>
     */
    public function diff(GeneratedSdk $sdk, array $changes): Generator
    {
        $relative = Manifest::relative($sdk->package, $sdk->package->output);

        foreach ($changes as $path => $change) {
            $differ = new Differ(new StrictUnifiedDiffOutputBuilder([
                'fromFile' => $change === 'created' ? '/dev/null' : 'a/' . $relative . '/' . $path,
                'toFile' => $change === 'deleted' ? '/dev/null' : 'b/' . $relative . '/' . $path,
            ]));

            yield $differ->diff(
                $change === 'created' ? '' : $this->files->get($sdk->package->output . '/' . $path),
                $change === 'deleted' ? '' : $this->files->get($sdk->stage . '/' . $path),
            );
        }
    }

    /**
     * Replace one owned tree and restore its predecessor on an installation failure.
     *
     * @param array<string, 'changed'|'created'|'deleted'> $changes
     */
    public function install(GeneratedSdk $sdk, array $changes): bool
    {
        if ($sdk->only !== null) {
            throw new UnsafeOutputException('Partial --only output cannot be installed. Generate without --only to replace the SDK.');
        }

        if ($changes === []) {
            $this->discard($sdk->stage);

            return false;
        }

        // The parent survives both renames and lets competing installers coordinate without a lockfile.
        $directory = fopen(dirname($sdk->package->output), 'r');

        if ($directory === false) {
            throw new UnsafeOutputException("Cannot open the SDK output parent for [{$sdk->package->output}].");
        }

        try {
            if (! flock($directory, LOCK_EX | LOCK_NB)) {
                throw new UnsafeOutputException("Another installation holds the SDK output parent for [{$sdk->package->output}].");
            }

            $this->replace($sdk);
        } finally {
            fclose($directory);
        }

        return true;
    }

    /**
     * Replace the output while holding its parent directory lock.
     */
    private function replace(GeneratedSdk $sdk): void
    {
        $package = $sdk->package;
        $backup = $this->backup($package);
        $saved = false;
        $installed = false;

        try {
            if (is_dir($package->output)) {
                if (! $this->files->move($package->output, $backup)) {
                    throw new UnsafeOutputException("Cannot back up SDK output [{$package->output}].");
                }

                $saved = true;
            }

            $previous = $saved ? $this->ownedFiles($package, $backup) : [];

            if (($previous[Manifest::FILE] ?? null) !== $sdk->previousManifest) {
                throw new UnsafeOutputException("SDK output [{$package->output}] changed during generation. Generate again to use its current contents.");
            }

            if (! $this->files->move($sdk->stage, $package->output)) {
                throw new UnsafeOutputException("Cannot install SDK staging directory [{$sdk->stage}].");
            }

            $installed = true;
            $this->ownedFiles($package, $package->output);
        } catch (Throwable $exception) {
            try {
                if ($installed) {
                    $this->discard($package->output);
                }

                if ($saved && (file_exists($package->output) || is_link($package->output) || ! $this->files->move($backup, $package->output))) {
                    throw new UnsafeOutputException("Cannot restore SDK backup [{$backup}] to [{$package->output}].");
                }

                $this->discard($sdk->stage);
            } catch (Throwable $recovery) {
                throw new UnsafeOutputException($exception->getMessage() . ' Recovery failed: ' . $recovery->getMessage(), previous: $exception);
            }

            throw $exception;
        }

        if ($saved) {
            try {
                $this->discard($backup);
            } catch (Throwable $exception) {
                throw new UnsafeOutputException("SDK output [{$package->output}] was installed, but backup cleanup failed: {$exception->getMessage()}", previous: $exception);
            }
        }
    }

    /**
     * Remove a temporary tree without following symlinks.
     */
    public function discard(string $directory): void
    {
        if (! file_exists($directory) && ! is_link($directory)) {
            return;
        }

        if (! $this->files->deleteDirectory($directory)) {
            throw new UnsafeOutputException("Cannot remove SDK directory [{$directory}].");
        }
    }

    /**
     * Match every existing file to its manifest before reading it for diffs or replacement.
     *
     * @return array<string, string>
     */
    private function ownedFiles(PackageLayout $package, string $directory): array
    {
        if (! file_exists($directory) && ! is_link($directory)) {
            return [];
        }

        $actual = $this->scan($directory);

        if ($actual === [] && ! (new FilesystemIterator($directory))->valid()) {
            return [];
        }

        if (! isset($actual[Manifest::FILE])) {
            throw new UnsafeOutputException("Non-empty SDK output [{$directory}] has no generator manifest. Move handwritten files to src or explicitly remove the generated tree.");
        }

        $owned = Manifest::ownedFiles($this->files->get($directory . '/' . Manifest::FILE), $package);
        $generated = $actual;
        unset($generated[Manifest::FILE]);

        if ($generated !== $owned) {
            $paths = array_keys(array_diff_assoc($generated, $owned) + array_diff_assoc($owned, $generated));
            sort($paths, SORT_STRING);

            throw new UnsafeOutputException("Modified, missing or untracked SDK files in [{$directory}]: " . implode(', ', $paths) . '. Move intended changes to src or explicitly remove the generated tree.');
        }

        return $actual;
    }

    /**
     * Hash regular files, including hidden files, while rejecting every linked entry.
     *
     * @return array<string, string>
     */
    private function scan(string $directory): array
    {
        if (is_link($directory) || ! is_dir($directory)) {
            throw new UnsafeOutputException("SDK output [{$directory}] must be a directory, not a symlink or file.");
        }

        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        $hashes = [];

        foreach ($entries as $entry) {
            if ($entry->isLink() || (! $entry->isFile() && ! $entry->isDir())) {
                throw new UnsafeOutputException("SDK tree contains a symlink or non-regular entry [{$entry->getPathname()}].");
            }

            if ($entry->isFile()) {
                $hash = hash_file('xxh128', $entry->getPathname());

                if ($hash === false) {
                    throw new UnsafeOutputException("Cannot hash SDK file [{$entry->getPathname()}].");
                }

                $hashes[substr($entry->getPathname(), strlen($directory) + 1)] = $hash;
            }
        }

        ksort($hashes, SORT_STRING);

        return $hashes;
    }

    /**
     * Return the stable recovery path only when no earlier transaction occupies it.
     */
    private function backup(PackageLayout $package): string
    {
        $backup = dirname($package->output) . '/.' . basename($package->output) . '.hypervel-sdk-backup';

        if (file_exists($backup) || is_link($backup)) {
            throw new UnsafeOutputException("SDK backup [{$backup}] already exists. Restore it to [{$package->output}] or explicitly remove it before generating again.");
        }

        return $backup;
    }
}
