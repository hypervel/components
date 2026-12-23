<?php

declare(strict_types=1);

namespace Hypervel\Support\Testing\Fakes;

use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Mail\Factory;
use Hypervel\Contracts\Mail\Mailable;
use Hypervel\Contracts\Mail\Mailer;
use Hypervel\Contracts\Mail\MailQueue;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Mail\Mailables\Address;
use Hypervel\Mail\MailManager;
use Hypervel\Mail\PendingMail;
use Hypervel\Mail\SentMessage;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\ForwardsCalls;
use Hypervel\Support\Traits\ReflectsClosures;
use PHPUnit\Framework\Assert as PHPUnit;
use UnitEnum;

use function count;
use function Hypervel\Support\enum_value;
use function is_array;
use function is_callable;
use function is_int;
use function is_null;
use function is_string;
use function sprintf;

class MailFake implements Factory, Fake, Mailer, MailQueue
{
    use Conditionable;
    use ForwardsCalls;
    use ReflectsClosures;

    /**
     * The mailer currently being used to send a message.
     */
    protected ?string $currentMailer = null;

    /**
     * All of the mailables that have been sent.
     *
     * @var list<Mailable>
     */
    protected array $mailables = [];

    /**
     * All of the mailables that have been queued.
     *
     * @var list<Mailable>
     */
    protected array $queuedMailables = [];

    /**
     * Create a new mail fake.
     */
    public function __construct(
        public MailManager $manager
    ) {
    }

    /**
     * Assert if a mailable was sent based on a truth-test callback.
     *
     * @param null|array<array-key, string>|callable|int|string $callback
     */
    public function assertSent(Closure|string $mailable, array|callable|int|string|null $callback = null): void
    {
        [$mailable, $callback] = $this->prepareMailableAndCallback($mailable, $callback);

        if (is_int($callback)) {
            $this->assertSentTimes($mailable, $callback);
            return;
        }

        $suggestion = count($this->queuedMailables) ? ' Did you mean to use assertQueued() instead?' : '';

        if ($this->isRecipientAssertion($callback)) {
            foreach (Arr::wrap($callback) as $address) {
                $callback = fn ($mail) => $mail->hasTo($address);

                PHPUnit::assertTrue(
                    $this->sent($mailable, $callback)->isNotEmpty(),
                    "The expected [{$mailable}] mailable was not sent to address [{$address}]." . $suggestion
                );
            }

            return;
        }

        PHPUnit::assertTrue(
            $this->sent($mailable, $callback)->isNotEmpty(),
            "The expected [{$mailable}] mailable was not sent." . $suggestion
        );
    }

    /**
     * Assert if a mailable was sent a number of times.
     */
    public function assertSentTimes(string $mailable, int $times = 1): void
    {
        $count = $this->sent($mailable)->count();

        PHPUnit::assertSame(
            $times,
            $count,
            sprintf(
                "The expected [{$mailable}] mailable was sent {$count} %s instead of {$times} %s.",
                Str::plural('time', $count),
                Str::plural('time', $times)
            )
        );
    }

    /**
     * Assert if a mailable was sent exactly once.
     */
    public function assertSentOnce(string $mailable): void
    {
        $this->assertSentTimes($mailable, 1);
    }

    /**
     * Determine if a mailable was not sent or queued to be sent based on a truth-test callback.
     */
    public function assertNotOutgoing(Closure|string $mailable, ?callable $callback = null): void
    {
        $this->assertNotSent($mailable, $callback);
        $this->assertNotQueued($mailable, $callback);
    }

    /**
     * Determine if a mailable was not sent based on a truth-test callback.
     *
     * @param null|array<array-key, string>|callable|string $callback
     */
    public function assertNotSent(Closure|string $mailable, array|callable|string|null $callback = null): void
    {
        [$mailable, $callback] = $this->prepareMailableAndCallback($mailable, $callback);

        if ($this->isRecipientAssertion($callback)) {
            foreach (Arr::wrap($callback) as $address) {
                $callback = fn ($mail) => $mail->hasTo($address);

                PHPUnit::assertCount(
                    0,
                    $this->sent($mailable, $callback),
                    "The unexpected [{$mailable}] mailable was sent to address [{$address}]."
                );
            }

            return;
        }

        PHPUnit::assertCount(
            0,
            $this->sent($mailable, $callback),
            "The unexpected [{$mailable}] mailable was sent."
        );
    }

    /**
     * Assert that no mailables were sent or queued to be sent.
     */
    public function assertNothingOutgoing(): void
    {
        $this->assertNothingSent();
        $this->assertNothingQueued();
    }

    /**
     * Assert that no mailables were sent.
     */
    public function assertNothingSent(): void
    {
        $mailableNames = (new Collection($this->mailables))->map(
            fn ($mailable) => $mailable::class
        )->join("\n- ");

        PHPUnit::assertEmpty($this->mailables, "The following mailables were sent unexpectedly:\n\n- {$mailableNames}\n");
    }

    /**
     * Assert if a mailable was queued based on a truth-test callback.
     *
     * @param null|array<array-key, string>|callable|int|string $callback
     */
    public function assertQueued(Closure|string $mailable, array|callable|int|string|null $callback = null): void
    {
        [$mailable, $callback] = $this->prepareMailableAndCallback($mailable, $callback);

        if (is_int($callback)) {
            $this->assertQueuedTimes($mailable, $callback);
            return;
        }

        if ($this->isRecipientAssertion($callback)) {
            foreach (Arr::wrap($callback) as $address) {
                $callback = fn ($mail) => $mail->hasTo($address);

                PHPUnit::assertTrue(
                    $this->queued($mailable, $callback)->isNotEmpty(),
                    "The expected [{$mailable}] mailable was not queued to address [{$address}]."
                );
            }

            return;
        }

        PHPUnit::assertTrue(
            $this->queued($mailable, $callback)->isNotEmpty(),
            "The expected [{$mailable}] mailable was not queued."
        );
    }

    /**
     * Assert if a mailable was queued a number of times.
     */
    public function assertQueuedTimes(string $mailable, int $times = 1): void
    {
        $count = $this->queued($mailable)->count();

        PHPUnit::assertSame(
            $times,
            $count,
            sprintf(
                "The expected [{$mailable}] mailable was queued {$count} %s instead of {$times} %s.",
                Str::plural('time', $count),
                Str::plural('time', $times)
            )
        );
    }

    /**
     * Assert if a mailable was queued exactly once.
     */
    public function assertQueuedOnce(string $mailable): void
    {
        $this->assertQueuedTimes($mailable, 1);
    }

    /**
     * Determine if a mailable was not queued based on a truth-test callback.
     *
     * @param null|array<array-key, string>|callable|string $callback
     */
    public function assertNotQueued(Closure|string $mailable, array|callable|string|null $callback = null): void
    {
        [$mailable, $callback] = $this->prepareMailableAndCallback($mailable, $callback);

        if ($this->isRecipientAssertion($callback)) {
            foreach (Arr::wrap($callback) as $address) {
                $callback = fn ($mail) => $mail->hasTo($address);

                PHPUnit::assertCount(
                    0,
                    $this->queued($mailable, $callback),
                    "The unexpected [{$mailable}] mailable was queued to address [{$address}]."
                );
            }

            return;
        }

        PHPUnit::assertCount(
            0,
            $this->queued($mailable, $callback),
            "The unexpected [{$mailable}] mailable was queued."
        );
    }

    /**
     * Assert that no mailables were queued.
     */
    public function assertNothingQueued(): void
    {
        $mailableNames = (new Collection($this->queuedMailables))->map(
            fn ($mailable) => $mailable::class
        )->join("\n- ");

        PHPUnit::assertEmpty($this->queuedMailables, "The following mailables were queued unexpectedly:\n\n- {$mailableNames}\n");
    }

    /**
     * Assert the total number of mailables that were sent.
     */
    public function assertSentCount(int $count): void
    {
        $total = (new Collection($this->mailables))->count();

        PHPUnit::assertSame(
            $count,
            $total,
            "The total number of mailables sent was {$total} instead of {$count}."
        );
    }

    /**
     * Assert the total number of mailables that were queued.
     */
    public function assertQueuedCount(int $count): void
    {
        $total = (new Collection($this->queuedMailables))->count();

        PHPUnit::assertSame(
            $count,
            $total,
            "The total number of mailables queued was {$total} instead of {$count}."
        );
    }

    /**
     * Assert the total number of mailables that were sent or queued.
     */
    public function assertOutgoingCount(int $count): void
    {
        $total = (new Collection($this->mailables))
            ->concat($this->queuedMailables)
            ->count();

        PHPUnit::assertSame(
            $count,
            $total,
            "The total number of outgoing mailables was {$total} instead of {$count}."
        );
    }

    /**
     * Get all of the mailables matching a truth-test callback.
     *
     * @return Collection<int, Mailable>
     */
    public function sent(Closure|string $mailable, ?callable $callback = null): Collection
    {
        [$mailable, $callback] = $this->prepareMailableAndCallback($mailable, $callback);

        if (! $this->hasSent($mailable)) {
            return new Collection;
        }

        $callback = $callback ?: fn () => true;

        return $this->mailablesOf($mailable)->filter(fn ($mailable) => $callback($mailable));
    }

    /**
     * Determine if the given mailable has been sent.
     */
    public function hasSent(string $mailable): bool
    {
        return $this->mailablesOf($mailable)->isNotEmpty();
    }

    /**
     * Get all of the queued mailables matching a truth-test callback.
     *
     * @return Collection<int, Mailable>
     */
    public function queued(Closure|string $mailable, ?callable $callback = null): Collection
    {
        [$mailable, $callback] = $this->prepareMailableAndCallback($mailable, $callback);

        if (! $this->hasQueued($mailable)) {
            return new Collection;
        }

        $callback = $callback ?: fn () => true;

        return $this->queuedMailablesOf($mailable)->filter(fn ($mailable) => $callback($mailable));
    }

    /**
     * Determine if the given mailable has been queued.
     */
    public function hasQueued(string $mailable): bool
    {
        return $this->queuedMailablesOf($mailable)->isNotEmpty();
    }

    /**
     * Get all of the mailed mailables for a given type.
     *
     * @return Collection<int, Mailable>
     */
    protected function mailablesOf(string $type): Collection
    {
        return (new Collection($this->mailables))->filter(fn ($mailable) => $mailable instanceof $type);
    }

    /**
     * Get all of the mailed mailables for a given type.
     *
     * @return Collection<int, Mailable>
     */
    protected function queuedMailablesOf(string $type): Collection
    {
        return (new Collection($this->queuedMailables))->filter(fn ($mailable) => $mailable instanceof $type);
    }

    /**
     * Get a mailer instance by name.
     */
    public function mailer(UnitEnum|string|null $name = null): Mailer
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $this->currentMailer = $name === '' ? null : $name;

        return $this;
    }

    /**
     * Get a mailer driver instance.
     */
    public function driver(UnitEnum|string|null $driver = null): Mailer
    {
        return $this->mailer($driver);
    }

    /**
     * Begin the process of mailing a mailable class instance.
     */
    public function to(mixed $users, ?string $name = null): PendingMail
    {
        if (! is_null($name) && is_string($users)) {
            $users = new Address($users, $name);
        }

        return $this->createPendingMail()->to($users);
    }

    /**
     * Begin the process of mailing a mailable class instance.
     */
    public function cc(mixed $users, ?string $name = null): PendingMail
    {
        if (! is_null($name) && is_string($users)) {
            $users = new Address($users, $name);
        }

        return $this->createPendingMail()->cc($users);
    }

    /**
     * Begin the process of mailing a mailable class instance.
     */
    public function bcc(mixed $users, ?string $name = null): PendingMail
    {
        if (! is_null($name) && is_string($users)) {
            $users = new Address($users, $name);
        }

        return $this->createPendingMail()->bcc($users);
    }

    /**
     * Send a new message with only an HTML part.
     */
    public function html(string $html, Closure|string $callback): ?SentMessage
    {
        $this->pullCurrentMailer();

        return null;
    }

    /**
     * Send a new message with only a raw text part.
     */
    public function raw(string $text, Closure|string $callback): ?SentMessage
    {
        $this->pullCurrentMailer();

        return null;
    }

    /**
     * Send a new message with only a plain part.
     */
    public function plain(string $view, array $data, Closure|string $callback): ?SentMessage
    {
        $this->pullCurrentMailer();

        return null;
    }

    /**
     * Render the given message as a view.
     */
    public function render(array|Closure|string $view, array $data = []): string
    {
        return $this->manager->mailer($this->pullCurrentMailer())->render($view, $data);
    }

    /**
     * Send a new message using a view.
     */
    public function send(array|Mailable|string $view, array $data = [], Closure|string|null $callback = null): ?SentMessage
    {
        $this->sendMail($view, $view instanceof ShouldQueue);

        return null;
    }

    /**
     * Send a new message synchronously using a view.
     */
    public function sendNow(array|Mailable|string $mailable, array $data = [], Closure|string|null $callback = null): ?SentMessage
    {
        $this->sendMail($mailable, false);

        return null;
    }

    /**
     * Send a new message using a view.
     *
     * @param array<array-key, null|Closure|Htmlable|string>|Mailable|string $view
     */
    protected function sendMail(array|Mailable|string $view, bool $shouldQueue = false): mixed
    {
        if ($shouldQueue && $view instanceof Mailable) {
            return $this->queue($view);
        }

        $mailer = $this->pullCurrentMailer();

        if (! $view instanceof Mailable) {
            return null;
        }

        $view->mailer($mailer);

        $this->mailables[] = $view;

        return null;
    }

    /**
     * Queue a new message for sending.
     */
    public function queue(Mailable $view, UnitEnum|string|null $queue = null): mixed
    {
        $mailer = $this->pullCurrentMailer();

        $view->mailer($mailer);

        if ($queue !== null) {
            // Queueable owns identifier normalization, so it is intentionally absent from the Mailable contract.
            $view->onQueue($queue); // @phpstan-ignore method.notFound (Queueable method outside the Mailable contract)
        }

        $this->queuedMailables[] = $view;

        return null;
    }

    /**
     * Queue a new e-mail message for sending after (n) seconds.
     */
    public function later(DateInterval|DateTimeInterface|int $delay, Mailable $view, UnitEnum|string|null $queue = null): mixed
    {
        return $this->queue($view, $queue);
    }

    /**
     * Queue a new mail message for sending on the given queue.
     */
    public function onQueue(UnitEnum|string|null $queue, Mailable $view): mixed
    {
        return $this->queue($view, $queue);
    }

    /**
     * Queue a new mail message for sending on the given queue.
     */
    public function queueOn(UnitEnum|string $queue, Mailable $view): mixed
    {
        return $this->onQueue($queue, $view);
    }

    /**
     * Queue a new mail message for sending after (n) seconds on the given queue.
     */
    public function laterOn(UnitEnum|string $queue, DateInterval|DateTimeInterface|int $delay, Mailable $view): mixed
    {
        return $this->later($delay, $view, $queue);
    }

    /**
     * Infer mailable class using reflection if a typehinted closure is passed to assertion.
     *
     * @template TCallback of array<array-key, string>|callable|int|string|null
     *
     * @param TCallback $callback
     * @return array{string, Closure|TCallback}
     */
    protected function prepareMailableAndCallback(Closure|string $mailable, array|callable|int|string|null $callback): array
    {
        if ($mailable instanceof Closure) {
            return [$this->firstClosureParameterType($mailable), $mailable];
        }

        return [$mailable, $callback];
    }

    /**
     * Determine if the assertion specifies recipients, allowing callable arrays as predicates.
     *
     * @param null|array<array-key, string>|callable|string $callback
     * @phpstan-assert-if-true =string|array<array-key, string> $callback
     * @phpstan-assert-if-false =null|callable $callback
     */
    private function isRecipientAssertion(array|callable|string|null $callback): bool
    {
        return is_string($callback) || (is_array($callback) && ! is_callable($callback));
    }

    /**
     * Create a pending mail fake capturing any explicit mailer selection.
     */
    protected function createPendingMail(): PendingMailFake
    {
        $mailer = $this->currentMailer;
        $this->currentMailer = null;

        return new PendingMailFake($this, $mailer);
    }

    /**
     * Get and clear the mailer for the current operation.
     */
    protected function pullCurrentMailer(): string
    {
        $mailer = $this->currentMailer ?? $this->manager->getDefaultDriver();
        $this->currentMailer = null;

        return $mailer;
    }

    /**
     * Forget all of the resolved mailer instances.
     *
     * @return $this
     */
    public function forgetMailers(): static
    {
        $this->currentMailer = null;

        return $this;
    }

    /**
     * Handle dynamic method calls to the mailer.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->forwardCallTo($this->manager, $method, $parameters);
    }
}
