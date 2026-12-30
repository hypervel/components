<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Functions;

use Hypervel\Contracts\Console\Kernel;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

class ArtisanTest extends TestCase
{
    #[Test]
    public function itCanRunArtisanCommand(): void
    {
        $this->artisan('env')->assertSuccessful();
        $this->assertSame(0, $this->app->make(Kernel::class)->call('env'));
    }
}
