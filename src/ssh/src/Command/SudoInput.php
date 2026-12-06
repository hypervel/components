<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Command;

use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Exceptions\SudoAuthenticationException;
use InvalidArgumentException;
use SensitiveParameter;
use SensitiveParameterValue;

use function str_starts_with;
use function strlen;
use function strpbrk;
use function strpos;
use function substr;

/**
 * Keep sudo authentication separate from the privileged command's stdin.
 */
class SudoInput
{
    public const string STARTED = 'hypervel-sudo-started:';

    private SensitiveParameterValue $password;

    private SensitiveParameterValue $input;

    private string $partial = '';

    private bool $prompted = false;

    private bool $sendPassword = false;

    private bool $started = false;

    private bool $finished = false;

    public function __construct(#[SensitiveParameter] string $password, #[SensitiveParameter] ?string $input, private string $command, private ?string $user)
    {
        if (strpbrk($password, "\r\n") !== false) {
            throw new InvalidArgumentException('A sudo password cannot contain a line break.');
        }

        $this->password = new SensitiveParameterValue($password);
        $this->input = new SensitiveParameterValue($input ?? '');
    }

    /**
     * Build the native invocation that signals when the command can receive input.
     */
    public function nativeCommand(bool $tty): string
    {
        $command = ($tty ? 'stty echo && ' : '') . 'printf %s ' . self::STARTED . ' >&2 || exit 1;' . "\n" . $this->command;

        return ($tty ? 'stty -echo && ' : '') . CommandString::withSudo($command, $this->password->getValue(), $this->user);
    }

    /**
     * Consume authentication markers, including a marker split between reads.
     */
    public function filter(string $chunk, bool $eof): string
    {
        if ($this->started) {
            return $chunk;
        }

        $chunk = $this->partial . $chunk;
        $this->partial = '';
        $visible = '';

        while ($chunk !== '') {
            $offset = strpos($chunk, 'h');
            if ($offset === false) {
                return $visible . $chunk;
            }

            $visible .= substr($chunk, 0, $offset);
            $chunk = substr($chunk, $offset);

            if (str_starts_with($chunk, self::STARTED)) {
                $this->started = true;
                $this->sendPassword = false;

                return $visible . substr($chunk, strlen(self::STARTED));
            }

            if (str_starts_with($chunk, CommandString::SUDO_PROMPT)) {
                $this->finished = $this->prompted;
                $this->sendPassword = ! $this->prompted;
                $this->prompted = true;
                $chunk = substr($chunk, strlen(CommandString::SUDO_PROMPT));
                continue;
            }

            if (! $eof && (str_starts_with(self::STARTED, $chunk) || str_starts_with(CommandString::SUDO_PROMPT, $chunk))) {
                $this->partial = $chunk;
                break;
            }

            $visible .= $chunk[0];
            $chunk = substr($chunk, 1);
        }

        return $visible;
    }

    /**
     * Return input as each side of the exchange becomes ready.
     */
    public function take(): string
    {
        if ($this->sendPassword) {
            $this->sendPassword = false;

            return $this->password->getValue() . "\n";
        }

        if ($this->started && ! $this->finished) {
            $this->finished = true;

            return $this->input->getValue();
        }

        return '';
    }

    /**
     * Determine whether all input can be followed by EOF.
     */
    public function finished(): bool
    {
        return $this->finished;
    }

    /**
     * Report a rejected password separately from the command's own exit status.
     */
    public function ensureAuthenticated(CommandResult $result): void
    {
        if ($result->failed() && $this->prompted && ! $this->started) {
            throw new SudoAuthenticationException($result);
        }
    }
}
