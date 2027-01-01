<?php

declare(strict_types=1);

namespace Hypervel\Mail;

use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Mail\Mailable as MailableContract;
use Hypervel\Contracts\Mail\Mailer as MailerContract;
use Hypervel\Contracts\Mail\MailQueue as MailQueueContract;
use Hypervel\Contracts\Queue\Factory as QueueFactory;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\Factory as FactoryContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Mail\Events\MessageSending;
use Hypervel\Mail\Events\MessageSent;
use Hypervel\Mail\Mailables\Address;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\CoroutineCleanup;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\HtmlString;
use Hypervel\Support\Traits\Macroable;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage as SymfonySentMessage;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Throwable;
use UnitEnum;

use function array_key_exists;
use function array_unique;
use function is_null;
use function is_string;
use function preg_match_all;
use function str_replace;
use function value;

class Mailer implements MailerContract, MailQueueContract
{
    use Macroable;

    /**
     * The global from address and name.
     *
     * @var array{address: string, name: null|string}|array{}
     */
    protected array $from = [];

    /**
     * The global reply-to address and name.
     *
     * @var array{address: string, name: null|string}|array{}
     */
    protected array $replyTo = [];

    /**
     * The global return path address.
     *
     * @var array{address: string}|array{}
     */
    protected array $returnPath = [];

    /**
     * The global to address and name.
     *
     * @var array{address: string, name: null|string}|array{}
     */
    protected array $to = [];

    /**
     * The queue factory implementation.
     */
    protected ?QueueFactory $queue = null;

    /**
     * Create a new Mailer instance.
     *
     * @param string $name the name that is configured for the mailer
     * @param FactoryContract $views the view factory instance
     * @param TransportInterface $transport the Symfony Transport instance
     * @param null|Dispatcher $events the event dispatcher instance
     */
    public function __construct(
        protected string $name,
        protected FactoryContract $views,
        protected TransportInterface $transport,
        protected ?Dispatcher $events = null
    ) {
    }

    /**
     * Set the global from address and name.
     *
     * Mutates the shared Mailer's global from; per-request use races
     * across coroutines and applies the change to every subsequent
     * message.
     */
    #[BootOnly(whenShared: true)]
    public function alwaysFrom(string $address, ?string $name = null): void
    {
        $this->from = ['address' => $address, 'name' => $name];
    }

    /**
     * Set the global reply-to address and name.
     *
     * Mutates the shared Mailer's global reply-to; per-request use races
     * across coroutines and applies the change to every subsequent message.
     */
    #[BootOnly(whenShared: true)]
    public function alwaysReplyTo(string $address, ?string $name = null): void
    {
        $this->replyTo = ['address' => $address, 'name' => $name];
    }

    /**
     * Set the global return path address.
     *
     * Mutates the shared Mailer's global return path; per-request use races
     * across coroutines and applies the change to every subsequent message.
     */
    #[BootOnly(whenShared: true)]
    public function alwaysReturnPath(string $address): void
    {
        $this->returnPath = ['address' => $address];
    }

    /**
     * Set the global to address and name.
     *
     * Mutates the shared Mailer's global to; once set, Mailer::send() silently
     * redirects every subsequent email across all coroutines to this address.
     * Per-request use is never safe.
     */
    #[BootOnly(whenShared: true)]
    public function alwaysTo(string $address, ?string $name = null): void
    {
        $this->to = ['address' => $address, 'name' => $name];
    }

    /**
     * Begin the process of mailing a mailable class instance.
     */
    public function to(mixed $users, ?string $name = null): PendingMail
    {
        if (! is_null($name) && is_string($users)) {
            $users = new Address($users, $name);
        }

        return (new PendingMail($this))->to($users);
    }

    /**
     * Begin the process of mailing a mailable class instance.
     */
    public function cc(mixed $users, ?string $name = null): PendingMail
    {
        if (! is_null($name) && is_string($users)) {
            $users = new Address($users, $name);
        }

        return (new PendingMail($this))->cc($users);
    }

    /**
     * Begin the process of mailing a mailable class instance.
     */
    public function bcc(mixed $users, ?string $name = null): PendingMail
    {
        if (! is_null($name) && is_string($users)) {
            $users = new Address($users, $name);
        }

        return (new PendingMail($this))->bcc($users);
    }

    /**
     * Send a new message with only an HTML part.
     */
    public function html(string $html, Closure|string $callback): ?SentMessage
    {
        return $this->send(['html' => new HtmlString($html)], [], $callback);
    }

    /**
     * Send a new message with only a raw text part.
     */
    public function raw(string $text, Closure|string $callback): ?SentMessage
    {
        return $this->send(['raw' => $text], [], $callback);
    }

    /**
     * Send a new message with only a plain part.
     */
    public function plain(string $view, array $data, Closure|string $callback): ?SentMessage
    {
        return $this->send(['text' => $view], $data, $callback);
    }

    /**
     * Render the given message as a view.
     */
    public function render(array|Closure|string $view, array $data = []): string
    {
        // First we need to parse the view, which could either be a string or an array
        // containing both an HTML and plain text versions of the view which should
        // be used when sending an e-mail. We will extract both of them out here.
        [$view, $plain] = $this->parseView($view);

        $data['message'] = $this->createMessage();

        return $this->replaceEmbeddedAttachments(
            // @phpstan-ignore argument.type (a view to render has an HTML or text part)
            $this->renderView($view ?: $plain, $data),
            $data['message']->getSymfonyMessage()->getAttachments()
        );
    }

    /**
     * Replace the embedded image attachments with raw, inline image data for browser rendering.
     *
     * @param array<int, DataPart> $attachments
     */
    protected function replaceEmbeddedAttachments(string $renderedView, array $attachments): string
    {
        if (preg_match_all('/<img.+?src=[\'"]cid:([^\'"]+)[\'"].*?>/is', $renderedView, $matches)) {
            foreach (array_unique($matches[1]) as $image) {
                foreach ($attachments as $attachment) {
                    if ($attachment->getContentId() === $image || $attachment->getFilename() === $image) {
                        $renderedView = str_replace(
                            'cid:' . $image,
                            'data:' . $attachment->getContentType() . ';base64,' . $attachment->bodyToString(),
                            $renderedView
                        );

                        break;
                    }
                }
            }
        }

        return $renderedView;
    }

    /**
     * Send a new message using a view.
     */
    public function send(array|MailableContract|string $view, array $data = [], Closure|string|null $callback = null): ?SentMessage
    {
        if ($view instanceof MailableContract) {
            return $this->sendMailable($view);
        }

        $data['mailer'] = $this->name;

        // Once we have retrieved the view content for the e-mail we will set the body
        // of this message using the HTML type, which will provide a simple wrapper
        // to creating view based emails that are able to receive arrays of data.
        [$view, $plain, $raw] = $this->parseView($view);

        $data['message'] = $message = $this->createMessage();

        $this->addContent($message, $view, $plain, $raw, $data);

        if (! is_null($callback)) {
            $callback($message);
        }

        // If a global "to" address has been set, we will set that address on the mail
        // message. This is primarily useful during local development in which each
        // message should be delivered into a single mail address for inspection.
        if (isset($this->to['address'])) {
            $this->setGlobalToAndRemoveCcAndBcc($message);
        }

        // Next we will determine if the message should be sent. We give the developer
        // one final chance to stop this message and then we will send it to all of
        // its recipients. We will then fire the sent event for the sent message.
        $symfonyMessage = $message->getSymfonyMessage();

        if ($this->shouldSendMessage($symfonyMessage, $data)) {
            $symfonySentMessage = $this->sendSymfonyMessage($symfonyMessage);

            if ($symfonySentMessage) {
                $sentMessage = new SentMessage($symfonySentMessage);

                try {
                    $this->dispatchSentEvent($sentMessage, $data);
                } catch (Throwable $exception) {
                    FailureReporter::reportUnlessCanceled($exception);
                }

                return $sentMessage;
            }
        }

        return null;
    }

    /**
     * Send the given mailable.
     */
    protected function sendMailable(MailableContract $mailable): ?SentMessage
    {
        $mailable = $mailable->mailer($this->name);

        if ($mailable instanceof ShouldQueue) {
            // @phpstan-ignore argument.type (the mail manager sets the queue factory)
            $mailable->queue($this->queue);
            return null;
        }

        return $mailable->send($this);
    }

    /**
     * Send a new message synchronously using a view.
     */
    public function sendNow(array|MailableContract|string $mailable, array $data = [], Closure|string|null $callback = null): ?SentMessage
    {
        return $mailable instanceof MailableContract
            ? $mailable->mailer($this->name)->send($this)
            : $this->send($mailable, $data, $callback);
    }

    /**
     * Parse the given view name or array.
     *
     * @param array{0: null|Closure|Htmlable|string, 1: null|Closure|Htmlable|string}|array{html?: null|Closure|Htmlable|string, text?: null|Closure|Htmlable|string, raw?: null|string}|Closure|string $view
     * @return array{null|Closure|Htmlable|string, null|Closure|Htmlable|string, null|string}
     */
    protected function parseView(array|Closure|string $view): array
    {
        if (is_string($view) || $view instanceof Closure) {
            return [$view, null, null];
        }

        // If the given view is an array with numeric keys, we will just assume that
        // both a "pretty" and "plain" view were provided, so we will return this
        // array as is, since it should contain both views with numerical keys.
        if (array_key_exists(0, $view)) {
            return [$view[0], $view[1], null];
        }

        // If this view is an array but doesn't contain numeric keys, we will assume
        // the views are being explicitly specified and will extract them via the
        // named keys instead, allowing the developers to use one or the other.
        return [
            $view['html'] ?? null,
            $view['text'] ?? null,
            $view['raw'] ?? null,
        ];
    }

    /**
     * Add the content to a given message.
     *
     * @param array<string, mixed> $data
     */
    protected function addContent(Message $message, Closure|Htmlable|string|null $view, Closure|Htmlable|string|null $plain, ?string $raw, array $data = []): void
    {
        if (isset($view)) {
            $message->html($this->renderView($view, $data) ?: ' ');
        }

        if (isset($plain)) {
            $message->text($this->renderView($plain, $data) ?: ' ');
        }

        if (isset($raw)) {
            $message->text($raw);
        }
    }

    /**
     * Render the given view.
     *
     * @param array<string, mixed> $data
     */
    protected function renderView(Closure|Htmlable|string $view, array $data): string
    {
        $view = value($view, $data);

        return $view instanceof Htmlable
            ? $view->toHtml()
            : $this->views->make($view, $data)->render();
    }

    /**
     * Set the global "to" address on the given message.
     */
    protected function setGlobalToAndRemoveCcAndBcc(Message $message): void
    {
        $message->forgetTo();

        // @phpstan-ignore offsetAccess.notFound (this runs only when a global address is set), offsetAccess.notFound (this runs only when a global address is set)
        $message->to($this->to['address'], $this->to['name'], true);

        $message->forgetCc();
        $message->forgetBcc();
    }

    /**
     * Queue a new mail message for sending.
     */
    public function queue(MailableContract $view, UnitEnum|string|null $queue = null): mixed
    {
        if ($queue !== null) {
            // Queueable owns identifier normalization, so it is intentionally absent from the Mailable contract.
            $view->onQueue($queue); // @phpstan-ignore method.notFound (Queueable method outside the Mailable contract)
        }

        // @phpstan-ignore argument.type (the mail manager sets the queue factory)
        return $view->mailer($this->name)->queue($this->queue);
    }

    /**
     * Queue a new mail message for sending on the given queue.
     */
    public function onQueue(UnitEnum|string|null $queue, MailableContract $view): mixed
    {
        return $this->queue($view, $queue);
    }

    /**
     * Queue a new mail message for sending on the given queue.
     *
     * This method didn't match rest of framework's "onQueue" phrasing. Added "onQueue".
     */
    public function queueOn(UnitEnum|string $queue, MailableContract $view): mixed
    {
        return $this->onQueue($queue, $view);
    }

    /**
     * Queue a new mail message for sending after (n) seconds.
     */
    public function later(DateInterval|DateTimeInterface|int $delay, MailableContract $view, UnitEnum|string|null $queue = null): mixed
    {
        if ($queue !== null) {
            // Queueable owns identifier normalization, so it is intentionally absent from the Mailable contract.
            $view->onQueue($queue); // @phpstan-ignore method.notFound (Queueable method outside the Mailable contract)
        }

        // @phpstan-ignore argument.type (the mail manager sets the queue factory)
        return $view->mailer($this->name)->later($delay, $this->queue);
    }

    /**
     * Queue a new mail message for sending after (n) seconds on the given queue.
     */
    public function laterOn(UnitEnum|string $queue, DateInterval|DateTimeInterface|int $delay, MailableContract $view): mixed
    {
        return $this->later($delay, $view, $queue);
    }

    /**
     * Create a new message instance.
     */
    protected function createMessage(): Message
    {
        $message = new Message(new Email);

        // If a global from address has been specified we will set it on every message
        // instance so the developer does not have to repeat themselves every time
        // they create a new message. We'll just go ahead and push this address.
        if (! empty($this->from['address'])) {
            $message->from($this->from['address'], $this->from['name']);
        }

        // When a global reply address was specified we will set this on every message
        // instance so the developer does not have to repeat themselves every time
        // they create a new message. We will just go ahead and push this address.
        if (! empty($this->replyTo['address'])) {
            $message->replyTo($this->replyTo['address'], $this->replyTo['name']);
        }

        if (! empty($this->returnPath['address'])) {
            $message->returnPath($this->returnPath['address']);
        }

        return $message;
    }

    /**
     * Send a Symfony Email instance.
     */
    protected function sendSymfonyMessage(Email $message): ?SymfonySentMessage
    {
        $envelope = Envelope::create($message);

        // Return idle database sessions before waiting for transport capacity and delivery.
        ConnectionResolver::releaseIdleConnections();

        return $this->transport->send($message, $envelope);
    }

    /**
     * Determines if the email can be sent.
     *
     * @param array<string, mixed> $data
     */
    protected function shouldSendMessage(Email $message, array $data = []): bool
    {
        if (! $this->events) {
            return true;
        }

        if (! $this->events->hasListeners(MessageSending::class)) {
            return true;
        }

        $event = new MessageSending($message, $data);
        $this->events->dispatchBefore($event);

        return ! $event->canceled;
    }

    /**
     * Dispatch the message sent event.
     *
     * @param array<string, mixed> $data
     */
    protected function dispatchSentEvent(SentMessage $message, array $data = []): void
    {
        if ($this->events && $this->events->hasListeners(MessageSent::class)) {
            $this->events->dispatch(
                new MessageSent($message, $data)
            );
        }
    }

    /**
     * Get the Symfony Transport instance.
     */
    public function getSymfonyTransport(): TransportInterface
    {
        return $this->transport;
    }

    /**
     * Get the view factory instance.
     */
    public function getViewFactory(): FactoryContract
    {
        return $this->views;
    }

    /**
     * Set the Symfony Transport instance.
     *
     * Replaces the transport on the shared Mailer; per-request use races
     * across coroutines and routes every other coroutine's mail through the
     * swapped transport.
     */
    #[BootOnly(whenShared: true)]
    public function setSymfonyTransport(TransportInterface $transport): void
    {
        if ($this->needsTransportCleanup()) {
            CoroutineCleanup::run(function () use ($transport): void {
                $this->transport = $transport;
            });

            return;
        }

        $this->transport = $transport;
    }

    /**
     * Determine whether dropping the current transport needs a coroutine.
     */
    private function needsTransportCleanup(): bool
    {
        return ! Coroutine::inCoroutine()
            && isset($this->transport) // @phpstan-ignore isset.initializedProperty (test doubles can run the destructor without calling the constructor)
            && CoroutineCleanup::isRegistered($this->transport);
    }

    /**
     * Set the queue manager instance.
     *
     * Replaces the queue factory on the shared Mailer; per-request use races
     * across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setQueue(QueueFactory $queue): static
    {
        $this->queue = $queue;

        return $this;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }

    /**
     * Release our reference without stopping a transport another mailer still uses.
     */
    public function __destruct()
    {
        if ($this->needsTransportCleanup()) {
            CoroutineCleanup::run(function (): void {
                // PHP cannot unset a property with hooks in a subclass.
                $this->transport = new NullTransport;
            });
        }
    }
}
