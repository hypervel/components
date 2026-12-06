<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\TenantDomainManager;
use Symfony\Component\Console\Attribute\AsCommand;

use function is_string;

#[AsCommand(name: 'tenants:domains:rebase')]
class RebaseTenantDomainsCommand extends Command
{
    protected ?string $signature = 'tenants:domains:rebase
    {platform-domain : The configured platform-domain key}
    {--after= : Resume after this stable domain UUID}
    {--dry-run : Report changes without writing them}';

    /**
     * The console command description.
     */
    protected string $description = 'Rebase platform domains onto their configured base';

    /**
     * Create the platform-domain rebase command.
     */
    public function __construct(
        protected TenantDomainManager $domains,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $after = $this->option('after');
        $result = $this->domains->rebasePlatform(
            (string) $this->argument('platform-domain'),
            is_string($after) && $after !== '' ? $after : null,
            $this->option('dry-run') === true,
        );

        $this->table(
            ['Examined', 'Changed', 'Collisions', 'Failures', 'Cursor'],
            [[
                $result->examined,
                $result->changed,
                $result->collisions,
                $result->failures,
                $result->cursor ?? '',
            ]],
        );

        foreach ([
            'Collision' => $result->collisionSamples,
            'Failure' => $result->failureSamples,
        ] as $label => $samples) {
            foreach ($samples as $sample) {
                $this->components->warn(
                    "{$label} [{$sample['domain']}]: {$sample['error']}",
                );
            }
        }

        if ($result->collisions !== 0 || $result->failures !== 0) {
            $this->components->warn(
                'Resuming with --after skips collided or failed rows. Re-run without --after to retry them.',
            );
        }

        return $result->collisions === 0 && $result->failures === 0
            ? self::SUCCESS
            : self::FAILURE;
    }
}
