<?php

declare(strict_types=1);

namespace ModelEvents;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Testing\Fakes\EventFake;

function inspect(Model $model, Dispatcher $events, EventFake $fake): void
{
    $model->saveOrFail();
    $model->updateOrFail();
    $model->deleteOrFail();
    $events->until('before');
    Event::until('before');
    Event::defer(fn () => null);
    $events->isDeferring();
    $events->push('after');
    $fake->flush('after');
    Event::forgetPushed();
    Event::dispatch('before', [], true);
    event('before', [], true);
    $fake->dispatch('before', [], true);
    $fake->dispatchBefore('before', [], true);
    event('after', []);
}

namespace OtherEvents;

function event(string $name, array $payload, bool $wait): void
{
}

event('before', [], true);
