<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Mail;

use DateInterval;
use DateTimeInterface;
use UnitEnum;

interface MailQueue
{
    /**
     * Queue a new e-mail message for sending.
     */
    public function queue(Mailable $view, UnitEnum|string|null $queue = null): mixed;

    /**
     * Queue a new e-mail message for sending after (n) seconds.
     */
    public function later(DateInterval|DateTimeInterface|int $delay, Mailable $view, UnitEnum|string|null $queue = null): mixed;
}
