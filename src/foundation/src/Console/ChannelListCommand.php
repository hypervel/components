<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Closure;
use Hypervel\Broadcasting\Broadcasters\Broadcaster as BaseBroadcaster;
use Hypervel\Console\Command;
use Hypervel\Contracts\Broadcasting\Broadcaster;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Terminal;

use function array_intersect_key;
use function array_key_exists;
use function call_user_func;
use function is_array;
use function is_null;
use function is_object;
use function is_string;
use function max;
use function mb_strlen;
use function sprintf;
use function str_repeat;

#[AsCommand(name: 'channel:list')]
class ChannelListCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'channel:list';

    /**
     * The console command description.
     */
    protected string $description = 'List all registered private broadcast channels';

    /**
     * The terminal width resolver callback.
     */
    protected static ?Closure $terminalWidthResolver = null;

    /**
     * Execute the console command.
     */
    public function handle(Broadcaster $broadcaster): void
    {
        $channels = $broadcaster->getChannels();

        if ($channels->isEmpty()) {
            $this->components->error("Your application doesn't have any private broadcasting channels.");
        } else {
            $this->displayChannels($channels);
        }
    }

    /**
     * Display the channel information on the console.
     *
     * @param Collection<string, callable|string> $channels
     */
    protected function displayChannels(Collection $channels): void
    {
        $this->output->writeln($this->forCli($channels));
    }

    /**
     * Convert the given channels to regular CLI output.
     *
     * @param Collection<string, callable|string> $channels
     * @return array<int|string, string>
     */
    protected function forCli(Collection $channels): array
    {
        // Differs from upstream Laravel because Hypervel broadcasters separate
        // global registrations from default (scoped) registrations.
        $scopedChannels = BaseBroadcaster::scopedChannels();
        $globalChannels = BaseBroadcaster::globalChannels();
        $hasGlobal = $globalChannels !== [];

        /** @var list<array{name: string, callback: callable|string, global: bool}> $rows */
        $rows = [];

        foreach ($channels as $channelName => $callback) {
            $rows[] = [
                'name' => $channelName,
                'callback' => $callback,
                'global' => ! array_key_exists($channelName, $scopedChannels)
                    && array_key_exists($channelName, $globalChannels),
            ];
        }

        foreach (array_intersect_key($globalChannels, $scopedChannels) as $channelName => $callback) {
            $rows[] = [
                'name' => $channelName,
                'callback' => $callback,
                'global' => true,
            ];
        }

        $rowCollection = new Collection($rows);

        $maxChannelName = $rowCollection->max(static fn (array $row): int => mb_strlen($row['name']));

        $terminalWidth = static::getTerminalWidth();

        $channelCount = $this->determineChannelCountOutput($rowCollection, $terminalWidth);

        /** @var Collection<int|string, string> $lines Widen from non-falsy-string for intentional blank-line formatting */
        $lines = $rowCollection->map(static function (array $row) use ($maxChannelName, $terminalWidth, $hasGlobal): string {
            $channelName = $row['name'];
            $channel = $row['callback'];

            $resolver = match (true) {
                is_string($channel) => $channel,
                $channel instanceof Closure => 'Closure',
                is_array($channel) => (is_object($channel[0]) ? $channel[0]::class : $channel[0]) . '@' . $channel[1],
                is_object($channel) => $channel::class,
                default => '',
            };

            $spaces = str_repeat(' ', max($maxChannelName + 6 - mb_strlen($channelName), 0));
            $scope = $hasGlobal ? ($row['global'] ? 'global  ' : '        ') : '';

            $dots = str_repeat('.', max(
                $terminalWidth - mb_strlen($channelName . $spaces . $scope . $resolver) - 6,
                0
            ));

            $dots = empty($dots) ? $dots : " {$dots}";

            return sprintf(
                '  <fg=blue;options=bold>%s</> %s<fg=#6C7280>%s</><fg=white>%s</><fg=#6C7280>%s</>',
                $channelName,
                $spaces,
                $scope,
                $resolver,
                $dots,
            );
        })
            ->filter()
            ->sort();

        return $lines
            ->prepend('')
            ->push('')->push($channelCount)->push('')
            ->all();
    }

    /**
     * Determine and return the output for displaying the number of registered channels in the CLI output.
     *
     * @param Collection<array-key, mixed> $channels
     */
    protected function determineChannelCountOutput(Collection $channels, int $terminalWidth): string
    {
        $channelCountText = 'Showing [' . $channels->count() . '] private channels';

        $offset = $terminalWidth - mb_strlen($channelCountText) - 2;

        $spaces = str_repeat(' ', $offset);

        return $spaces . '<fg=blue;options=bold>Showing [' . $channels->count() . '] private channels</>';
    }

    /**
     * Get the terminal width.
     */
    public static function getTerminalWidth(): int
    {
        return is_null(static::$terminalWidthResolver)
            ? (new Terminal)->getWidth()
            : call_user_func(static::$terminalWidthResolver);
    }

    /**
     * Set a callback that should be used when resolving the terminal width.
     *
     * The resolver persists in a static property for the worker lifetime
     * and affects every subsequent channel:list render.
     */
    #[TestsOnly]
    public static function resolveTerminalWidthUsing(?Closure $resolver): void
    {
        static::$terminalWidthResolver = $resolver;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$terminalWidthResolver = null;
    }
}
