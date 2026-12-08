<?php

declare(strict_types=1);

namespace Hypervel\Mail;

use BadMethodCallException;
use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Mail\Mailable as MailableContract;
use Hypervel\Contracts\Mail\Mailer as MailerContract;
use Hypervel\Contracts\Mail\MailQueue;
use Hypervel\Contracts\Translation\HasLocalePreference;
use Hypervel\Support\Traits\Conditionable;

class PendingMail
{
    use Conditionable;

    /**
     * The locale of the message.
     */
    protected ?string $locale = null;

    /**
     * The "to" recipients of the message.
     */
    protected mixed $to = [];

    /**
     * The "cc" recipients of the message.
     */
    protected mixed $cc = [];

    /**
     * The "bcc" recipients of the message.
     */
    protected mixed $bcc = [];

    /**
     * Create a new mailable mailer instance.
     */
    public function __construct(
        protected MailerContract $mailer
    ) {
    }

    /**
     * Set the locale of the message.
     *
     * @return $this
     */
    public function locale(?string $locale): static
    {
        $this->locale = $locale;

        return $this;
    }

    /**
     * Set the recipients of the message.
     *
     * @return $this
     */
    public function to(mixed $users): static
    {
        $this->to = $users;

        if (! $this->locale && $users instanceof HasLocalePreference) {
            $this->locale($users->preferredLocale());
        }

        return $this;
    }

    /**
     * Set the recipients of the message.
     *
     * @return $this
     */
    public function cc(mixed $users): static
    {
        $this->cc = $users;

        return $this;
    }

    /**
     * Set the recipients of the message.
     *
     * @return $this
     */
    public function bcc(mixed $users): static
    {
        $this->bcc = $users;

        return $this;
    }

    /**
     * Send a new mailable message instance.
     */
    public function send(MailableContract $mailable): ?SentMessage
    {
        return $this->mailer->send($this->fill($mailable));
    }

    /**
     * Send a new mailable message instance synchronously.
     */
    public function sendNow(MailableContract $mailable): ?SentMessage
    {
        return $this->mailer->sendNow($this->fill($mailable));
    }

    /**
     * Push the given mailable onto the queue.
     */
    public function queue(MailableContract $mailable): mixed
    {
        if (! $this->mailer instanceof MailQueue) {
            throw new BadMethodCallException('This mailer does not support queueing.');
        }

        return $this->mailer->queue(
            $this->fill($mailable)
        );
    }

    /**
     * Deliver the queued message after (n) seconds.
     */
    public function later(DateInterval|DateTimeInterface|int $delay, MailableContract $mailable): mixed
    {
        if (! $this->mailer instanceof MailQueue) {
            throw new BadMethodCallException('This mailer does not support queueing.');
        }

        return $this->mailer->later(
            $delay,
            $this->fill($mailable)
        );
    }

    /**
     * Populate the mailable with the addresses.
     */
    protected function fill(MailableContract $mailable): MailableContract
    {
        return tap($mailable->to($this->to)
            ->cc($this->cc)
            ->bcc($this->bcc), function (MailableContract $mailable) {
                if ($this->locale) {
                    $mailable->locale($this->locale);
                }
            });
    }
}
