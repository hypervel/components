<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Console\Commands;

use Hypervel\Console\Command;

class PublishPostsCommand extends Command
{
    protected ?string $signature = 'blog:publish';

    protected string $description = 'Publish the scheduled posts';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $this->info('Posts published');
    }
}
