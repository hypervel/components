<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Arr;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Support\Str;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

use function array_filter;
use function array_merge;
use function array_values;
use function basename;
use function count;
use function dirname;
use function explode;
use function Hypervel\Prompts\search;
use function implode;
use function in_array;
use function preg_filter;
use function preg_match;
use function realpath;
use function rtrim;
use function sort;
use function sprintf;
use function str_contains;
use function strip_tags;
use function strlen;
use function strtolower;
use function substr;
use function trim;

final class VendorPublishCommand extends Command
{
    /**
     * The migration filename pattern.
     */
    private const string MIGRATION_NAME_PATTERN = '/^\d{4}_\d{2}_\d{2}_\d{6}_(.+)$/';

    /**
     * The console command signature.
     */
    protected ?string $signature = 'vendor:publish
                    {--existing : Publish and overwrite only the files that have already been published}
                    {--force : Overwrite any existing files}
                    {--all : Publish assets for all service providers without prompt}
                    {--provider= : The service provider that has assets you want to publish}
                    {--tag=* : One or many tags that have assets you want to publish}';

    /**
     * The console command description.
     */
    protected string $description = 'Publish any publishable assets from vendor packages';

    public function __construct(
        private readonly Filesystem $files,
        private readonly ProviderRegistrations $registrations,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        [$provider, $tags] = $this->determineWhatShouldBePublished();
        $existing = $this->option('existing');
        $publisher = new FilePublisher($this->files, $this->option('force'), $existing);
        $publishedAt = CarbonImmutable::now();
        $migrations = [];

        foreach ($tags ?: [null] as $tag) {
            foreach ($this->filesToPublish($provider, $tag) as [$from, $to, $updateDates]) {
                $directory = dirname($to);
                $suffix = ($updateDates || isset($migrations[$directory])) && preg_match(self::MIGRATION_NAME_PATTERN, basename($to), $match)
                    ? $match[1]
                    : null;
                if ($updateDates && $suffix !== null) {
                    $migrations[$directory] ??= $this->publishedMigrations($directory);
                    $matches = $migrations[$directory][$suffix] ?? [];

                    if (count($matches) > 1) {
                        throw new RuntimeException(sprintf(
                            'Multiple published migrations match [%s]: [%s]. Remove the duplicate migrations and retry.',
                            $suffix,
                            implode('], [', $matches),
                        ));
                    }

                    if ($matches !== []) {
                        $to = $matches[0];
                    } elseif (! $existing) {
                        $publishedAt = $publishedAt->addSecond();
                        $to = $directory . '/' . $publishedAt->format('Y_m_d_His') . '_' . $suffix;
                    }
                }

                if ($publisher->publish($from, $to)) {
                    if ($suffix !== null && ! in_array($to, $migrations[$directory][$suffix] ?? [], true)) {
                        $migrations[$directory][$suffix][] = $to;
                    }

                    $this->components->task("Copying file [{$this->displayPath($from)}] to [{$this->displayPath($to)}]");
                } else {
                    $reason = $existing ? 'does not exist' : 'already exists';
                    $this->components->twoColumnDetail("File [{$this->displayPath($to)}] {$reason}", '<fg=yellow;options=bold>SKIPPED</>');
                }
            }
        }
    }

    /** @return array{?string, list<string>} */
    private function determineWhatShouldBePublished(): array
    {
        if ($this->option('all')) {
            return [null, []];
        }

        $provider = $this->option('provider');
        if ($this->input->hasParameterOption('--provider', true) && trim($provider ?? '') === '') {
            throw new InvalidArgumentException('The --provider option requires a value.');
        }

        $tags = [];
        foreach ((array) $this->option('tag') as $tag) {
            if ($tag === null || trim($tag) === '') {
                throw new InvalidArgumentException('The --tag option requires a value.');
            }

            $tags[] = $tag;
        }

        if ($tags === [] && $this->input->hasParameterOption('--tag', true)) {
            throw new InvalidArgumentException('The --tag option requires a value.');
        }

        return $provider === null && $tags === [] ? $this->promptForProviderOrTag() : [$provider, $tags];
    }

    /** @return array{?string, list<string>} */
    private function promptForProviderOrTag(): array
    {
        $choices = $this->publishableChoices();

        $choice = search(
            label: "Which provider or tag's files would you like to publish?",
            options: fn ($search) => array_values(array_filter(
                $choices,
                fn ($choice) => str_contains(strtolower($choice), strtolower($search))
            )),
            placeholder: 'Search...',
            scroll: 15,
        );

        if ($choice === $choices[0]) {
            return [null, []];
        }

        [$type, $value] = explode(': ', strip_tags($choice), 2);

        return $type === 'Provider' ? [$value, []] : [null, [$value]];
    }

    /**
     * Get the choices available via the prompt.
     *
     * @return array<int, string>
     */
    private function publishableChoices(): array
    {
        return array_merge(
            ['All providers and tags'],
            preg_filter('/^/', '<fg=gray>Provider:</> ', Arr::sort($this->registrations->publishableProviders())),
            preg_filter('/^/', '<fg=gray>Tag:</> ', Arr::sort($this->registrations->publishableGroups()))
        );
    }

    /** @return list<array{string, string, bool}> */
    private function filesToPublish(?string $provider, ?string $tag): array
    {
        $paths = $this->registrations->pathsToPublish($provider, $tag);

        if ($paths === []) {
            $this->components->info(match (true) {
                $tag !== null => "No publishable resources for tag [{$tag}].",
                $provider !== null => "No publishable resources for provider [{$provider}].",
                default => 'No publishable resources.',
            });

            return [];
        }

        $files = [];
        $emptyDirectories = [];
        foreach ($paths as $from => $to) {
            $updateDates = $this->registrations->updatesMigrationDates($from);
            if ($this->files->isFile($from)) {
                $files[] = [$from, $to, $updateDates];
                continue;
            }

            if (! $this->files->isDirectory($from)) {
                $this->fail("Can't locate path: [{$from}]");
            }

            $from = rtrim($from, '/') . '/';
            $to = rtrim($to, '/') . '/';
            $relativePaths = [];
            $entries = new RecursiveDirectoryIterator($from, RecursiveDirectoryIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::SELF_FIRST) as $entry) {
                if ($entry->isLink()) {
                    $this->fail("Cannot publish symbolic link [{$entry->getPathname()}].");
                }

                if ($entry->isFile()) {
                    $relativePaths[] = substr($entry->getPathname(), strlen($from));
                }
            }

            if ($relativePaths === []) {
                $emptyDirectories[] = $to;
                continue;
            }

            sort($relativePaths, SORT_STRING);
            foreach ($relativePaths as $path) {
                $files[] = [$from . $path, $to . $path, $updateDates];
            }
        }

        $this->components->info($tag === null ? 'Publishing assets' : "Publishing [{$tag}] assets");

        foreach ($emptyDirectories as $directory) {
            $this->components->twoColumnDetail("No files to publish to [{$this->displayPath($directory)}]", '<fg=yellow;options=bold>SKIPPED</>');
        }

        return $files;
    }

    /** @return array<string, list<string>> */
    private function publishedMigrations(string $directory): array
    {
        $migrations = [];
        if ($this->files->isDirectory($directory)) {
            foreach ($this->files->files($directory) as $file) {
                if (preg_match(self::MIGRATION_NAME_PATTERN, $file->getFilename(), $match)) {
                    $migrations[$match[1]][] = $file->getPathname();
                }
            }
        }

        return $migrations;
    }

    private function displayPath(string $path): string
    {
        return Str::replaceStart($this->hypervel->projectPath() . '/', '', realpath($path) ?: $path);
    }
}
