<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Notifications\AnonymousNotifiable;
use Hypervel\Notifications\Events\NotificationSent;
use Hypervel\Telescope\ExtractTags;
use Hypervel\Telescope\FormatModel;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;

use function array_map;
use function array_merge;
use function class_implements;
use function get_class;
use function implode;
use function in_array;
use function is_array;

class NotificationWatcher extends Watcher
{
    /**
     * Register the watcher.
     */
    public function register(Application $app): void
    {
        $app->make(Dispatcher::class)
            ->listen(NotificationSent::class, [$this, 'recordNotification']);
    }

    /**
     * Record a new notification message was sent.
     */
    public function recordNotification(NotificationSent $event): void
    {
        if (! Telescope::isRecording()) {
            return;
        }

        Telescope::recordNotification(IncomingEntry::make([
            'notification' => get_class($event->notification),
            'queued' => in_array(ShouldQueue::class, class_implements($event->notification)),
            'notifiable' => $this->formatNotifiable($event->notifiable),
            'channel' => $event->channel,
            'response' => self::maskPayload($event->response),
        ])->tags($this->tags($event)));
    }

    /**
     * Extract the tags for the given event.
     *
     * @return array<array-key, string>
     */
    private function tags(NotificationSent $event): array
    {
        return array_merge([
            $this->formatNotifiable($event->notifiable),
        ], ExtractTags::from($event->notification));
    }

    /**
     * Format the given notifiable into a tag.
     */
    private function formatNotifiable(mixed $notifiable): string
    {
        if ($notifiable instanceof Model) {
            return FormatModel::given($notifiable);
        }
        if ($notifiable instanceof AnonymousNotifiable) {
            $routes = array_map(function ($route) {
                return is_array($route) ? implode(',', $route) : $route;
            }, $notifiable->routes);

            return 'Anonymous:' . implode(',', $routes);
        }

        return $notifiable::class;
    }
}
