<?php

declare(strict_types=1);

namespace Hypervel\Support\Testing\Fakes;

use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Mail\Mailable;
use Hypervel\Mail\PendingMail;
use Hypervel\Mail\SentMessage;

class PendingMailFake extends PendingMail
{
    /**
     * Create a new pending mail fake instance.
     */
    public function __construct(
        protected MailFake $mailFake,
        protected ?string $mailerName = null,
    ) {
        parent::__construct($mailFake);
    }

    /**
     * Send a new mailable message instance.
     */
    public function send(Mailable $mailable): ?SentMessage
    {
        $mailable = $this->fill($mailable);

        $this->mailFake->mailer($this->mailerName);

        return $this->mailFake->send($mailable);
    }

    /**
     * Send a new mailable message instance synchronously.
     */
    public function sendNow(Mailable $mailable): ?SentMessage
    {
        $mailable = $this->fill($mailable);

        $this->mailFake->mailer($this->mailerName);

        return $this->mailFake->sendNow($mailable);
    }

    /**
     * Push the given mailable onto the queue.
     */
    public function queue(Mailable $mailable): mixed
    {
        $mailable = $this->fill($mailable);

        $this->mailFake->mailer($this->mailerName);

        return $this->mailFake->queue($mailable);
    }

    /**
     * Deliver the queued message after (n) seconds.
     */
    public function later(DateInterval|DateTimeInterface|int $delay, Mailable $mailable): mixed
    {
        $mailable = $this->fill($mailable);

        $this->mailFake->mailer($this->mailerName);

        return $this->mailFake->later($delay, $mailable);
    }
}
