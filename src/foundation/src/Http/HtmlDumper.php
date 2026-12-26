<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Http;

use Hypervel\Context\CoroutineContext;
use Hypervel\Foundation\Concerns\ResolvesDumpSource;
use Hypervel\Support\Attributes\BootOnly;
use Symfony\Component\VarDumper\Caster\ReflectionCaster;
use Symfony\Component\VarDumper\Cloner\Data;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\HtmlDumper as BaseHtmlDumper;
use Symfony\Component\VarDumper\VarDumper;

use function fwrite;
use function is_null;
use function sprintf;
use function str_contains;
use function str_replace;

class HtmlDumper extends BaseHtmlDumper
{
    use ResolvesDumpSource;

    /**
     * Where the source should be placed on "expanded" kind of dumps.
     */
    public const string EXPANDED_SEPARATOR = 'class=sf-dump-expanded>';

    /**
     * Where the source should be placed on "non expanded" kind of dumps.
     */
    public const string NON_EXPANDED_SEPARATOR = "\n</pre><script>";

    protected const string DUMPING_CONTEXT_KEY = '__foundation.html_dumper.dumping';

    /**
     * Create a new HTML dumper instance.
     */
    public function __construct(
        protected string $basePath,
        protected string $compiledViewPath,
    ) {
        parent::__construct();
    }

    /**
     * Create a new HTML dumper instance and register it as the default dumper.
     *
     * Registers a process-wide VarDumper handler for the worker lifetime.
     */
    #[BootOnly]
    public static function register(string $basePath, string $compiledViewPath): void
    {
        $cloner = tap(new VarCloner)->addCasters(ReflectionCaster::UNSET_CLOSURE_FILE_INFO);

        $dumper = new static($basePath, $compiledViewPath);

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

            $output = match (true) {
                str_contains($output, static::EXPANDED_SEPARATOR) => str_replace(
                    static::EXPANDED_SEPARATOR,
                    static::EXPANDED_SEPARATOR . $this->getDumpSourceContent(),
                    $output,
                ),
                str_contains($output, static::NON_EXPANDED_SEPARATOR) => str_replace(
                    static::NON_EXPANDED_SEPARATOR,
                    $this->getDumpSourceContent() . static::NON_EXPANDED_SEPARATOR,
                    $output,
                ),
                default => $output,
            };

            // @phpstan-ignore argument.type (the dumper is created with its output stream)
            fwrite($this->outputStream, $output);
        } finally {
            CoroutineContext::forget(self::DUMPING_CONTEXT_KEY);
        }
    }

    /**
     * Get the dump's source HTML content.
     */
    protected function getDumpSourceContent(): string
    {
        if (is_null($dumpSource = $this->resolveDumpSource())) {
            return '';
        }

        [$file, $relativeFile, $line] = $dumpSource;

        $source = sprintf('%s%s', $relativeFile, is_null($line) ? '' : ":{$line}");

        if ($href = $this->resolveSourceHref($file, $line)) {
            $source = sprintf('<a href="%s">%s</a>', $href, $source);
        }

        return sprintf('<span style="color: #A0A0A0;"> // %s</span>', $source);
    }
}
