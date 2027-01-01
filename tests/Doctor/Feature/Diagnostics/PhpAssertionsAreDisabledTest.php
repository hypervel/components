<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Doctor\Diagnostics\PhpAssertionsAreDisabled;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Status;
use Hypervel\Doctor\Support\PhpRuntime;
use Hypervel\Tests\Doctor\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class PhpAssertionsAreDisabledTest extends TestCase
{
    #[TestWith(['local', 1, Status::Skip])]
    #[TestWith(['production', -1, Status::Pass])]
    #[TestWith(['production', 0, Status::Warn])]
    #[TestWith(['production', 1, Status::Warn])]
    public function testChecksAssertionCompilationInProduction(string $environment, int $assertions, Status $status): void
    {
        $this->app->detectEnvironment(fn (): string => $environment);

        $diagnostic = new PhpAssertionsAreDisabled($this->app->make(EnvironmentMode::class), new PhpRuntime(
            version: PHP_VERSION,
            assertions: $assertions,
            opcacheLoaded: false,
            opcacheEnabled: false,
            opcacheEnabledForCli: false,
            opcacheValidatesTimestamps: false,
            opcacheFileUpdateProtection: 0,
        ));

        $result = $diagnostic->check();

        $this->assertSame($status, $result->status);

        if ($status === Status::Warn) {
            $this->assertSame('- zend.assertions = ' . $assertions, $result->details);
            $this->assertNotNull($result->remediation);
            $this->assertStringContainsString('zend.assertions=-1', $result->remediation);
            $this->assertEquals([Link::docs('deployment', 'php-configuration')], $result->links);
        }
    }
}
