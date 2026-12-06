<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Horizon\Feature\Fixtures;

use function get_class;

class FakeListenerWithDynamicTags
{
    public function tags(FakeEvent $event)
    {
        return [
            'listenerTag1',
            get_class($event),
        ];
    }
}
