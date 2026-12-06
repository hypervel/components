<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\JmesPath\Facades\JmesPath;
use Hypervel\JmesPath\Factory;
use Hypervel\JmesPath\JmesPathServiceProvider;
use Hypervel\Testbench\TestCase;

class FacadeTest extends TestCase
{
    /**
     * Get package providers.
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders(Application $app): array
    {
        return [JmesPathServiceProvider::class];
    }

    public function testSearchesThroughTheContainerFactory(): void
    {
        $this->assertSame($this->app->make(Factory::class), JmesPath::getFacadeRoot());
        $this->assertSame(123, JmesPath::search('foo', ['foo' => 123]));
    }
}
