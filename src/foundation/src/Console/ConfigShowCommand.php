<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use BackedEnum;
use Hypervel\Console\Command;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Support\Arr;
use JsonSerializable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;
use UnitEnum;

use function array_map;
use function get_class;
use function is_array;
use function is_bool;
use function is_null;
use function is_numeric;
use function is_object;
use function is_string;
use function json_encode;
use function preg_replace_callback;
use function print_r;
use function sprintf;
use function str_replace;

#[AsCommand(name: 'config:show')]
class ConfigShowCommand extends Command
{
    /**
     * The console command signature.
     */
    protected ?string $signature = 'config:show {config : The configuration file or key to show}
                {--json : Output the configuration as JSON}';

    /**
     * The console command description.
     */
    protected string $description = 'Display all of the values for a given configuration file or key';

    /**
     * Create a new command instance.
     */
    public function __construct(
        protected Repository $config
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $config = $this->argument('config');

        if (! $this->config->has($config)) {
            $this->fail("Configuration file or key <comment>{$config}</comment> does not exist.");
        }

        if ($this->option('json')) {
            $this->output->writeln(
                // @phpstan-ignore hypervel.untypedConfigRead (The command displays an arbitrary user-selected configuration value.)
                json_encode($this->jsonValue($this->config->get($config)), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW,
            );

            return self::SUCCESS;
        }

        $this->newLine();
        $this->render($config);
        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * Represent unit enum settings by their case names in JSON output.
     */
    protected function jsonValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map($this->jsonValue(...), $value);
        }

        return $value instanceof UnitEnum && ! $value instanceof BackedEnum && ! $value instanceof JsonSerializable
            ? $value->name
            : $value;
    }

    /**
     * Render the configuration values.
     */
    public function render(string $name): void
    {
        // @phpstan-ignore hypervel.untypedConfigRead (The command displays an arbitrary user-selected configuration value.)
        $data = $this->config->get($name);

        if (! is_array($data)) {
            $this->title($name, $this->formatValue($data));

            return;
        }

        $this->title($name);

        foreach (Arr::dot($data) as $key => $value) {
            $this->components->twoColumnDetail(
                $this->formatKey($key),
                $this->formatValue($value)
            );
        }
    }

    /**
     * Render the title.
     */
    public function title(string $title, ?string $subtitle = null): void
    {
        $this->components->twoColumnDetail(
            "<fg=green;options=bold>{$title}</>",
            $subtitle,
        );
    }

    /**
     * Format the given configuration key.
     */
    protected function formatKey(string $key): string
    {
        return preg_replace_callback(
            '/(.*)\.(.*)$/',
            fn (array $matches): string => sprintf(
                '<fg=gray>%s ⇁</> %s',
                str_replace('.', ' ⇁ ', $matches[1]),
                $matches[2]
            ),
            $key
        );
    }

    /**
     * Format the given configuration value.
     */
    protected function formatValue(mixed $value): string
    {
        return match (true) {
            is_bool($value) => sprintf('<fg=#ef8414;options=bold>%s</>', $value ? 'true' : 'false'),
            is_null($value) => '<fg=#ef8414;options=bold>null</>',
            is_numeric($value) => "<fg=#ef8414;options=bold>{$value}</>",
            is_array($value) => '[]',
            $value instanceof UnitEnum => $value::class . '::' . $value->name,
            is_object($value) => get_class($value),
            is_string($value) => $value,
            default => print_r($value, true),
        };
    }
}
