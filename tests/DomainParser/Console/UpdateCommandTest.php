<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\DomainParser\Actions\ResourceUpdateResult;
use Hypervel\DomainParser\Actions\UpdateDomainResources;
use Hypervel\DomainParser\Console\UpdateCommand;
use Hypervel\DomainParser\Resources\DomainResource;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

class UpdateCommandTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert updated and current resources produce successful output.
     */
    public function testSuccessfulResultsAreDisplayed(): void
    {
        $command = $this->newCommand([
            new ResourceUpdateResult(
                DomainResource::PublicSuffixList,
                true,
            ),
            new ResourceUpdateResult(
                DomainResource::TopLevelDomainList,
                false,
            ),
        ]);
        $tester = new CommandTester($command);

        $status = $tester->execute([]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertStringContainsString(
            'Public Suffix List: updated.',
            $display,
        );
        $this->assertStringContainsString(
            'IANA top-level-domain list: already current.',
            $display,
        );
    }

    /**
     * Assert failures are reported, displayed, and return failure.
     */
    public function testFailedResultIsReportedAndDisplayed(): void
    {
        $exception = new RuntimeException('download failed');
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')->with(Argument::same($exception));
        $command = $this->newCommand([
            new ResourceUpdateResult(
                DomainResource::PublicSuffixList,
                false,
                $exception,
            ),
            new ResourceUpdateResult(
                DomainResource::TopLevelDomainList,
                false,
            ),
        ], $exceptions);
        $tester = new CommandTester($command);

        $status = $tester->execute([]);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertStringContainsString(
            'Public Suffix List: download failed',
            $tester->getDisplay(),
        );
        $this->assertStringContainsString(
            'IANA top-level-domain list: already current.',
            $tester->getDisplay(),
        );
    }

    /**
     * Assert the command has no resource or path selection options.
     */
    public function testCommandHasNoSelectionOptions(): void
    {
        $command = $this->newCommand([], expectExecution: false);
        $definition = $command->getDefinition();

        $this->assertFalse($definition->hasOption('path'));
        $this->assertFalse($definition->hasOption('resource'));
        $this->assertFalse($definition->hasOption('only'));
    }

    /**
     * Create an updater command with fixed result data.
     *
     * @param list<ResourceUpdateResult> $results
     */
    protected function newCommand(
        array $results,
        ?ExceptionHandler $exceptions = null,
        bool $expectExecution = true,
    ): UpdateCommand {
        $path = '/application/storage/framework/domain-parser';
        $resources = Double::for(UpdateDomainResources::class)->strict();
        $application = Double::for(Application::class, override: true)->strict();

        if ($expectExecution) {
            $resources->expects('handle')
                ->with($path)
                ->returns($results);
            $application->expects('storagePath')
                ->with('framework/domain-parser')
                ->returns($path);
        }

        $command = new UpdateCommand(
            resources: $resources,
            application: $application->instance(),
            exceptions: $exceptions ?? Double::for(ExceptionHandler::class)->strict(),
        );
        $command->setHypervel($this->app);

        return $command;
    }
}
