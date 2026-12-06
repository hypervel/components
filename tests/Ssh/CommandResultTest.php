<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Exceptions\CommandException;
use Hypervel\Tests\TestCase;

class CommandResultTest extends TestCase
{
    /**
     * Assert command result exposes command output state.
     */
    public function testCommandResultExposesCommandOutputState(): void
    {
        $result = new CommandResult(7, 'stdout text', 'stderr text', 'deploy.sh');

        $this->assertFalse($result->successful());
        $this->assertTrue($result->failed());
        $this->assertSame(7, $result->exitCode());
        $this->assertSame('deploy.sh', $result->command());
        $this->assertSame('stdout text', $result->output());
        $this->assertSame('stderr text', $result->errorOutput());
        $this->assertTrue($result->seeInOutput('stdout'));
        $this->assertTrue($result->seeInErrorOutput('stderr'));
    }

    /**
     * Assert successful results return themselves from throw.
     */
    public function testThrowReturnsSuccessfulResult(): void
    {
        $result = CommandResult::success(command: 'uptime');

        $this->assertSame($result, $result->throw());
    }

    /**
     * Assert failed results throw command exceptions without leaking output.
     */
    public function testThrowRaisesCommandExceptionWithoutLeakingOutput(): void
    {
        $result = CommandResult::failure(
            exitCode: 23,
            output: 'secret stdout',
            errorOutput: 'secret stderr',
            command: 'deploy.sh',
        );

        try {
            $result->throw();
        } catch (CommandException $exception) {
            $this->assertSame($result, $exception->result());
            $this->assertStringContainsString('deploy.sh', $exception->getMessage());
            $this->assertStringContainsString('23', $exception->getMessage());
            $this->assertStringNotContainsString('secret stdout', $exception->getMessage());
            $this->assertStringNotContainsString('secret stderr', $exception->getMessage());

            return;
        }

        $this->fail('Expected command exception was not thrown.');
    }

    /**
     * Assert throw callbacks receive the result and exception.
     */
    public function testThrowInvokesCallback(): void
    {
        $result = CommandResult::failure(command: 'uptime');
        $called = false;

        try {
            $result->throw(function (CommandResult $callbackResult, CommandException $exception) use ($result, &$called): void {
                $called = true;

                $this->assertSame($result, $callbackResult);
                $this->assertSame($result, $exception->result());
            });
        } catch (CommandException) {
            $this->assertTrue($called);

            return;
        }

        $this->fail('Expected command exception was not thrown.');
    }
}
