<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Contracts;

use Hypervel\Notifications\Notification;

/**
 * @phpstan-require-extends Notification
 */
interface LongWaitDetectedNotification
{
    /**
     * The unique signature of the notification.
     */
    public function signature(): string;
}
