<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Mail;

use Closure;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Mail\Message;
use Hypervel\Mail\PendingMail;
use Hypervel\Mail\SentMessage;

interface Mailer
{
    /**
     * Begin the process of mailing a mailable class instance.
     */
    public function to(mixed $users, ?string $name = null): PendingMail;

    /**
     * Begin the process of mailing a mailable class instance.
     */
    public function cc(mixed $users, ?string $name = null): PendingMail;

    /**
     * Begin the process of mailing a mailable class instance.
     */
    public function bcc(mixed $users, ?string $name = null): PendingMail;

    /**
     * Send a new message with only an HTML part.
     *
     * @param callable-string|(Closure(Message): mixed) $callback
     */
    public function html(string $html, Closure|string $callback): ?SentMessage;

    /**
     * Send a new message with only a raw text part.
     *
     * @param callable-string|(Closure(Message): mixed) $callback
     */
    public function raw(string $text, Closure|string $callback): ?SentMessage;

    /**
     * Send a new message with only a plain part.
     *
     * @param array<string, mixed> $data
     * @param callable-string|(Closure(Message): mixed) $callback
     */
    public function plain(string $view, array $data, Closure|string $callback): ?SentMessage;

    /**
     * Render the given message as a view.
     *
     * @param array{0: null|Closure|Htmlable|string, 1: null|Closure|Htmlable|string}|array{html?: null|Closure|Htmlable|string, text?: null|Closure|Htmlable|string, raw?: null|string}|Closure|string $view
     * @param array<string, mixed> $data
     */
    public function render(array|Closure|string $view, array $data = []): string;

    /**
     * Send a new message using a view.
     *
     * @param array{0: null|Closure|Htmlable|string, 1: null|Closure|Htmlable|string}|array{html?: null|Closure|Htmlable|string, text?: null|Closure|Htmlable|string, raw?: null|string}|Mailable|string $view
     * @param array<string, mixed> $data
     * @param null|callable-string|(Closure(Message): mixed) $callback
     */
    public function send(array|Mailable|string $view, array $data = [], Closure|string|null $callback = null): ?SentMessage;

    /**
     * Send a new message synchronously using a view.
     *
     * @param array{0: null|Closure|Htmlable|string, 1: null|Closure|Htmlable|string}|array{html?: null|Closure|Htmlable|string, text?: null|Closure|Htmlable|string, raw?: null|string}|Mailable|string $mailable
     * @param array<string, mixed> $data
     * @param null|callable-string|(Closure(Message): mixed) $callback
     */
    public function sendNow(array|Mailable|string $mailable, array $data = [], Closure|string|null $callback = null): ?SentMessage;
}
