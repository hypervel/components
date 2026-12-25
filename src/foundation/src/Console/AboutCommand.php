<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Closure;
use Hypervel\Console\Command;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Composer;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

use function array_filter;
use function array_search;
use function class_exists;
use function glob;
use function Hypervel\Filesystem\glob_quote;
use function in_array;
use function is_array;
use function is_callable;
use function is_link;
use function is_string;
use function phpversion;
use function swoole_version;

class AboutCommand extends Command
{
    /**
     * The console command signature.
     */
    protected ?string $signature = 'about {--only= : The section to display}
                {--json : Output the information as JSON}';

    /**
     * The console command description.
     */
    protected string $description = 'Display basic information about your application';

    /**
     * The data to display.
     *
     * @var array<array-key, list<array{array-key, mixed}|callable|string>>
     */
    protected static array $data = [];

    /**
     * The registered callables that add custom data to the command output.
     *
     * @var list<Closure>
     */
    protected static array $customDataResolvers = [];

    /**
     * Create a new command instance.
     */
    public function __construct(
        protected Composer $composer,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->gatherApplicationInformation();

        (new Collection(static::$data))
            ->map(
                fn ($items) => (new Collection($items))
                    ->map(function ($value) {
                        if (is_array($value)) {
                            return [$value];
                        }

                        if (is_string($value)) {
                            $value = $this->hypervel->make($value);
                        }

                        return (new Collection($this->hypervel->call($value)))
                            ->map(fn ($value, $key) => [$key, $value])
                            ->values()
                            ->all();
                    })->flatten(1)
            )
            ->sortBy(function ($data, $key) {
                $index = array_search($key, ['Environment', 'Cache', 'Drivers']);

                return $index === false ? 99 : $index;
            })
            ->filter(function ($data, $key) {
                return $this->option('only') ? in_array($this->toSearchKeyword((string) $key), $this->sections()) : true;
            })
            ->pipe(fn ($data) => $this->display($data));

        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * Display the application information.
     *
     * @param Collection<array-key, Collection<int, mixed>> $data
     */
    protected function display(Collection $data): void
    {
        $this->option('json') ? $this->displayJson($data) : $this->displayDetail($data);
    }

    /**
     * Display the application information as a detail view.
     *
     * @param Collection<array-key, Collection<int, mixed>> $data
     */
    protected function displayDetail(Collection $data): void
    {
        $data->each(function ($data, $section) {
            $this->newLine();

            $this->components->twoColumnDetail('  <fg=green;options=bold>' . $section . '</>');

            $data->pipe(fn ($data) => $section !== 'Environment' ? $data->sort() : $data)->each(function ($detail) {
                [$label, $value] = $detail;

                $this->components->twoColumnDetail($label, value($value, false));
            });
        });
    }

    /**
     * Display the application information as JSON.
     *
     * @param Collection<array-key, Collection<int, mixed>> $data
     */
    protected function displayJson(Collection $data): void
    {
        $formatter = new OutputFormatter;

        $output = $data->mapWithKeys(fn ($data, $section) => [
            (new Stringable($section))->snake()->value() => $data->mapWithKeys(function ($item) use ($formatter) {
                $value = value($item[1], true);

                if (is_string($value) || $value instanceof Stringable) {
                    $value = $formatter->format((string) $value);
                }

                return [$this->toSearchKeyword((string) $item[0]) => $value];
            }),
        ]);

        $this->output->writeln($output->toJson(), OutputInterface::OUTPUT_RAW);
    }

    /**
     * Gather information about the application.
     */
    protected function gatherApplicationInformation(): void
    {
        self::$data = [];

        $formatEnabledStatus = fn ($value) => $value ? '<fg=yellow;options=bold>ENABLED</>' : 'OFF';
        $formatCachedStatus = fn ($value) => $value ? '<fg=green;options=bold>CACHED</>' : '<fg=yellow;options=bold>NOT CACHED</>';
        $formatStorageLinkedStatus = fn ($value) => $value ? '<fg=green;options=bold>LINKED</>' : '<fg=yellow;options=bold>NOT LINKED</>';

        static::addToSection('Environment', fn () => [
            'Application Name' => config()->string('app.name'),
            'Hypervel Version' => $this->hypervel->version(),
            'PHP Version' => phpversion(),
            'Swoole Version' => swoole_version(),
            'Composer Version' => $this->composer->getVersion() ?? '<fg=yellow;options=bold>-</>',
            'Environment' => $this->hypervel->environment(),
            'Debug Mode' => static::format(config()->boolean('app.debug'), console: $formatEnabledStatus),
            'URL' => (new Stringable(config()->nullableString('app.url')))->replace(['http://', 'https://'], ''),
            'Maintenance Mode' => static::format($this->hypervel->isDownForMaintenance(), console: $formatEnabledStatus),
            'Timezone' => config()->string('app.timezone'),
            'Locale' => config()->string('app.locale'),
        ]);

        static::addToSection('Cache', fn () => [
            'Config' => static::format($this->hypervel->configurationIsCached(), console: $formatCachedStatus),
            'Events' => static::format($this->hypervel->eventsAreCached(), console: $formatCachedStatus),
            'Routes' => static::format($this->hypervel->routesAreCached(), console: $formatCachedStatus),
            'AOP Proxies' => static::format($this->hasPhpFiles($this->hypervel->bootstrapPath('cache/aop')), console: $formatCachedStatus),
            'Views' => static::format($this->hasPhpFiles(config()->string('view.compiled')), console: $formatCachedStatus),
        ]);

        static::addToSection('Drivers', fn () => array_filter([
            'Broadcasting' => config()->string('broadcasting.default'),
            'Cache' => function ($json) {
                $cacheStore = config()->string('cache.default');

                if (config()->string('cache.stores.' . $cacheStore . '.driver') === 'failover') {
                    $secondary = config()->collection('cache.stores.' . $cacheStore . '.stores');

                    return value(static::format(
                        value: $cacheStore,
                        console: fn ($value) => '<fg=yellow;options=bold>' . $value . '</> <fg=gray;options=bold>/</> ' . $secondary->implode(', '),
                        json: fn () => $secondary->all(),
                    ), $json);
                }

                return $cacheStore;
            },
            'Database' => config()->string('database.default'),
            'Logs' => function ($json) {
                $logChannel = config()->nullableString('logging.default');

                if ($logChannel !== null && config()->string('logging.channels.' . $logChannel . '.driver') === 'stack') {
                    $secondary = config()->collection('logging.channels.' . $logChannel . '.channels');

                    return value(static::format(
                        value: $logChannel,
                        console: fn ($value) => '<fg=yellow;options=bold>' . $value . '</> <fg=gray;options=bold>/</> ' . $secondary->implode(', '),
                        json: fn () => $secondary->all(),
                    ), $json);
                }

                return $logChannel;
            },
            'Mail' => function ($json) {
                $mailMailer = config()->string('mail.default');

                if (in_array(config()->string('mail.mailers.' . $mailMailer . '.transport'), ['failover', 'roundrobin'], true)) {
                    $secondary = config()->collection('mail.mailers.' . $mailMailer . '.mailers');

                    return value(static::format(
                        value: $mailMailer,
                        console: fn ($value) => '<fg=yellow;options=bold>' . $value . '</> <fg=gray;options=bold>/</> ' . $secondary->implode(', '),
                        json: fn () => $secondary->all(),
                    ), $json);
                }

                return $mailMailer;
            },
            'Queue' => function ($json) {
                $queueConnection = config()->string('queue.default');

                if (config()->string('queue.connections.' . $queueConnection . '.driver') === 'failover') {
                    $secondary = config()->collection('queue.connections.' . $queueConnection . '.connections');

                    return value(static::format(
                        value: $queueConnection,
                        console: fn ($value) => '<fg=yellow;options=bold>' . $value . '</> <fg=gray;options=bold>/</> ' . $secondary->implode(', '),
                        json: fn () => $secondary->all(),
                    ), $json);
                }

                return $queueConnection;
            },
            'Scout' => config()->nullableString('scout.driver', null),
            'Session' => config()->string('session.driver'),
        ]));

        static::addToSection('Storage', fn () => [
            ...$this->determineStoragePathLinkStatus($formatStorageLinkedStatus),
        ]);

        (new Collection(static::$customDataResolvers))->each->__invoke();
    }

    /**
     * Determine storage symbolic link status.
     *
     * @param callable(bool): string $formatStorageLinkedStatus
     * @return array<string, mixed>
     */
    protected function determineStoragePathLinkStatus(callable $formatStorageLinkedStatus): array
    {
        return config()->collection('filesystems.links')
            ->mapWithKeys(function ($target, $link) use ($formatStorageLinkedStatus) {
                $path = Str::replace(public_path(), '', $link);

                return [public_path($path) => static::format(is_link($link), console: $formatStorageLinkedStatus(...))];
            })
            ->all();
    }

    /**
     * Determine whether the given directory has PHP files.
     */
    protected function hasPhpFiles(string $path): bool
    {
        $files = @glob(glob_quote($path) . '/*.php');

        return $files !== false && $files !== [];
    }

    /**
     * Add additional data to the output of the "about" command.
     *
     * The data resolver persists in a static property for the worker lifetime
     * and affects every subsequent about command run.
     *
     * @param array<array-key, mixed>|callable|string $data
     */
    #[BootOnly]
    public static function add(string $section, callable|string|array $data, ?string $value = null): void
    {
        static::$customDataResolvers[] = fn () => static::addToSection($section, $data, $value);
    }

    /**
     * Add additional data to the output of the "about" command.
     *
     * @param array<array-key, mixed>|callable|string $data
     */
    protected static function addToSection(string $section, callable|string|array $data, ?string $value = null): void
    {
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                self::$data[$section][] = [$key, $value];
            }
        } elseif (is_callable($data) || ($value === null && class_exists($data))) {
            self::$data[$section][] = $data;
        } else {
            self::$data[$section][] = [$data, $value];
        }
    }

    /**
     * Get the sections provided to the command.
     *
     * @return array<int, string>
     */
    protected function sections(): array
    {
        return (new Stringable($this->option('only') ?? ''))->explode(',')
            ->filter()
            ->map(fn ($only) => $this->toSearchKeyword($only))
            ->all();
    }

    /**
     * Materialize a function that formats a given value for CLI or JSON output.
     *
     * @param null|(Closure(mixed): mixed) $console
     * @param null|(Closure(mixed): mixed) $json
     * @return Closure(bool): mixed
     */
    public static function format(mixed $value, ?Closure $console = null, ?Closure $json = null): Closure
    {
        return function ($isJson) use ($value, $console, $json) {
            if ($isJson === true && $json instanceof Closure) {
                return value($json, $value);
            }
            if ($isJson === false && $console instanceof Closure) {
                return value($console, $value);
            }

            return value($value);
        };
    }

    /**
     * Format the given string for searching.
     */
    protected function toSearchKeyword(string $value): string
    {
        return (new Stringable($value))->lower()->snake()->value();
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$data = [];

        static::$customDataResolvers = [];
    }
}
