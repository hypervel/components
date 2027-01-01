<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Events\VendorTagPublished;
use Hypervel\Support\Arr;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Support\Str;
use InvalidArgumentException;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter as LocalAdapter;
use League\Flysystem\MountManager;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use League\Flysystem\Visibility;
use RuntimeException;
use Symfony\Component\Finder\SplFileInfo;

use function array_filter;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function basename;
use function count;
use function dirname;
use function explode;
use function Hypervel\Prompts\search;
use function implode;
use function is_string;
use function preg_filter;
use function preg_match;
use function preg_replace;
use function realpath;
use function sort;
use function sprintf;
use function str_contains;
use function strip_tags;
use function strlen;
use function strtolower;
use function substr;
use function trim;

class VendorPublishCommand extends Command
{
    /**
     * The migration filename pattern.
     */
    protected const string MIGRATION_NAME_PATTERN = '/^\d{4}_\d{2}_\d{2}_\d{6}_(.+)$/';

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

    private CarbonImmutable $publishedAt;

    public function __construct(
        protected readonly Filesystem $files,
        private readonly ProviderRegistrations $registrations,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $this->publishedAt = CarbonImmutable::now();

        [$provider, $tags] = $this->determineWhatShouldBePublished();

        foreach ($tags ?: [null] as $tag) {
            $this->publishTag($provider, $tag);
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
    protected function publishableChoices(): array
    {
        return array_merge(
            ['All providers and tags'],
            preg_filter('/^/', '<fg=gray>Provider:</> ', Arr::sort($this->registrations->publishableProviders())),
            preg_filter('/^/', '<fg=gray>Tag:</> ', Arr::sort($this->registrations->publishableGroups()))
        );
    }

    private function publishTag(?string $provider, ?string $tag): void
    {
        $paths = $this->registrations->pathsToPublish($provider, $tag);

        if ($paths === []) {
            $this->components->info(match (true) {
                $tag !== null => "No publishable resources for tag [{$tag}].",
                $provider !== null => "No publishable resources for provider [{$provider}].",
                default => 'No publishable resources.',
            });

            return;
        }

        $files = [];
        foreach ($paths as $from => $to) {
            if ($this->files->isFile($from)) {
                $files[$from] = true;
            } elseif (! $this->files->isDirectory($from)) {
                $this->fail("Can't locate path: [{$from}]");
            }
        }

        $this->components->info($tag === null ? 'Publishing assets' : "Publishing [{$tag}] assets");

        foreach ($paths as $from => $to) {
            if (isset($files[$from])) {
                $this->publishFile($from, $to);
            } else {
                $this->publishDirectory($from, $to);
            }
        }

        $events = $this->hypervel->make(Dispatcher::class);

        if ($events->hasListeners(VendorTagPublished::class)) {
            $events->dispatch(new VendorTagPublished($tag, $paths));
        }

        $this->newLine();
    }

    /**
     * Publish the file to the given path.
     */
    protected function publishFile(string $from, string $to): void
    {
        $isMigration = $this->isPublishableMigrationPath($from)
            && $this->isMigrationFilename(basename($to));

        if ($isMigration) {
            $directory = dirname($to);
            $published = $this->files->isDirectory($directory)
                ? array_map(
                    static fn (SplFileInfo $file) => $file->getPathname(),
                    $this->files->files($directory),
                )
                : [];

            $to = $this->existingMigrationPath(basename($to), $published) ?? $to;
        }

        $exists = $this->files->exists($to);

        if ((! $this->option('existing') && (! $exists || $this->option('force')))
            || ($this->option('existing') && $exists)) {
            if (! $exists && $isMigration) {
                $to = $this->ensureMigrationNameIsUpToDate($to);
            }

            $this->createParentDirectory(dirname($to));

            if (! $this->files->copy($from, $to)) {
                throw new RuntimeException("Unable to copy [{$from}] to [{$to}].");
            }

            $this->status($from, $to, 'file');
        } else {
            if ($this->option('existing')) {
                $this->components->twoColumnDetail(sprintf(
                    'File [%s] does not exist',
                    Str::replaceStart($this->hypervel->projectPath() . '/', '', $to),
                ), '<fg=yellow;options=bold>SKIPPED</>');
            } else {
                $resolvedTo = realpath($to);

                $this->components->twoColumnDetail(sprintf(
                    'File [%s] already exists',
                    Str::replaceStart($this->hypervel->projectPath() . '/', '', is_string($resolvedTo) ? $resolvedTo : $to),
                ), '<fg=yellow;options=bold>SKIPPED</>');
            }
        }
    }

    /**
     * Publish the directory to the given directory.
     */
    protected function publishDirectory(string $from, string $to): void
    {
        $visibility = PortableVisibilityConverter::fromArray([], Visibility::PUBLIC);

        $this->moveManagedFiles($from, new MountManager([
            'from' => new Flysystem(new LocalAdapter($from)),
            'to' => new Flysystem(new LocalAdapter($to, $visibility)),
        ]));

        $this->status($from, $to, 'directory');
    }

    /**
     * Move all the files in the given MountManager.
     */
    protected function moveManagedFiles(string $from, MountManager $manager): void
    {
        $updatesMigrationDates = $this->isPublishableMigrationPath($from);
        $publishedByDirectory = [];
        $indexedPublishedMigrations = false;

        foreach ($manager->listContents('from://', true)->sortByPath() as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $location = $file->path();
            $path = Str::after($location, 'from://');
            $isMigration = $updatesMigrationDates && $this->isMigrationFilename(basename($path));

            if ($isMigration) {
                if (! $indexedPublishedMigrations) {
                    foreach ($manager->listContents('to://', true) as $published) {
                        if (! $published->isFile()) {
                            continue;
                        }

                        $publishedPath = Str::after($published->path(), 'to://');

                        if ($this->isMigrationFilename(basename($publishedPath))) {
                            $publishedByDirectory[dirname($publishedPath)][] = $publishedPath;
                        }
                    }

                    $indexedPublishedMigrations = true;
                }

                $path = $this->existingMigrationPath(
                    basename($path),
                    $publishedByDirectory[dirname($path)] ?? [],
                ) ?? $path;
            }

            $exists = $manager->fileExists('to://' . $path);

            if (
                (! $this->option('existing') && (! $exists || $this->option('force')))
                || ($this->option('existing') && $exists)
            ) {
                if (! $exists && $isMigration) {
                    $path = $this->ensureMigrationNameIsUpToDate($path);
                }

                $manager->write('to://' . $path, $manager->read($location));

                if ($isMigration && ! $exists) {
                    $publishedByDirectory[dirname($path)][] = $path;
                }
            }
        }
    }

    /**
     * Create the directory to house the published files if needed.
     */
    protected function createParentDirectory(string $directory): void
    {
        $this->files->ensureDirectoryExists($directory);
    }

    /**
     * Ensure the given migration name is up-to-date.
     *
     * Callers must first confirm the source is registered for migration publishing.
     */
    protected function ensureMigrationNameIsUpToDate(string $to): string
    {
        $filename = basename($to);

        if (! $this->isMigrationFilename($filename)) {
            return $to;
        }

        $this->publishedAt = $this->publishedAt->addSecond();

        $updated = preg_replace(
            self::MIGRATION_NAME_PATTERN,
            $this->publishedAt->format('Y_m_d_His') . '_$1',
            $filename,
        );

        return substr($to, 0, strlen($to) - strlen($filename)) . $updated;
    }

    /**
     * Determine if the path is registered for migration publishing.
     */
    protected function isPublishableMigrationPath(string $from): bool
    {
        if (! is_string($source = realpath($from))) {
            return false;
        }

        foreach ($this->registrations->publishableMigrationPaths() as $path) {
            if (is_string($path = realpath($path)) && $source === $path) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the filename is a date-prefixed migration.
     */
    protected function isMigrationFilename(string $filename): bool
    {
        return preg_match(self::MIGRATION_NAME_PATTERN, $filename) === 1;
    }

    /**
     * Find the previously published path for a migration filename.
     *
     * @param list<string> $paths
     */
    protected function existingMigrationPath(string $filename, array $paths): ?string
    {
        if (preg_match(self::MIGRATION_NAME_PATTERN, $filename, $expected) !== 1) {
            return null;
        }

        $matches = array_values(array_unique(array_filter(
            $paths,
            static function (string $path) use ($expected): bool {
                return preg_match(self::MIGRATION_NAME_PATTERN, basename($path), $actual) === 1
                    && $actual[1] === $expected[1];
            },
        )));

        sort($matches, SORT_STRING);

        if (count($matches) > 1) {
            throw new RuntimeException(sprintf(
                'Multiple published migrations match [%s]: [%s]. Remove the duplicate migrations and retry.',
                $expected[1],
                implode('], [', $matches),
            ));
        }

        // Reusing the first published filename avoids creating a migration the application may already have run.
        return $matches[0] ?? null;
    }

    /**
     * Write a status message to the console.
     */
    protected function status(string $from, string $to, string $type): void
    {
        $resolvedFrom = realpath($from);
        $resolvedTo = realpath($to);

        $from = Str::replaceStart($this->hypervel->projectPath() . '/', '', is_string($resolvedFrom) ? $resolvedFrom : $from);
        $to = Str::replaceStart($this->hypervel->projectPath() . '/', '', is_string($resolvedTo) ? $resolvedTo : $to);

        $this->components->task(sprintf(
            'Copying %s [%s] to [%s]',
            $type,
            $from,
            $to,
        ));
    }
}
