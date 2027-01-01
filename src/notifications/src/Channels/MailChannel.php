<?php

declare(strict_types=1);

namespace Hypervel\Notifications\Channels;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Mail\Factory as MailFactory;
use Hypervel\Contracts\Mail\Mailable;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Mail\Markdown;
use Hypervel\Mail\Message;
use Hypervel\Mail\SentMessage;
use Hypervel\Mail\TextMessage;
use Hypervel\Notifications\Messages\MailMessage;
use Hypervel\Notifications\Notification;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\HtmlString;
use Hypervel\Support\Str;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;

use function array_merge;
use function class_implements;
use function in_array;
use function is_null;
use function is_numeric;
use function is_string;

class MailChannel
{
    /**
     * Create a new mail channel instance.
     */
    public function __construct(
        protected MailFactory $mailer,
        protected Markdown $markdown
    ) {
    }

    /**
     * Send the given notification.
     */
    public function send(mixed $notifiable, Notification $notification): ?SentMessage
    {
        $message = $notification->toMail($notifiable); // @phpstan-ignore method.notFound (notifications sent through this channel define toMail())

        if (! $notifiable->routeNotificationFor('mail', $notification)
            && ! $message instanceof Mailable
        ) {
            return null;
        }

        if ($message instanceof Mailable) {
            return $message->send($this->mailer);
        }

        return $this->mailer->mailer($message->mailer ?? null)->send(
            $this->buildView($message),
            array_merge($message->data(), $this->additionalMessageData($notification)),
            $this->messageBuilder($notifiable, $notification, $message)
        );
    }

    /**
     * Get the mailer Closure for the message.
     */
    protected function messageBuilder(mixed $notifiable, Notification $notification, MailMessage $message): Closure
    {
        return function ($mailMessage) use ($notifiable, $notification, $message) {
            $this->buildMessage($mailMessage, $notifiable, $notification, $message);
        };
    }

    /**
     * Build the notification's view.
     *
     * @return array{0: null|Closure|Htmlable|string, 1: null|Closure|Htmlable|string}|array{html?: null|Closure|Htmlable|string, text?: null|Closure|Htmlable|string, raw?: null|string}|string
     */
    protected function buildView(MailMessage $message): array|string
    {
        if ($message->view !== null && $message->view !== '' && $message->view !== []) {
            return $message->view;
        }

        return [
            'html' => $this->buildMarkdownHtml($message),
            'text' => $this->buildMarkdownText($message),
        ];
    }

    /**
     * Build the HTML view for a Markdown message.
     */
    protected function buildMarkdownHtml(MailMessage $message): Closure
    {
        return fn ($data) => $this->markdown->render(
            // @phpstan-ignore argument.type (a message without a view has a Markdown template)
            $message->markdown,
            array_merge($data, $message->data()),
            theme: $this->markdownTheme($message)
        );
    }

    /**
     * Build the text view for a Markdown message.
     */
    protected function buildMarkdownText(MailMessage $message): Closure
    {
        return function (array $data) use ($message): HtmlString {
            if (isset($data['message'])) {
                $data = array_merge($data, [
                    'message' => new TextMessage($data['message']),
                ]);
            }

            return $this->markdown->renderText(
                // @phpstan-ignore argument.type (a message without a view has a Markdown template)
                $message->markdown,
                array_merge($data, $message->data()),
            );
        };
    }

    /**
     * Resolve the Markdown theme for the notification.
     */
    protected function markdownTheme(MailMessage $message): string
    {
        $config = Container::getInstance()
            ->make('config');

        return $message->theme ?? $config->string('mail.markdown.theme', 'default');
    }

    /**
     * Get additional meta-data to pass along with the view data.
     *
     * @return array<string, mixed>
     */
    protected function additionalMessageData(Notification $notification): array
    {
        return [
            '__hypervel_notification_id' => $notification->id,
            '__hypervel_notification' => $notification::class,
            '__hypervel_notification_queued' => in_array(
                ShouldQueue::class,
                class_implements($notification),
                true,
            ),
        ];
    }

    /**
     * Build the mail message.
     */
    protected function buildMessage(Message $mailMessage, mixed $notifiable, Notification $notification, MailMessage $message): void
    {
        $this->addressMessage($mailMessage, $notifiable, $notification, $message);

        $mailMessage->subject($message->subject !== null && $message->subject !== ''
            ? $message->subject
            : Str::title(Str::snake(class_basename($notification), ' ')));

        $this->addAttachments($mailMessage, $message);

        if (! is_null($message->priority)) {
            $mailMessage->priority($message->priority);
        }

        if ($message->tags) {
            foreach ($message->tags as $tag) {
                $mailMessage->getHeaders()->add(new TagHeader($tag));
            }
        }

        if ($message->metadata) {
            foreach ($message->metadata as $key => $value) {
                $mailMessage->getHeaders()->add(new MetadataHeader($key, (string) $value));
            }
        }

        $this->runCallbacks($mailMessage, $message);
    }

    /**
     * Address the mail message.
     */
    protected function addressMessage(Message $mailMessage, mixed $notifiable, Notification $notification, MailMessage $message): void
    {
        $this->addSender($mailMessage, $message);

        $mailMessage->to($this->getRecipients($notifiable, $notification, $message));

        if (! empty($message->cc)) {
            foreach ($message->cc as $cc) {
                $mailMessage->cc($cc[0], Arr::get($cc, 1));
            }
        }

        if (! empty($message->bcc)) {
            foreach ($message->bcc as $bcc) {
                $mailMessage->bcc($bcc[0], Arr::get($bcc, 1));
            }
        }
    }

    /**
     * Add the "from" and "reply to" addresses to the message.
     */
    protected function addSender(Message $mailMessage, MailMessage $message): void
    {
        if (! empty($message->from)) {
            $mailMessage->from($message->from[0], Arr::get($message->from, 1));
        }

        if (! empty($message->replyTo)) {
            foreach ($message->replyTo as $replyTo) {
                $mailMessage->replyTo($replyTo[0], Arr::get($replyTo, 1));
            }
        }
    }

    /**
     * Get the recipients of the given message.
     *
     * @return array<array-key, mixed>
     */
    protected function getRecipients(mixed $notifiable, Notification $notification, MailMessage $message): array
    {
        if (is_string($recipients = $notifiable->routeNotificationFor('mail', $notification))) {
            $recipients = [$recipients];
        }

        return (new Collection($recipients))
            ->mapWithKeys(function (mixed $recipient, int|string $email): array {
                return is_numeric($email)
                    ? [$email => (is_string($recipient) ? $recipient : $recipient->email)]
                    : [$email => $recipient];
            })
            ->all();
    }

    /**
     * Add the attachments to the message.
     */
    protected function addAttachments(Message $mailMessage, MailMessage $message): void
    {
        foreach ($message->attachments as $attachment) {
            $mailMessage->attach($attachment['file'], $attachment['options']);
        }

        foreach ($message->rawAttachments as $attachment) {
            $mailMessage->attachData($attachment['data'], $attachment['name'], $attachment['options']);
        }
    }

    /**
     * Run the callbacks for the message.
     *
     * @return $this
     */
    protected function runCallbacks(Message $mailMessage, MailMessage $message): static
    {
        foreach ($message->callbacks as $callback) {
            $callback($mailMessage->getSymfonyMessage());
        }

        return $this;
    }
}
