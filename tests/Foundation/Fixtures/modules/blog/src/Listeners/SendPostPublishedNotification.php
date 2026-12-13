<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Listeners;

use Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Events\PostPublished;

class SendPostPublishedNotification
{
    /**
     * Handle the event.
     */
    public function handle(PostPublished $event): void
    {
    }
}
