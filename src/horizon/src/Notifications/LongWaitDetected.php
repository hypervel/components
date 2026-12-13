<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Notifications;

use Hypervel\Bus\Queueable;
use Hypervel\Horizon\Contracts\LongWaitDetectedNotification;
use Hypervel\Horizon\Horizon;
use Hypervel\Notifications\Messages\MailMessage;
use Hypervel\Notifications\Messages\SlackAttachment;
use Hypervel\Notifications\Messages\SlackMessage;
use Hypervel\Notifications\Notification;
use Hypervel\Notifications\Slack\BlockKit\Blocks\SectionBlock;
use Hypervel\Notifications\Slack\SlackMessage as ChannelIdSlackMessage;
use Hypervel\Support\Str;

use function array_filter;
use function hash;
use function is_string;
use function sprintf;

class LongWaitDetected extends Notification implements LongWaitDetectedNotification
{
    use Queueable;

    /**
     * Create a new notification instance.
     *
     * @param string $longWaitConnection the queue connection name
     * @param string $longWaitQueue the queue name
     * @param int $seconds the wait time in seconds
     */
    public function __construct(
        public string $longWaitConnection,
        public string $longWaitQueue,
        public int $seconds
    ) {
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(mixed $notifiable): array
    {
        return array_filter([
            Horizon::$slackWebhookUrl ? 'slack' : null,
            Horizon::$email ? 'mail' : null,
        ]);
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(mixed $notifiable): MailMessage
    {
        return (new MailMessage)
            ->error()
            ->subject(config()->string('horizon.name') . ': Long Queue Wait Detected')
            ->greeting('Oh no! Something needs your attention.')
            ->line(sprintf(
                'The "%s" queue on the "%s" connection has a wait time of %s seconds.',
                $this->longWaitQueue,
                $this->longWaitConnection,
                $this->seconds
            ));
    }

    /**
     * Get the Slack representation of the notification.
     */
    public function toSlack(mixed $notifiable): ChannelIdSlackMessage|SlackMessage
    {
        $fromName = 'Hypervel Horizon';
        $title = 'Long Wait Detected';
        $text = 'Oh no! Something needs your attention.';

        $content = sprintf(
            '[%s] The "%s" queue on the "%s" connection has a wait time of %s seconds.',
            config()->string('horizon.name'),
            $this->longWaitQueue,
            $this->longWaitConnection,
            $this->seconds
        );

        if (! (is_string(Horizon::$slackWebhookUrl)
            && Str::startsWith(Horizon::$slackWebhookUrl, ['http://', 'https://']))
        ) {
            return (new ChannelIdSlackMessage)
                ->username($fromName)
                ->text($text)
                ->headerBlock($title)
                ->sectionBlock(function (SectionBlock $block) use ($content): void {
                    $block->text($content);
                });
        }

        return (new SlackMessage)
            ->from($fromName)
            ->to(Horizon::$slackChannel)
            ->error()
            ->content($text)
            ->attachment(function (SlackAttachment $attachment) use ($title, $content): void {
                $attachment->title($title)
                    ->content($content);
            });
    }

    /**
     * The unique signature of the notification.
     */
    public function signature(): string
    {
        return hash('xxh128', $this->longWaitConnection . $this->longWaitQueue);
    }
}
