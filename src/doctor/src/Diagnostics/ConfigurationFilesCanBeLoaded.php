<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Foundation\Application;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\Str;
use Symfony\Component\Finder\Finder;
use Throwable;

use function is_dir;
use function sprintf;

#[DiagnosticMetadata(group: 'configuration', name: 'Config files load')]
final class ConfigurationFilesCanBeLoaded extends Diagnostic
{
    public function __construct(
        private readonly Application $app,
        private readonly ModuleRegistry $modules,
    ) {
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'missing' => 'The application does not have configuration files.',
            'load-failed' => Message::make(
                summary: 'A configuration file could not be loaded.',
            )->link(Link::docs('configuration')),
            'loaded' => 'Configuration files can be loaded.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $files = [];
        $path = $this->app->configPath();

        if (is_dir($path)) {
            foreach (Finder::create()->files()->name('*.php')->in($path)->sortByName() as $file) {
                $files[$file->getRelativePathname()] = $file->getPathname();
            }
        }

        $projectPrefix = $this->app->projectPath() . DIRECTORY_SEPARATOR;

        foreach ($this->modules->enabled() as $module) {
            if (! $module->local || ! is_dir($moduleConfigPath = $module->path('config'))) {
                continue;
            }

            foreach (Finder::create()->files()->depth(0)->name('*.php')->in($moduleConfigPath)->sortByName() as $file) {
                $pathname = $file->getPathname();
                $files[Str::replaceStart($projectPrefix, '', $pathname)] = $pathname;
            }
        }

        if ($files === []) {
            return $this->skip('missing');
        }

        foreach ($files as $label => $pathname) {
            try {
                (fn (): mixed => require $pathname)();
            } catch (Throwable $e) {
                if (Coroutine::causedByCancellation($e)) {
                    throw $e;
                }

                return $this->fail('load-failed')
                    ->withDetails(sprintf('%s: %s', $label, $e->getMessage()));
            }
        }

        return $this->pass('loaded');
    }
}
