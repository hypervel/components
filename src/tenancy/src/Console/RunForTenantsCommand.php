<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Application as ConsoleApplication;
use Hypervel\Console\Command;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Tenancy\Concerns\TenantAwareCommand;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\ArgvInput;

#[AsCommand(name: 'tenants:run')]
class RunForTenantsCommand extends Command
{
    use TenantAwareCommand;

    protected ?string $signature = 'tenants:run {artisan_command* : The Artisan command and its arguments}';

    /**
     * The console command description.
     */
    protected string $description = 'Run an Artisan command in tenant context';

    /**
     * Execute the console command.
     */
    public function handle(Kernel $kernel): int
    {
        /** @var list<string> $tokens */
        $tokens = $this->argument('artisan_command');
        $input = new ArgvInput(['artisan', ...$tokens]);

        if (! $this->input->isInteractive()) {
            $input->setInteractive(false);
        }

        $artisan = $kernel->getArtisan();

        if (! $artisan instanceof ConsoleApplication) {
            throw new RuntimeException(
                'Running nested Artisan commands requires [' . ConsoleApplication::class . '].',
            );
        }

        $verbosity = $this->output->getVerbosity();
        $decorated = $this->output->isDecorated();

        try {
            return $artisan->callInput($input, $this->output);
        } finally {
            $this->output->setVerbosity($verbosity);
            $this->output->setDecorated($decorated);
        }
    }
}
