<?php

declare(strict_types=1);

namespace Hypervel\Tests\Data\Concerns;

use Hypervel\Data\Resource;
use Hypervel\Tests\Data\TestCase;

class AppendableDataTest extends TestCase
{
    /**
     * Test resources expose the same append behavior as data objects (AppendTest).
     */
    public function testResourceAppendsAdditionalData(): void
    {
        $resource = new class('Taylor') extends Resource {
            public function __construct(public string $name)
            {
            }
        };

        $this->assertSame([
            'name' => 'Taylor',
            'company' => 'Hypervel',
        ], $resource->additional(['company' => 'Hypervel'])->toArray());
    }
}
