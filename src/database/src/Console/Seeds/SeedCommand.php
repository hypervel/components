<?php

declare(strict_types=1);

namespace Hypervel\Database\Console\Seeds;

use Hypervel\Console\Command;
use Hypervel\Console\Concerns\InteractsWithModules;
use Hypervel\Console\ConfirmableTrait;
use Hypervel\Console\Prohibitable;
use Hypervel\Context\CoroutineContext;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Seeder;

use function assert;
use function class_exists;
use function microtime;
use function number_format;
use function str_contains;

class SeedCommand extends Command
{
    use ConfirmableTrait;
    use InteractsWithModules;
    use Prohibitable;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'db:seed
                    {class? : The class name of the root seeder}
                    {--class=Database\Seeders\DatabaseSeeder : The class name of the root seeder}
                    {--database= : The database connection to seed}
                    {--M|module= : The module whose seeders should be run}
                    {--force : Force the operation to run when in production}';

    /**
     * The console command description.
     */
    protected string $description = 'Seed the database with records';

    /**
     * The connection resolver instance.
     */
    protected ConnectionResolverInterface $resolver;

    /**
     * Create a new database seed command instance.
     */
    public function __construct(ConnectionResolverInterface $resolver)
    {
        parent::__construct();

        $this->resolver = $resolver;
    }

    /**
     * Execute the console command.
     *
     * The seed connection is applied via coroutine Context, mirroring the
     * pattern used by Migrator and DatabaseManager::usingConnection(). No
     * worker-global state is mutated; concurrent coroutines are unaffected.
     */
    public function handle(): int
    {
        // A blank class is a mistake in the command, so it fails before the production prompt.
        $this->argumentString('class');
        $this->optionString('class');

        if ($this->isProhibited() || ! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $this->components->info('Seeding database.');

        $previousContext = CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY);

        try {
            CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, $this->getDatabase());

            // Construct root seeders unguarded, matching children resolved by Seeder::call().
            $seeder = Model::unguarded(fn (): Seeder => $this->getSeeder());

            $shouldReportProgress = $this->seederClass() !== $this->seederNamespace() . 'DatabaseSeeder';

            if ($shouldReportProgress) {
                $this->components->twoColumnDetail(
                    $seeder::class,
                    '<fg=yellow;options=bold>RUNNING</>'
                );
            }

            $startTime = microtime(true);

            Model::unguarded(function () use ($seeder) {
                $seeder->__invoke();
            });
        } finally {
            if ($previousContext === null) {
                CoroutineContext::forget(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY);
            } else {
                CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, $previousContext);
            }
        }

        if ($shouldReportProgress) {
            $runTime = number_format((microtime(true) - $startTime) * 1000);

            $this->components->twoColumnDetail(
                $seeder::class,
                "<fg=gray>{$runTime} ms</> <fg=green;options=bold>DONE</>"
            );

            $this->newLine();
        }

        return self::SUCCESS;
    }

    /**
     * Get a seeder instance from the container.
     */
    protected function getSeeder(): Seeder
    {
        $class = $this->seederClass();

        if ($class === 'Database\Seeders\DatabaseSeeder'
            && ! class_exists($class)) {
            $class = 'DatabaseSeeder';
        }

        return $this->hypervel->make($class)
            ->setContainer($this->hypervel)
            ->setCommand($this);
    }

    /**
     * Get the class name of the requested seeder.
     *
     * The root seeder and class names given without a namespace belong to the
     * selected module's seeders, or to the application's when no module is selected.
     */
    protected function seederClass(): string
    {
        $class = $this->argumentString('class') ?? $this->optionString('class');
        assert($class !== null);

        if (! str_contains($class, '\\')) {
            return $this->seederNamespace() . $class;
        }

        // The class option defaults to the application's root seeder.
        return $class === 'Database\Seeders\DatabaseSeeder'
            ? $this->seederNamespace() . 'DatabaseSeeder'
            : $class;
    }

    /**
     * Get the namespace of the seeders that the command runs by default.
     */
    protected function seederNamespace(): string
    {
        return ($this->module()?->namespace() ?? '') . 'Database\Seeders\\';
    }

    /**
     * Get the name of the database connection to use.
     *
     * Reads the current default via the resolver (which respects any active
     * Context override) rather than going straight to config, so seeding
     * honors scoped overrides applied by callers like Migrator::usingConnection().
     */
    protected function getDatabase(): string
    {
        $database = $this->input->getOption('database');

        return $database === null || $database === ''
            ? $this->resolver->getDefaultConnection()
            : $database;
    }
}
