<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Notifications\AnonymousNotifiable;
use Hypervel\Notifications\Events\NotificationSent;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;

use function array_keys;
use function class_implements;
use function get_class;
use function implode;
use function in_array;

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

        $notifiable = $event->notifiable;
        $label = match (true) {
            $notifiable instanceof Model => $this->redactor->model($notifiable),
            $notifiable instanceof AnonymousNotifiable => 'Anonymous:' . implode(',', array_keys($notifiable->routes)),
            default => $notifiable::class,
        };

        Telescope::recordNotification(IncomingEntry::make([
            'notification' => get_class($event->notification),
            'queued' => in_array(ShouldQueue::class, class_implements($event->notification)),
            'notifiable' => $label,
            'channel' => $event->channel,
            'response' => $this->redactor->snapshot($event->response),
        ])->tags([$label, ...$this->extractTags->from($event->notification)]));
    }
}
