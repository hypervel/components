<?php

declare(strict_types=1);

namespace Hypervel\Prompts;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Prompts\Exceptions\FormRevertedException;
use Hypervel\Prompts\Output\ConsoleOutput;
use Hypervel\Prompts\Support\Result;
use Hypervel\Prompts\Support\Utils;
use Hypervel\Support\Attributes\BootOnly;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use WeakMap;

use function abs;
use function array_slice;
use function call_user_func;
use function count;
use function explode;
use function implode;
use function is_callable;
use function is_null;
use function is_string;
use function method_exists;
use function min;
use function stream_isatty;
use function strlen;

abstract class Prompt
{
    use Concerns\Colors;
    use Concerns\Cursor;
    use Concerns\Erase;
    use Concerns\Events;
    use Concerns\FakesInputOutput;
    use Concerns\Fallback;
    use Concerns\Interactivity;
    use Concerns\Themes;

    /**
     * Context key for the output instance override.
     */
    protected const string OUTPUT_CONTEXT_KEY = '__prompts.output';

    /**
     * Context key for the custom validation callback override.
     */
    protected const string VALIDATE_USING_CONTEXT_KEY = '__prompts.validate_using';

    /**
     * The current state of the prompt.
     */
    public string $state = 'initial';

    /**
     * The error message from the validator.
     */
    public string $error = '';

    /**
     * The cancel message displayed when this prompt is cancelled.
     */
    public string $cancelMessage = 'Cancelled.';

    /**
     * The previously rendered frame.
     */
    protected string $prevFrame = '';

    /**
     * How many new lines were written by the last output.
     */
    protected int $newLinesWritten = 1;

    /**
     * Whether user input is required.
     */
    public bool|string $required;

    /**
     * The transformation callback.
     */
    public ?Closure $transform = null;

    /**
     * The validator callback or rules.
     */
    public mixed $validate;

    /**
     * The cancellation callback.
     */
    protected static ?Closure $cancelUsing = null;

    /**
     * Indicates if the prompt has been validated.
     */
    protected bool $validated = false;

    /**
     * Indicates whether this prompt's terminal state has been restored.
     */
    protected bool $terminalStateRestored = true;

    /**
     * Whether this prompt has already been invoked.
     */
    private bool $prompted = false;

    /**
     * The transformed value accepted by a successful submission.
     */
    private mixed $submittedValue = null;

    /**
     * The prompt state to restore after a transient error.
     */
    private ?string $stateBeforeTransientError = null;

    /**
     * The custom validation callback.
     */
    protected static ?Closure $validateUsing = null;

    /**
     * The revert handler from the StepBuilder.
     *
     * One physical terminal cannot coherently host concurrent interactive forms.
     */
    protected static ?Closure $revertUsing = null;

    /**
     * The transforms of form steps whose answers have not been replaced by a cancel handler.
     *
     * @var null|WeakMap<Closure, true>
     */
    private static ?WeakMap $answeringTransforms = null;

    /**
     * The output instance.
     */
    protected static ?OutputInterface $output = null;

    /**
     * The terminal instance.
     */
    protected static ?Terminal $terminal = null;

    /**
     * Get the value of the prompt.
     */
    abstract public function value(): mixed;

    /**
     * Validate rules intrinsic to the prompt type.
     */
    public function validateIntrinsic(mixed $value): ?string
    {
        return null;
    }

    /**
     * Render the prompt and listen for input.
     */
    public function prompt(): mixed
    {
        if ($this->prompted) {
            throw new RuntimeException('This prompt has already been invoked.');
        }

        $this->prompted = true;
        $operationFailure = null;

        try {
            $this->capturePreviousNewLines();

            if (static::shouldFallback()) {
                return $this->fallback();
            }

            $interactive = static::isInteractive() ?? stream_isatty(STDIN);
            static::interactive($interactive);

            if (! $interactive) {
                return $this->default();
            }

            $this->terminalStateRestored = false;

            try {
                static::terminal()->setTty('-icanon -isig -echo');
            } catch (Throwable $e) {
                try {
                    static::output()->writeln('<comment>' . OutputFormatter::escape($e->getMessage()) . '</comment>');
                } catch (Throwable) {
                    throw $e;
                }

                static::fallbackWhen(true);

                return $this->fallback();
            }

            $this->hideCursor();
            $this->render();

            $result = $this->runLoop(function (string $key): ?Result {
                $continue = $this->handleKeyPress($key);

                $this->render();

                if ($continue === false || $key === Key::CTRL_C) {
                    if ($key === Key::CTRL_C) {
                        if (isset(static::$cancelUsing)) {
                            if ($this->transform !== null) {
                                self::$answeringTransforms?->offsetUnset($this->transform);
                            }

                            return Result::from((static::$cancelUsing)());
                        }
                        static::terminal()->exit();
                    }

                    if ($key === Key::CTRL_U && self::$revertUsing) {
                        throw new FormRevertedException;
                    }

                    return Result::from(
                        $this->state === 'submit' ? $this->submittedValue : $this->transformedValue(),
                    );
                }

                // Continue looping.
                return null;
            });

            return $result;
        } catch (Throwable $exception) {
            $operationFailure = $exception;

            throw $exception;
        } finally {
            $this->clearListeners();

            try {
                $this->restoreTerminalState();
            } catch (Throwable $exception) {
                throw Coroutine::preferCancellation($operationFailure, $exception);
            }
        }
    }

    /**
     * Implementation of the prompt looping mechanism.
     *
     * @param callable(string $key): ?Result $callable
     */
    public function runLoop(callable $callable): mixed
    {
        while (true) {
            $key = static::terminal()->read();

            if ($key === '') {
                continue;
            }

            $result = $callable($key);

            if ($result instanceof Result) {
                return $result->value;
            }
        }
    }

    /**
     * Register a callback to be invoked when a user cancels a prompt.
     *
     * The callback persists in a static property for the worker lifetime
     * and runs on every subsequent prompt cancellation.
     */
    #[BootOnly]
    public static function cancelUsing(?Closure $callback): void
    {
        static::$cancelUsing = $callback;
    }

    /**
     * How many new lines were written by the last output.
     */
    public function newLinesWritten(): int
    {
        return $this->newLinesWritten;
    }

    /**
     * Capture the number of new lines written by the last output.
     */
    protected function capturePreviousNewLines(): void
    {
        $this->newLinesWritten = method_exists(static::output(), 'newLinesWritten')
            ? static::output()->newLinesWritten()
            : 1;
    }

    /**
     * Set the output instance.
     */
    public static function setOutput(OutputInterface $output): void
    {
        if (Coroutine::inCoroutine()) {
            CoroutineContext::set(self::OUTPUT_CONTEXT_KEY, $output);
        } else {
            self::$output = $output;
        }
    }

    /**
     * Restore the caller's prompt configuration after the callback returns or throws.
     *
     * @template TResult
     * @param Closure(): TResult $callback
     * @return TResult
     */
    public static function withSavedConfiguration(Closure $callback): mixed
    {
        if (! Coroutine::inCoroutine()) {
            $previous = [self::$output, self::$interactive, self::$validateUsing, self::$shouldFallback, self::$fallbacks];

            try {
                return $callback();
            } finally {
                [self::$output, self::$interactive, self::$validateUsing, self::$shouldFallback, self::$fallbacks] = $previous;
            }
        }

        // An absent override must keep inheriting the CLI configuration after a nested command.
        $previous = [];
        foreach ([self::OUTPUT_CONTEXT_KEY, self::INTERACTIVE_CONTEXT_KEY, self::VALIDATE_USING_CONTEXT_KEY, self::SHOULD_FALLBACK_CONTEXT_KEY, self::FALLBACKS_CONTEXT_KEY] as $key) {
            $previous[$key] = CoroutineContext::get($key);
        }

        try {
            return $callback();
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === null) {
                    CoroutineContext::forget($key);
                } else {
                    CoroutineContext::set($key, $value);
                }
            }
        }
    }

    /**
     * Get the current output instance.
     */
    protected static function output(): OutputInterface
    {
        if (Coroutine::inCoroutine()) {
            return CoroutineContext::get(self::OUTPUT_CONTEXT_KEY) ?? (self::$output ??= new ConsoleOutput);
        }

        return self::$output ??= new ConsoleOutput;
    }

    /**
     * Write output directly, bypassing newline capture.
     */
    protected static function writeDirectly(string $message): void
    {
        match (true) {
            method_exists(static::output(), 'writeDirectly') => static::output()->writeDirectly($message),
            method_exists(static::output(), 'getOutput') => static::output()->getOutput()->write($message),
            default => static::output()->write($message),
        };
    }

    /**
     * Determine whether cursor and screen controls can be written to the output.
     *
     * Unlike Laravel, this requires a terminal as well as decorated output, so
     * `--ansi` output in CI and build logs keeps its colors without cursor
     * movement or erasing.
     */
    protected static function canControlTerminal(): bool
    {
        return static::output()->isDecorated()
            && static::terminal()->isOutputTty(static::output());
    }

    /**
     * Begin a synchronized update, so the terminal draws the redrawn frame at once.
     */
    protected function beginSynchronizedUpdate(): void
    {
        if (static::canControlTerminal()) {
            static::writeDirectly("\e[?2026h");
        }
    }

    /**
     * End a synchronized update.
     */
    protected function endSynchronizedUpdate(): void
    {
        if (static::canControlTerminal()) {
            static::writeDirectly("\e[?2026l");
        }
    }

    /**
     * Get the terminal instance.
     */
    public static function terminal(): Terminal
    {
        return static::$terminal ??= new Terminal;
    }

    /**
     * Restore terminal state changed by the prompt operation.
     */
    protected function restoreTerminalState(): void
    {
        if ($this->terminalStateRestored) {
            return;
        }

        $this->terminalStateRestored = true;
        $failure = null;

        try {
            $this->restoreCursor();
        } catch (Throwable $exception) {
            $failure = $exception;

            // Cursor output is coroutine-scoped, so settled ownership cannot follow another output.
            static::$cursorHidden = false;
        }

        try {
            // The Terminal retains its mode on failure so the same controlling TTY can be retried.
            static::terminal()->restoreTty();
        } catch (Throwable $exception) {
            $failure = Coroutine::preferCancellation($failure, $exception);
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Set the custom validation callback.
     *
     * @param Closure(Prompt, mixed): (null|string) $callback
     */
    public static function validateUsing(Closure $callback): void
    {
        if (Coroutine::inCoroutine()) {
            CoroutineContext::set(self::VALIDATE_USING_CONTEXT_KEY, $callback);
        } else {
            static::$validateUsing = $callback;
        }
    }

    /**
     * Get the custom validation callback.
     */
    protected static function getValidateUsing(): ?Closure
    {
        if (Coroutine::inCoroutine()) {
            return CoroutineContext::get(self::VALIDATE_USING_CONTEXT_KEY) ?? static::$validateUsing;
        }

        return static::$validateUsing;
    }

    /**
     * Revert the prompt using the given callback.
     *
     * @internal
     */
    public static function revertUsing(Closure $callback): void
    {
        static::$revertUsing = $callback;
    }

    /**
     * Clear any previous revert callback.
     *
     * @internal
     */
    public static function preventReverting(): void
    {
        static::$revertUsing = null;
    }

    /**
     * Track whether a cancel handler replaces the answer of a form step with the given transform.
     *
     * @internal
     */
    public static function trackCancellation(Closure $transform): void
    {
        self::$answeringTransforms ??= new WeakMap;
        self::$answeringTransforms[$transform] = true;
    }

    /**
     * Stop tracking the given transform, returning whether a cancel handler replaced its answer.
     *
     * @internal
     */
    public static function forgetCancellation(Closure $transform): bool
    {
        $canceled = ! isset(self::$answeringTransforms[$transform]);

        self::$answeringTransforms?->offsetUnset($transform);

        return $canceled;
    }

    /**
     * Render the prompt.
     */
    protected function render(): void
    {
        $this->terminal()->initDimensions();

        $frame = $this->renderTheme();

        if ($frame === $this->prevFrame) {
            return;
        }

        if ($this->state === 'initial') {
            $this->writeFrame($frame);

            $this->state = 'active';
            $this->prevFrame = $frame;

            return;
        }

        $terminalHeight = $this->terminal()->lines();
        $previousFrameHeight = count(explode(PHP_EOL, $this->prevFrame));
        $renderableLines = array_slice(explode(PHP_EOL, $frame), abs(min(0, $terminalHeight - $previousFrameHeight)));

        try {
            $this->beginSynchronizedUpdate();
            $this->moveCursorToColumn(1);
            $this->moveCursorUp(min($terminalHeight, $previousFrameHeight) - 1);
            $this->eraseDown();
            $this->writeFrame(implode(PHP_EOL, $renderableLines));
            $this->endSynchronizedUpdate();
        } catch (Throwable $exception) {
            // The terminal would otherwise keep buffering output after a failed redraw, including a failed closing write.
            try {
                $this->endSynchronizedUpdate();
            } catch (Throwable $cleanupFailure) {
                throw Coroutine::preferCancellation($exception, $cleanupFailure);
            }

            throw $exception;
        }

        $this->prevFrame = $frame;
    }

    /**
     * Write a rendered frame using the output's decoration setting.
     */
    protected function writeFrame(string $frame): void
    {
        $output = static::output();

        if (method_exists($output, 'capturePromptFrame')) {
            // Capture an undecorated copy so prompt assertions match with or without --ansi.
            $formatter = clone $output->getFormatter();
            $formatter->setDecorated(false);
            $output->capturePromptFrame($formatter->format($frame) ?? '');
        }

        static::writeFormatted($frame);
    }

    /**
     * Write formatted text, keeping only the terminal controls the output's decoration setting allows.
     *
     * Prompt text often comes from outside the program, such as file names or API results, so a control
     * sequence in it must not reach the terminal, where it could rewrite the screen or the clipboard.
     */
    protected static function writeFormatted(string $text): void
    {
        $output = static::output();

        // Formatting restores escaped backslashes that may terminate control sequences, so it runs first.
        $text = $output->getFormatter()->format($text) ?? '';

        $output->write(
            $output->isDecorated() ? Utils::sanitizeTerminalFormatting($text) : Utils::stripTerminalControls($text),
            false,
            OutputInterface::OUTPUT_RAW,
        );
    }

    /**
     * Submit the prompt.
     */
    protected function submit(): void
    {
        $value = $this->transformedValue();

        $this->validate($value);

        if ($this->state !== 'error') {
            $this->submittedValue = $value;
            $this->state = 'submit';
        }
    }

    /**
     * Handle a key press and determine whether to continue.
     */
    private function handleKeyPress(string $key): bool
    {
        if ($this->state === 'error') {
            $this->state = $this->stateBeforeTransientError ?? 'active';
            $this->stateBeforeTransientError = null;
        }

        $this->emit('key', $key);

        if ($this->state === 'submit') {
            return false;
        }

        if ($key === Key::CTRL_U) {
            if (! self::$revertUsing) {
                $this->stateBeforeTransientError = $this->state;
                $this->state = 'error';
                $this->error = 'This cannot be reverted.';

                return true;
            }

            $this->state = 'cancel';
            $this->cancelMessage = 'Reverted.';

            call_user_func(self::$revertUsing);

            return false;
        }

        if ($key === Key::CTRL_C) {
            $this->state = 'cancel';

            return false;
        }

        if ($this->validated) {
            $this->validate($this->transformedValue());
        }

        return true;
    }

    /**
     * Transform the input.
     */
    private function transform(mixed $value): mixed
    {
        if (is_null($this->transform)) {
            return $value;
        }

        return call_user_func($this->transform, $value);
    }

    /**
     * Get the transformed value of the prompt.
     */
    protected function transformedValue(): mixed
    {
        return $this->transform($this->value());
    }

    /**
     * Validate the input.
     */
    private function validate(mixed $value): void
    {
        $this->validated = true;

        if ($this->required !== false && $this->isInvalidWhenRequired($value)) {
            $this->state = 'error';
            $this->error = is_string($this->required) && strlen($this->required) > 0 ? $this->required : 'Required.';

            return;
        }

        $error = $this->validateIntrinsic($value);

        if ($error === null || $error === '') {
            $validateUsing = static::getValidateUsing();

            if (! isset($this->validate) && $validateUsing === null) {
                return;
            }

            $error = match (true) {
                is_callable($this->validate) => ($this->validate)($value),
                $validateUsing !== null => $validateUsing($this, $value),
                default => throw new RuntimeException('The validation logic is missing.'),
            };
        }

        if (! is_string($error) && ! is_null($error)) {
            throw new RuntimeException('The validator must return a string or null.');
        }

        if (is_string($error) && strlen($error) > 0) {
            $this->state = 'error';
            $this->error = $error;
        }
    }

    /**
     * Determine whether the given value is invalid when the prompt is required.
     */
    protected function isInvalidWhenRequired(mixed $value): bool
    {
        return $value === '' || $value === [] || $value === false || $value === null;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$cancelUsing = null;
        static::$validateUsing = null;
        static::$revertUsing = null;
        self::$answeringTransforms = null;
        static::$output = null;
        static::$terminal = null;

        CoroutineContext::forget(self::OUTPUT_CONTEXT_KEY);
        CoroutineContext::forget(self::VALIDATE_USING_CONTEXT_KEY);

        static::resetCursor();
        static::resetFallback();
        static::resetInteractivity();
        static::resetTheme();
    }

    /**
     * Restore the cursor and terminal state.
     */
    public function __destruct()
    {
        try {
            $this->restoreTerminalState();
        } catch (Throwable) {
            // Destructors are a best-effort fallback for interrupted operations.
        }
    }
}
