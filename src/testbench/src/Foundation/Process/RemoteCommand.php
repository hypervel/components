<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Foundation\Process;

use Closure;
use Hypervel\Concurrency\SerializedClosureResult;
use Hypervel\Console\Application as ConsoleApplication;
use Hypervel\Container\Container;
use Hypervel\Support\ProcessUtils;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Env;
use Hypervel\Testbench\Foundation\PackageManifest;
use Laravel\SerializableClosure\SerializableClosure;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Process\Process;

use function array_key_exists;
use function array_merge;
use function base64_encode;
use function bin2hex;
use function defined;
use function Hypervel\Support\php_binary;
use function Hypervel\Testbench\defined_environment_variables;
use function is_bool;
use function is_string;
use function random_bytes;
use function serialize;

/**
 * Executes a command in a subprocess using the testbench CLI.
 *
 * @internal
 */
final class RemoteCommand
{
    /**
     * Create a new remote command instance.
     *
     * @param string $workingPath The working directory for the command
     * @param array<string, mixed>|string $env Environment variables or APP_ENV value
     * @param null|bool $tty Whether to enable TTY mode
     */
    public function __construct(
        public string $workingPath,
        public array|string $env = [],
        public ?bool $tty = null,
    ) {
    }

    /**
     * Execute the command.
     *
     * @param string $commander The testbench binary path
     * @param array<int, string>|Closure|string $command The command(s) to run
     */
    public function handle(string $commander, Closure|array|string $command): ProcessDecorator
    {
        $env = is_string($this->env) ? ['APP_ENV' => $this->env] : $this->env;
        $definedEnvironmentVariables = defined_environment_variables();

        $env['TESTBENCH_PACKAGE_REMOTE'] = '(true)';

        $basePathSupplied = array_key_exists('TESTBENCH_BASE_PATH', $env);

        if (! $basePathSupplied && $this->resolveCommandName($command) === 'serve') {
            // Serve creates its own runtime copy, even when this process inherited a base path.
            $env['TESTBENCH_BASE_PATH'] = false;
        } elseif (defined('BASE_PATH')) {
            $env['TESTBENCH_BASE_PATH'] ??= BASE_PATH;
        }

        // Decided for each child, so an inherited value never vouches for another path.
        $env['TESTBENCH_RUNTIME_COPY'] = ! $basePathSupplied
            && is_string($env['TESTBENCH_BASE_PATH'] ?? null)
            && Bootstrapper::isRuntimeCopy($env['TESTBENCH_BASE_PATH'])
                ? '(true)'
                : false;

        // A child sharing this runtime follows this process's root discovery decision,
        // so its own CLI identity cannot change the package manifest both processes read.
        // Without an application yet, the decision comes from this process's context.
        $env['TESTBENCH_DISCOVERS_ROOT_PACKAGE'] = $env['TESTBENCH_RUNTIME_COPY'] === '(true)'
            ? Env::encode(Container::getInstance()->bound(PackageManifest::class)
                ? Container::getInstance()->make(PackageManifest::class)->discoversRootPackage()
                : PackageManifest::discoversRootPackageAt($env['TESTBENCH_BASE_PATH']))
            : false;

        if (! array_key_exists('APP_ENV', $env)) {
            unset($definedEnvironmentVariables['APP_ENV']);
        }

        if ($command instanceof Closure) {
            $env[SerializedClosureResult::KEY_ENVIRONMENT_VARIABLE] = bin2hex(random_bytes(32));
            $env['HYPERVEL_INVOKABLE_CLOSURE'] = base64_encode(
                serialize(new SerializableClosure($command))
            );
            $env['APP_KEY'] ??= config()->nullableString('app.key') ?? false;
            $commands = ['invoke-serialized-closure'];
        } else {
            $commands = $command;
        }

        $environment = array_merge($definedEnvironmentVariables, $env);

        // String commands are Testbench CLI arguments in shell syntax; exec keeps PHP as the process PID.
        $process = is_string($commands)
            ? Process::fromShellCommandline(
                command: 'exec ' . ProcessUtils::escapeArgument(php_binary()) . ' ' . ProcessUtils::escapeArgument($commander) . ' ' . $commands,
                cwd: $this->workingPath,
                env: $environment,
            )
            : new Process(
                command: [php_binary(), $commander, ...$commands],
                cwd: $this->workingPath,
                env: $environment,
            );

        if (is_bool($this->tty)) {
            $process->setTty($this->tty);
        }

        return new ProcessDecorator($process, $command);
    }

    /**
     * Resolve the top-level command name for the given invocation.
     *
     * @param array<int, string>|Closure|string $command
     */
    private function resolveCommandName(Closure|array|string $command): ?string
    {
        return match (true) {
            $command instanceof Closure => null,
            is_string($command) => ConsoleApplication::resolveCommandName(new StringInput($command)),
            default => ConsoleApplication::resolveCommandName(new ArgvInput(['testbench', ...$command])),
        };
    }
}
