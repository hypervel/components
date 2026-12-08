<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Mail;

use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Support\Htmlable;
use UnitEnum;

interface MailQueue
{
    /**
     * Queue a new e-mail message for sending.
     *
     * @param array<array-key, null|Closure|Htmlable|string>|Mailable|string $view
     */
    public function queue(array|Mailable|string $view, UnitEnum|string|null $queue = null): mixed;

    /**
     * Queue a new e-mail message for sending after (n) seconds.
     *
     * @param array<array-key, null|Closure|Htmlable|string>|Mailable|string $view
     */
    public function later(DateInterval|DateTimeInterface|int $delay, array|Mailable|string $view, UnitEnum|string|null $queue = null): mixed;
}
