<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Console\Kernel as ConsoleKernel;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Doctor\Contracts\Fixable;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\FixResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\Details;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\PackageManifest;
use Throwable;

use function array_keys;
use function trim;

final class ModulesAreInSync extends Diagnostic implements Fixable
{
    public string $name = 'Modules are in sync';

    public string $group = 'modules';

    public function __construct(
        private readonly Application $app,
        private readonly Repository $config,
        private readonly PackageManifest $manifest,
        private readonly ConsoleKernel $artisan,
    ) {
        parent::__construct();
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'no-modules' => 'The application does not have any modules.',
            'in-sync' => 'All modules are installed and up to date.',
            'out-of-sync' => Message::make(
                summary: 'One or more modules are out of date or not installed.',
                remediation: 'Run `php artisan module:sync` and commit `composer.json` and `composer.lock`.',
                confirmation: 'Sync modules using `php artisan module:sync`?',
            )->link(Link::docs('modules')),
            'sync-failed' => 'Modules could not be synced.',
            'synced' => 'Modules were synced.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $modulesPath = $this->app->basePath(trim($this->config->string('modules.path'), '/'));
        $installed = $this->manifest->modules();
        $uninstalled = $this->manifest->uninstalledModules($modulesPath);

        if ($installed === [] && $uninstalled === []) {
            return $this->skip('no-modules');
        }

        $outdated = $this->manifest->outdatedModules();

        if ($uninstalled === [] && $outdated === []) {
            return $this->pass('in-sync');
        }

        $items = [];

        foreach (array_keys($uninstalled) as $package) {
            $items[] = "{$package} (not installed)";
        }

        foreach ($outdated as $package) {
            $items[] = "{$package} (outdated)";
        }

        return $this->fail('out-of-sync')
            ->fixable(EnvironmentMode::Local)
            ->withDetails(Details::bullets($items));
    }

    /**
     * Fix the diagnostic.
     */
    public function fix(DiagnosticResult $result, ?string $option = null): FixResult
    {
        try {
            if ($this->artisan->call('module:sync') !== 0) {
                return $this->fixFailed('sync-failed')
                    ->withDetails(Details::processOutput(
                        $this->artisan->output(),
                        '',
                        'The module:sync command exited without output.',
                    ));
            }
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return $this->fixFailed('sync-failed')
                ->withDetails($exception->getMessage());
        }

        return $this->fixed('synced');
    }
}
