<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Telescope\IncomingDumpEntry;
use Hypervel\Telescope\Telescope;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\HtmlDumper;
use Symfony\Component\VarDumper\VarDumper;

class DumpWatcher extends Watcher
{
    protected const bool DEFAULT_INSTALLED = false;

    /**
     * Whether the Telescope dump handler is installed.
     */
    protected static bool $installed = self::DEFAULT_INSTALLED;

    /**
     * Register the watcher.
     */
    public function register(Application $app): void
    {
        if (isset($_SERVER['VAR_DUMPER_FORMAT']) || static::$installed) {
            return;
        }

        $htmlDumper = new HtmlDumper;
        $htmlDumper->setDumpHeader('');

        $previous = VarDumper::setHandler(null);

        if ($previous === null) {
            return;
        }

        $handler = function (mixed $value, ?string $label = null) use ($htmlDumper, $previous): void {
            if (! Telescope::isRecording()) {
                $previous($value, $label);

                return;
            }

            $data = (new VarCloner)->cloneVar($value);

            if ($label !== null) {
                $data = $data->withContext(['label' => $label]);
            }

            // @phpstan-ignore argument.type (the dumper returns its output when asked to)
            $this->recordDump($htmlDumper->dump($data, true));
        };

        VarDumper::setHandler($handler);

        static::$installed = true;
    }

    /**
     * Record a dumped variable.
     */
    public function recordDump(string $dump): void
    {
        Telescope::recordDump(
            IncomingDumpEntry::make(['dump' => $dump])
        );
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        VarDumper::setHandler(null);

        static::$installed = self::DEFAULT_INSTALLED;
    }
}
