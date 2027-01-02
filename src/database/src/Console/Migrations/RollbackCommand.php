<?php

declare(strict_types=1);

namespace Hypervel\Database\Console\Migrations;

use Hypervel\Console\ConfirmableTrait;
use Hypervel\Console\Prohibitable;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Support\Arr;
use Symfony\Component\Console\Input\InputOption;

class RollbackCommand extends BaseCommand
{
    use ConfirmableTrait;
    use Prohibitable;

    /**
     * The console command name.
     */
    protected ?string $name = 'migrate:rollback';

    /**
     * The console command description.
     */
    protected string $description = 'Rollback the last database migration';

    /**
     * Create a new migration rollback command instance.
     */
    public function __construct(Migrator $migrator)
    {
        parent::__construct();

        $this->migrator = $migrator;
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if ($this->isProhibited()) {
            return self::FAILURE;
        }

        $database = $this->optionString('database');
        $paths = $this->getMigrationPaths();

        // A limit that cannot be read must stop the command. Treating it as absent would roll back the last batch.
        $step = $this->optionInteger('step', minimum: 1);
        $batch = $this->optionInteger('batch', minimum: 1);

        if ($step !== null && $batch !== null) {
            $this->fail('The --step and --batch options cannot be used together.');
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $this->migrator->usingConnection($database, function () use ($paths, $step, $batch) {
            $this->migrator->setOutput($this->output)->rollback($paths, Arr::whereNotNull([
                'pretend' => $this->option('pretend'),
                'step' => $step,
                'batch' => $batch,
            ]));
        });

        return self::SUCCESS;
    }

    /**
     * Get the console command options.
     */
    protected function getOptions(): array
    {
        return [
            ['database', null, InputOption::VALUE_OPTIONAL, 'The database connection to use'],
            ['force', null, InputOption::VALUE_NONE, 'Force the operation to run when in production'],
            ['path', null, InputOption::VALUE_OPTIONAL | InputOption::VALUE_IS_ARRAY, 'The path(s) to the migrations files to be executed'],
            ['realpath', null, InputOption::VALUE_NONE, 'Indicate any provided migration file paths are pre-resolved absolute paths'],
            ['pretend', null, InputOption::VALUE_NONE, 'Dump the SQL queries that would be run'],
            ['step', null, InputOption::VALUE_REQUIRED, 'The number of migrations to be reverted'],
            ['batch', null, InputOption::VALUE_REQUIRED, 'The batch of migrations (identified by their batch number) to be reverted'],
        ];
    }
}
