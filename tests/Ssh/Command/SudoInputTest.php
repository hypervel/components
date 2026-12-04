<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Command;

use Hypervel\Ssh\Command\CommandString;
use Hypervel\Ssh\Command\SudoInput;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Exceptions\SudoAuthenticationException;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;

class SudoInputTest extends TestCase
{
    public function testCommandStartupMayBeSplitAcrossReads(): void
    {
        $input = new SudoInput('password', 'contents', 'cat', null);

        $this->assertSame('welcome ', $input->filter('welcome hypervel-', false));
        $this->assertSame('hypervel-host ', $input->filter('host hypervel-sudo-', false));
        $this->assertSame('', $input->take());
        $this->assertSame('output', $input->filter('started:output', false));
        $this->assertSame('contents', $input->take());
        $this->assertTrue($input->finished());
        $this->assertSame(CommandString::SUDO_PROMPT, $input->filter(CommandString::SUDO_PROMPT, true));
        $input->ensureAuthenticated(CommandResult::failure());
    }

    public function testRepeatedPromptDoesNotResendThePassword(): void
    {
        $input = new SudoInput('password', 'contents', 'cat', null);

        $this->assertSame('', $input->filter(CommandString::SUDO_PROMPT, false));
        $this->assertSame("password\n", $input->take());
        $this->assertSame('', $input->filter(CommandString::SUDO_PROMPT . 'hypervel-', false));
        $this->assertSame('hypervel-', $input->filter('', true));
        $this->assertSame('', $input->take());
        $this->assertTrue($input->finished());

        $this->expectException(SudoAuthenticationException::class);
        $input->ensureAuthenticated(CommandResult::failure());
    }

    #[TestWith(["\n"])]
    #[TestWith(["\r"])]
    public function testPasswordMustFitOnOneLine(string $lineBreak): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SudoInput('first' . $lineBreak . 'second', null, 'id', null);
    }
}
