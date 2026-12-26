<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Console;

use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Queue\Failed\FailedJobProviderInterface;
use Hypervel\Tests\Horizon\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class ForgetFailedCommandTest extends TestCase
{
    use VerifiesDoubles;

    public function testMissingIdIsReportedWithoutTouchingTheRepositories(): void
    {
        $this->app->instance(JobRepository::class, Double::for(JobRepository::class)->strict());
        $this->app->instance(FailedJobProviderInterface::class, Double::for(FailedJobProviderInterface::class)->strict());

        $this->artisan('horizon:forget')
            ->expectsOutputToContain('No failed job ID provided.')
            ->assertExitCode(1);
    }

    public function testZeroIsAcceptedAsAFailedJobId(): void
    {
        $repository = Double::for(JobRepository::class)->strict();
        $repository->expects('deleteFailed')->with('0');
        $failer = Double::for(FailedJobProviderInterface::class)->strict();
        $failer->expects('forget')->with('0')->returns(true);
        $this->app->instance(JobRepository::class, $repository);
        $this->app->instance(FailedJobProviderInterface::class, $failer);

        $this->artisan('horizon:forget', ['id' => '0'])
            ->expectsOutputToContain('Failed job deleted successfully!')
            ->assertExitCode(0);
    }
}
