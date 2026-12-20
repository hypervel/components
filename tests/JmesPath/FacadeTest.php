<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Hypervel\JmesPath\Facades\JmesPath;
use Hypervel\JmesPath\Factory;

class FacadeTest extends TestCase
{
    public function testSearchesThroughTheContainerFactory(): void
    {
        $this->assertSame($this->app->make(Factory::class), JmesPath::getFacadeRoot());
        $this->assertSame(123, JmesPath::search('foo', ['foo' => 123]));
    }
}
