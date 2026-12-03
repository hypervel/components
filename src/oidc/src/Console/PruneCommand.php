<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Console;

use Hypervel\Console\Command;
use Hypervel\Oidc\ClientSessionRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'oidc:prune')]
class PruneCommand extends Command
{
    protected ?string $signature = 'oidc:prune';

    protected string $description = 'End expired OpenID Connect browser participation and notify relying parties';

    /**
     * Remove expired participation through the normal logout delivery path.
     */
    public function handle(ClientSessionRepository $sessions): void
    {
        $count = $sessions->prune();
        $this->components->info("Pruned {$count} expired OpenID Connect client sessions.");
    }
}
