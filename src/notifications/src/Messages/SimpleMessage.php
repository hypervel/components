<?php

declare(strict_types=1);

namespace Hypervel\Notifications\Messages;

use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Notifications\Action;

use function array_map;
use function explode;
use function implode;
use function is_array;
use function str_replace;

class SimpleMessage
{
    /**
     * The "level" of the notification (info, success, error).
     */
    public string $level = 'info';

    /**
     * The subject of the notification.
     */
    public ?string $subject = null;

    /**
     * The notification's greeting.
     */
    public ?string $greeting = null;

    /**
     * The notification's salutation.
     */
    public ?string $salutation = null;

    /**
     * The "intro" lines of the notification.
     *
     * @var array<int, Htmlable|string>
     */
    public array $introLines = [];

    /**
     * The "outro" lines of the notification.
     *
     * @var array<int, Htmlable|string>
     */
    public array $outroLines = [];

    /**
     * The text / label for the action.
     */
    public ?string $actionText = null;

    /**
     * The action URL.
     */
    public ?string $actionUrl = null;

    /**
     * The name of the mailer that should send the notification.
     */
    public ?string $mailer = null;

    /**
     * Indicate that the notification gives information about a successful operation.
     *
     * @return $this
     */
    public function success(): static
    {
        $this->level = 'success';

        return $this;
    }

    /**
     * Indicate that the notification gives information about an error.
     *
     * @return $this
     */
    public function error(): static
    {
        $this->level = 'error';

        return $this;
    }

    /**
     * Set the "level" of the notification (success, error, etc.).
     *
     * @return $this
     */
    public function level(string $level): static
    {
        $this->level = $level;

        return $this;
    }

    /**
     * Set the subject of the notification.
     *
     * @return $this
     */
    public function subject(string $subject): static
    {
        $this->subject = $subject;

        return $this;
    }

    /**
     * Set the greeting of the notification.
     *
     * @return $this
     */
    public function greeting(string $greeting): static
    {
        $this->greeting = $greeting;

        return $this;
    }

    /**
     * Set the salutation of the notification.
     *
     * @return $this
     */
    public function salutation(string $salutation): static
    {
        $this->salutation = $salutation;

        return $this;
    }

    /**
     * Add a line of text to the notification.
     *
     * @return $this
     */
    public function line(mixed $line): static
    {
        return $this->with($line);
    }

    /**
     * Add a line of text to the notification if the given condition is true.
     *
     * @return $this
     */
    public function lineIf(bool $boolean, mixed $line): static
    {
        if ($boolean) {
            return $this->line($line);
        }

        return $this;
    }

    /**
     * Add lines of text to the notification.
     *
     * @param iterable<mixed, mixed> $lines
     * @return $this
     */
    public function lines(iterable $lines): static
    {
        foreach ($lines as $line) {
            $this->line($line);
        }

        return $this;
    }

    /**
     * Add lines of text to the notification if the given condition is true.
     *
     * @param iterable<mixed, mixed> $lines
     * @return $this
     */
    public function linesIf(bool $boolean, iterable $lines): static
    {
        if ($boolean) {
            return $this->lines($lines);
        }

        return $this;
    }

    /**
     * Add a line of text to the notification.
     *
     * @return $this
     */
    public function with(mixed $line): static
    {
        if ($line instanceof Action) {
            $this->action($line->text, $line->url);
        } elseif (! $this->actionText) {
            $this->introLines[] = $this->formatLine($line);
        } else {
            $this->outroLines[] = $this->formatLine($line);
        }

        return $this;
    }

    /**
     * Format the given line of text.
     *
     * @param null|array<int, string>|Htmlable|string $line
     */
    protected function formatLine(array|Htmlable|string|null $line): Htmlable|string
    {
        if ($line instanceof Htmlable) {
            return $line;
        }

        if (is_array($line)) {
            return implode(' ', array_map(trim(...), $line));
        }

        return \trim(implode(' ', array_map(trim(...), explode("\n", str_replace(["\r\n", "\r"], "\n", $line ?? '')))));
    }

    /**
     * Configure the "call to action" button.
     *
     * @return $this
     */
    public function action(string $text, string $url): static
    {
        $this->actionText = $text;
        $this->actionUrl = $url;

        return $this;
    }

    /**
     * Set the name of the mailer that should send the notification.
     *
     * @return $this
     */
    public function mailer(string $mailer): static
    {
        $this->mailer = $mailer;

        return $this;
    }

    /**
     * Get an array representation of the message.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'level' => $this->level,
            'subject' => $this->subject,
            'greeting' => $this->greeting,
            'salutation' => $this->salutation,
            'introLines' => $this->introLines,
            'outroLines' => $this->outroLines,
            'actionText' => $this->actionText,
            'actionUrl' => $this->actionUrl,
            'displayableActionUrl' => str_replace(['mailto:', 'tel:'], '', $this->actionUrl ?? ''),
        ];
    }
}
