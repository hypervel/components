<?php

declare(strict_types=1);

namespace Hypervel\DomainParser\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\DomainParser\Actions\UpdateDomainResources;

class UpdateCommand extends Command
{
    protected ?string $name = 'domain-parser:update';

    /**
     * The console command description.
     */
    protected string $description
        = 'Update the Public Suffix List and IANA top-level-domain list';

    public function __construct(
        protected UpdateDomainResources $resources,
        protected Application $application,
        protected ExceptionHandler $exceptions,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $results = $this->resources->handle(
            $this->application->storagePath('framework/domain-parser'),
        );
        $failed = false;

        foreach ($results as $result) {
            if ($result->exception !== null) {
                $this->exceptions->report($result->exception);
                $this->components->error(
                    $result->resource->displayName()
                    . ': ' . $result->exception->getMessage(),
                );
                $failed = true;

                continue;
            }

            $message = $result->changed ? 'updated' : 'already current';

            $this->components->info(
                $result->resource->displayName() . ": {$message}.",
            );
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
