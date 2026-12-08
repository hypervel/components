<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Mail;

use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Queue\Factory as QueueFactory;
use Hypervel\Mail\SentMessage;

interface Mailable
{
    /**
     * Send the message using the given mailer.
     */
    public function send(Factory|Mailer $mailer): ?SentMessage;

    /**
     * Queue the given message.
     */
    public function queue(QueueFactory $queue): mixed;

    /**
     * Deliver the queued message after (n) seconds.
     */
    public function later(DateInterval|DateTimeInterface|int $delay, QueueFactory $queue): mixed;

    /**
     * Set the recipients of the message.
     *
     * @param array<array-key, mixed>|object|string $address
     * @return $this
     */
    public function cc(array|object|string $address, ?string $name = null): static;

    /**
     * Set the recipients of the message.
     *
     * @param array<array-key, mixed>|object|string $address
     * @return $this
     */
    public function bcc(array|object|string $address, ?string $name = null): static;

    /**
     * Set the recipients of the message.
     *
     * @param array<array-key, mixed>|object|string $address
     * @return $this
     */
    public function to(array|object|string $address, ?string $name = null): static;

    /**
     * Set the locale of the message.
     *
     * @return $this
     */
    public function locale(?string $locale): static;

    /**
     * Set the name of the mailer that should be used to send the message.
     *
     * @return $this
     */
    public function mailer(?string $mailer): static;
}
