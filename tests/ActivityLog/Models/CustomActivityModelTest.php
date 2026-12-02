<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\ActivityLog\Exceptions\InvalidConfiguration;
use Hypervel\Tests\ActivityLog\TestCase;
use InvalidArgumentException;

class CustomActivityModelTest extends TestCase
{
    protected string $activityDescription = 'My activity';

    public function testCanLogActivityUsingACustomModel(): void
    {
        config()->set('activity-log.activity_model', Activity::class);

        $activity = activity()->log($this->activityDescription);

        $this->assertNotNull($activity);
        $this->assertSame($this->activityDescription, $activity->description);
        $this->assertInstanceOf(Activity::class, $activity);
    }

    public function testRejectsANullModelConfiguration(): void
    {
        config()->set('activity-log.activity_model', null);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Configuration value for key [activity-log.activity_model] must be a string, NULL given.',
        );

        activity()->log($this->activityDescription);
    }

    public function testThrowsAnExceptionWhenModelDoesNotImplementActivity(): void
    {
        config()->set('activity-log.activity_model', InvalidActivity::class);

        $this->expectException(InvalidConfiguration::class);

        activity()->log($this->activityDescription);
    }

    public function testThrowsAnExceptionWhenModelDoesNotExtendModel(): void
    {
        config()->set('activity-log.activity_model', AnotherInvalidActivity::class);

        $this->expectException(InvalidConfiguration::class);

        activity()->log($this->activityDescription);
    }

    public function testStoresChangesAndPropertiesSeparately(): void
    {
        config()->set('activity-log.activity_model', Activity::class);

        $changes = [
            'attributes' => [
                'name' => 'my name',
                'text' => null,
            ],
        ];

        $properties = ['key' => 'value'];

        $activity = activity()
            ->withChanges($changes)
            ->withProperties($properties)
            ->log($this->activityDescription);

        $this->assertNotNull($activity);
        $this->assertSame($changes, $activity->attribute_changes->toArray());
        $this->assertSame($properties, $activity->properties->toArray());
        $this->assertSame($changes, $activity->custom_property->toArray());
    }
}
