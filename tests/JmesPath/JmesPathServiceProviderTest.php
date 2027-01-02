<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\JmesPath\Console\SearchCommand;
use Hypervel\JmesPath\Expression;
use Hypervel\JmesPath\ExpressionLimits;
use Hypervel\JmesPath\JmesPath;
use Hypervel\JmesPath\JmesPathServiceProvider;
use Hypervel\Support\ProviderRegistrations;

use function dirname;

class JmesPathServiceProviderTest extends TestCase
{
    public function testANullableParameterReceivesTheServiceOnlyWhenTheProviderIsRegistered(): void
    {
        $optional = static fn (?JmesPath $jmespath = null): ?JmesPath => $jmespath;

        $this->assertSame($this->app->make(JmesPath::class), $this->app->call($optional));
        $this->assertNull((new Container)->call($optional));
    }

    public function testMergesTheShippedPackageDefaults(): void
    {
        $this->assertSame(ExpressionLimits::DEFAULT_BYTES, config('jmespath.limits.bytes'));
        $this->assertSame(ExpressionLimits::DEFAULT_NODES, config('jmespath.limits.nodes'));
        $this->assertSame(ExpressionLimits::DEFAULT_DEPTH, config('jmespath.limits.depth'));
        $this->assertSame(Expression::DEFAULT_WORK_UNITS, config('jmespath.work_units'));
        $this->assertSame(16_777_216, config('jmespath.cache.bytes'));
    }

    public function testPublishesTheConfiguration(): void
    {
        $this->assertSame(
            [dirname(__DIR__, 2) . '/src/jmespath/config/jmespath.php' => config_path('jmespath.php')],
            $this->app->make(ProviderRegistrations::class)->pathsToPublish(JmesPathServiceProvider::class, 'jmespath-config'),
        );
    }

    public function testRegistersTheSearchCommand(): void
    {
        $this->assertInstanceOf(SearchCommand::class, $this->app->make(Kernel::class)->all()['jmespath:search']);
    }
}
