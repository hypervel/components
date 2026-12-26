<?php

declare(strict_types=1);

namespace Hypervel\Tinker\Console;

use Hypervel\Console\Command;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Tinker\ClassAliasAutoloader;
use Psy\Configuration;
use Psy\Exception\BreakException;
use Psy\Shell;
use Psy\VersionUpdater\Checker;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

use function array_merge;
use function in_array;

class TinkerCommand extends Command
{
    /**
     * Artisan commands to include in the tinker shell.
     *
     * @var array<int, string>
     */
    protected array $commandWhitelist = [
        'clear-compiled', 'down', 'env', 'inspire', 'migrate', 'migrate:install', 'optimize', 'up',
    ];

    /**
     * The console command name.
     */
    protected ?string $name = 'tinker';

    /**
     * The console command description.
     */
    protected string $description = 'Interact with your application';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $config = Configuration::fromInput($this->input);
        $config->setUpdateCheck(Checker::NEVER);

        // Disable pcntl — pcntl_fork is fundamentally incompatible with Swoole's
        // coroutine scheduler, event loop, and shared memory. Forking a Swoole
        // process duplicates all coroutine state and causes undefined behavior.
        $config->setUsePcntl(false);

        $appConfig = $this->getHypervel()->make('config');
        // @phpstan-ignore hypervel.untypedConfigRead (PsySH accepts a boolean, a trust mode name, or null.)
        $config->setTrustProject($appConfig->get('tinker.trust_project'));

        $config->getPresenter()->addCasters(
            $this->getCasters()
        );

        /** @var ?string $code */
        $code = $this->option('execute');

        if ($code !== null) {
            $config->setRawOutput(true);
        }

        $shell = new Shell($config);

        $shell->addCommands($this->getCommands());
        $shell->setIncludes($this->argument('include'));

        $vendorPath = $this->getHypervel()->make(PackageManifest::class)->vendorPath;
        $path = $vendorPath . '/composer/autoload_classmap.php';
        $modulePaths = [];

        foreach ($this->getHypervel()->make(ModuleRegistry::class)->enabled() as $module) {
            if ($module->local) {
                $modulePaths[] = $vendorPath . DIRECTORY_SEPARATOR . $module->package;
            }
        }

        $loader = ClassAliasAutoloader::register(
            $shell,
            $path,
            $appConfig->array('tinker.alias', []),
            $appConfig->array('tinker.dont_alias', []),
            $modulePaths,
        );

        if ($code !== null) {
            try {
                $shell->setOutput($this->output);
                $shell->execute($code, true);
            } catch (BreakException $e) {
                return $e->getCode();
            } catch (Throwable $e) {
                $shell->writeException($e);

                return 1;
            } finally {
                $loader->unregister();
            }

            return 0;
        }

        try {
            return $shell->run();
        } finally {
            $loader->unregister();
        }
    }

    /**
     * Get artisan commands to pass through to PsySH.
     *
     * @return list<SymfonyCommand>
     */
    protected function getCommands(): array
    {
        $commands = [];

        // @phpstan-ignore method.nonObject (a command runs inside a console application)
        foreach ($this->getApplication()->all() as $name => $command) {
            if (in_array($name, $this->commandWhitelist, true)) {
                $commands[] = $command;
            }
        }

        $config = $this->getHypervel()->make('config');

        foreach ($config->array('tinker.commands', []) as $command) {
            // @phpstan-ignore method.nonObject (a command runs inside a console application)
            if (($command = $this->getApplication()->addCommand(
                $this->getHypervel()->make($command)
            )) !== null) {
                $commands[] = $command;
            }
        }

        return $commands;
    }

    /**
     * Get an array of Hypervel tailored casters.
     *
     * @return array<string, callable>
     */
    protected function getCasters(): array
    {
        $casters = [
            'Hypervel\Support\Collection' => 'Hypervel\Tinker\TinkerCaster::castCollection',
            'Hypervel\Support\HtmlString' => 'Hypervel\Tinker\TinkerCaster::castHtmlString',
            'Hypervel\Support\Stringable' => 'Hypervel\Tinker\TinkerCaster::castStringable',
            'Hypervel\Database\Eloquent\Model' => 'Hypervel\Tinker\TinkerCaster::castModel',
            'Hypervel\Process\ProcessResult' => 'Hypervel\Tinker\TinkerCaster::castProcessResult',
            'Hypervel\Foundation\Application' => 'Hypervel\Tinker\TinkerCaster::castApplication',
        ];

        $config = $this->getHypervel()->make('config');

        return array_merge($casters, $config->array('tinker.casters', []));
    }

    /**
     * Get the console command arguments.
     */
    protected function getArguments(): array
    {
        return [
            ['include', InputArgument::IS_ARRAY, 'Include file(s) before starting tinker'],
        ];
    }

    /**
     * Get the console command options.
     */
    protected function getOptions(): array
    {
        return [
            ['execute', null, InputOption::VALUE_OPTIONAL, 'Execute the given code using Tinker'],
        ];
    }
}
