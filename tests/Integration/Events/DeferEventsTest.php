<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Events\DeferEventsTest;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\TestCase;

class DeferEventsTest extends TestCase
{
    public function testDeferEvents(): void
    {
        unset($_SERVER['__event.test']);

        Event::listen('foo', function ($foo) {
            $_SERVER['__event.test'] = $foo;
        });

        $response = Event::defer(function () {
            Event::dispatch('foo', ['bar']);

            $this->assertArrayNotHasKey('__event.test', $_SERVER);

            return 'callback_result';
        });

        $this->assertSame('callback_result', $response);
        $this->assertSame('bar', $_SERVER['__event.test']);
    }

    public function testDeferModelEvents(): void
    {
        $_SERVER['__model_event.test'] = [];

        TestModel::saved(function () {
            $_SERVER['__model_event.test'][] = 'saved';
        });

        $response = Event::defer(function () {
            $model = new TestModel;
            $model->fireModelEvent('saved', false);

            $this->assertSame([], $_SERVER['__model_event.test']);

            return 'model_event_response';
        });

        $this->assertSame('model_event_response', $response);
        $this->assertContains('saved', $_SERVER['__model_event.test']);
    }

    public function testDeferMultipleModelEvents(): void
    {
        $_SERVER['__model_events'] = [];

        TestModel::saved(function () {
            $_SERVER['__model_events'][] = 'saved:TestModel';
        });

        AnotherTestModel::created(function () {
            $_SERVER['__model_events'][] = 'created:AnotherTestModel';
        });

        $response = Event::defer(function () {
            $model1 = new TestModel;
            $model1->fireModelEvent('saved', false);

            $model2 = new AnotherTestModel;
            $model2->fireModelEvent('created', false);

            // Events should not have fired yet
            $this->assertSame([], $_SERVER['__model_events']);

            return 'multiple_models_response';
        });

        $this->assertSame('multiple_models_response', $response);
        $this->assertSame(['saved:TestModel', 'created:AnotherTestModel'], $_SERVER['__model_events']);
    }

    public function testDeferSpecificModelEvents(): void
    {
        $_SERVER['__model_events'] = [];

        TestModel::creating(function () {
            $_SERVER['__model_events'][] = 'creating';
        });

        TestModel::saved(function () {
            $_SERVER['__model_events'][] = 'saved';
        });

        $response = Event::defer(function () {
            $model = new TestModel;
            $model->fireModelEvent('creating', true);
            $model->fireModelEvent('saved', false);

            $this->assertSame(['creating'], $_SERVER['__model_events']);

            return 'specific_model_defer_result';
        }, ['eloquent.creating: ' . TestModel::class, 'eloquent.saved: ' . TestModel::class]);

        $this->assertSame('specific_model_defer_result', $response);
        $this->assertSame(['creating', 'saved'], $_SERVER['__model_events']);
    }
}

class TestModel extends Model
{
    public function fireModelEvent(string $event, bool $before): void
    {
        parent::fireModelEvent($event, $before);
    }
}

class AnotherTestModel extends Model
{
    public function fireModelEvent(string $event, bool $before): void
    {
        parent::fireModelEvent($event, $before);
    }
}

class DeferTestEvent
{
}

class AnotherDeferTestEvent
{
}
