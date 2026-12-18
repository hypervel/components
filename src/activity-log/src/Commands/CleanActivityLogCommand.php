<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Commands;

use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\Console\Command;
use Hypervel\Console\ConfirmableTrait;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;

use function filter_var;
use function is_int;
use function is_string;

#[AsCommand(name: 'activity-log:clean')]
class CleanActivityLogCommand extends Command
{
    use ConfirmableTrait;

    protected ?string $signature = 'activity-log:clean
        {log? : The log name to clean}
        {--days= : Delete records older than this number of days}
        {--force : Force the operation in production}';

    protected string $description = 'Clean old records from the activity log';

    public function __construct(
        protected ActivityLogConfiguration $configuration,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $this->comment('Cleaning activity log...');

        $days = $this->option('days');

        try {
            $maxAgeInDays = $days === null
                ? $this->configuration->cleanAfterDays()
                : (is_int($days) || is_string($days)
                    ? filter_var($days, FILTER_VALIDATE_INT)
                    : false);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($maxAgeInDays === false || $maxAgeInDays < 1) {
            $this->error('The days option must be a positive integer.');

            return self::FAILURE;
        }

        /** @var null|string $logName */
        $logName = $this->argument('log');

        $amountDeleted = $this->configuration->cleanActivityLogAction()->executeForMaintenance(
            $maxAgeInDays,
            $logName,
        );

        $this->info("Deleted {$amountDeleted} record(s) from the activity log.");

        $this->comment('All done!');

        return self::SUCCESS;
    }
}
