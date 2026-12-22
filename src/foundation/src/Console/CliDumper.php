<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Context\CoroutineContext;
use Hypervel\Foundation\Concerns\ResolvesDumpSource;
use Hypervel\Support\Attributes\BootOnly;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\VarDumper\Caster\ReflectionCaster;
use Symfony\Component\VarDumper\Cloner\Data;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper as BaseCliDumper;
use Symfony\Component\VarDumper\VarDumper;

use function array_key_last;
use function explode;
use function implode;
use function is_null;
use function sprintf;

class CliDumper extends BaseCliDumper
{
    use ResolvesDumpSource;

    protected const string DUMPING_CONTEXT_KEY = '__foundation.cli_dumper.dumping';

    /**
     * The console output instance.
     *
     * This remains separate from the constructor parameter because Symfony's
     * inherited `$output` PHPDoc describes a dump destination and PHPStan
     * applies it to a promoted property with the same name.
     */
    protected OutputInterface $output;

    /**
     * Create a new CLI dumper instance.
     */
    public function __construct(
        OutputInterface $output,
        protected string $basePath,
        protected string $compiledViewPath,
    ) {
        parent::__construct();

        $this->output = $output;

        $this->setColors($this->supportsColors());
    }

    /**
     * Create a new CLI dumper instance and register it as the default dumper.
     *
     * Registers a process-wide VarDumper handler for the worker lifetime.
     */
    #[BootOnly]
    public static function register(string $basePath, string $compiledViewPath): void
    {
        $cloner = tap(new VarCloner)->addCasters(ReflectionCaster::UNSET_CLOSURE_FILE_INFO);

        $dumper = new static(new ConsoleOutput, $basePath, $compiledViewPath);

        // @TODO: Share one cloner once the minimum VarDumper version isolates each dump's handler, filter and previous exceptions.
        // https://github.com/symfony/symfony/pull/69924 fixes nested dumps but doesn't cover overlapping calls.
        VarDumper::setHandler(static fn ($value) => $dumper->dumpWithSource((clone $cloner)->cloneVar($value)));
    }

    /**
     * Dump a variable with its source file / line.
     */
    public function dumpWithSource(Data $data): void
    {
        if (CoroutineContext::has(self::DUMPING_CONTEXT_KEY)) {
            $this->dump($data);

            return;
        }

        CoroutineContext::set(self::DUMPING_CONTEXT_KEY, true);

        try {
            $output = (string) $this->dump($data, true);
            $lines = explode("\n", $output);

            $lines[array_key_last($lines) - 1] .= $this->getDumpSourceContent();

            $this->output->write(implode("\n", $lines));
        } finally {
            CoroutineContext::forget(self::DUMPING_CONTEXT_KEY);
        }
    }

    /**
     * Get the dump's source console content.
     */
    protected function getDumpSourceContent(): string
    {
        if (is_null($dumpSource = $this->resolveDumpSource())) {
            return '';
        }

        [$file, $relativeFile, $line] = $dumpSource;

        $href = $this->resolveSourceHref($file, $line);

        return sprintf(
            ' <fg=gray>// <fg=gray%s>%s%s</></>',
            is_null($href) ? '' : ";href={$href}",
            $relativeFile,
            is_null($line) ? '' : ":{$line}"
        );
    }

    /**
     * Determine if the output supports colors.
     */
    protected function supportsColors(): bool
    {
        return $this->output->isDecorated();
    }
}
