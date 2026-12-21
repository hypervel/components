<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Doctor\Diagnostics\PhpAssertionsAreDisabled;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Status;
use Hypervel\Tests\Doctor\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class PhpAssertionsAreDisabledTest extends TestCase
{
    #[TestWith(['local', 1, Status::Skip])]
    #[TestWith(['production', -1, Status::Pass])]
    #[TestWith(['production', 0, Status::Warn])]
    #[TestWith(['production', 1, Status::Warn])]
    public function testChecksAssertionCompilationInProduction(string $environment, int $mode, Status $status): void
    {
        $this->app->detectEnvironment(fn (): string => $environment);

        $diagnostic = new class extends PhpAssertionsAreDisabled {
            public int $mode;

            /**
             * Supply the assertion mode independently of the test runner's PHP configuration.
             */
            protected function assertionsMode(): int
            {
                return $this->mode;
            }
        };
        $diagnostic->mode = $mode;

        $result = $diagnostic->check();

        $this->assertSame($status, $result->status);

        if ($status === Status::Warn) {
            $this->assertSame('- zend.assertions = ' . $mode, $result->details);
            $this->assertNotNull($result->remediation);
            $this->assertStringContainsString('zend.assertions=-1', $result->remediation);
            $this->assertEquals([Link::docs('deployment', 'php-configuration')], $result->links);
        }
    }
}
