<?php

declare(strict_types=1);

namespace Hypervel\Prompts;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Hypervel\Prompts\Elements\ElementContract;
use Hypervel\Prompts\Support\Logger;
use Hypervel\Support\Collection;

use function function_exists;
use function get_defined_vars;

if (! function_exists('\Hypervel\Prompts\text')) {
    /**
     * Prompt the user for text input.
     */
    function text(string $label, string $placeholder = '', string $default = '', bool|string $required = false, mixed $validate = null, string $hint = '', ?Closure $transform = null): string
    {
        return (new TextPrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\autocomplete')) {
    /**
     * Prompt the user for text input with auto-completion.
     *
     * @param array<string>|Closure(string): (array<string>|Collection<int, string>)|Collection<int, string> $options
     */
    function autocomplete(string $label, array|Collection|Closure $options = [], string $placeholder = '', string $default = '', bool|string $required = false, mixed $validate = null, string $hint = '', ?Closure $transform = null): string
    {
        return (new AutoCompletePrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\number')) {
    /**
     * Prompt the user for number input.
     */
    function number(string $label, string $placeholder = '', int|string $default = '', bool|string $required = false, mixed $validate = null, string $hint = '', ?int $min = null, ?int $max = null, ?int $step = null, ?Closure $transform = null): int|string
    {
        return (new NumberPrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\textarea')) {
    /**
     * Prompt the user for multiline text input.
     */
    function textarea(string $label, string $placeholder = '', string $default = '', bool|string $required = false, mixed $validate = null, string $hint = '', int $rows = 5, ?Closure $transform = null): string
    {
        return (new TextareaPrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\password')) {
    /**
     * Prompt the user for input, hiding the value.
     */
    function password(string $label, string $placeholder = '', bool|string $required = false, mixed $validate = null, string $hint = '', ?Closure $transform = null): string
    {
        return (new PasswordPrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\select')) {
    /**
     * Prompt the user to select an option.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, string>|Collection<TKey, string> $options
     * @param string|true $required
     * @return ($transform is null ? ($default is null|string ? ($options is array<string, string>|Collection<string, string>|list<string> ? string : int|string) : int|string) : int|string)
     */
    function select(string $label, array|Collection $options, int|string|null $default = null, int $scroll = 5, mixed $validate = null, string $hint = '', bool|string $required = true, ?Closure $transform = null, string|Closure $info = ''): int|string
    {
        return (new SelectPrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\multiselect')) {
    /**
     * Prompt the user to select multiple options.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, string>|Collection<TKey, string> $options
     * @param array<int|string>|Collection<int, int|string> $default
     * @return ($transform is null ? ($default is array<string>|Collection<int, string> ? ($options is array<string, string>|Collection<string, string>|list<string> ? array<int, string> : array<int|string>) : array<int|string>) : array<int|string>)
     */
    function multiselect(string $label, array|Collection $options, array|Collection $default = [], int $scroll = 5, bool|string $required = false, mixed $validate = null, string $hint = 'Use the space bar to select options.', ?Closure $transform = null, string|Closure $info = ''): array
    {
        return (new MultiSelectPrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\confirm')) {
    /**
     * Prompt the user to confirm an action.
     */
    function confirm(string $label, bool $default = true, string $yes = 'Yes', string $no = 'No', bool|string $required = false, mixed $validate = null, string $hint = '', ?Closure $transform = null): bool
    {
        return (new ConfirmPrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\pause')) {
    /**
     * Prompt the user to continue or cancel after pausing.
     */
    function pause(string $message = 'Press enter to continue...'): bool
    {
        return (new PausePrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\clear')) {
    /**
     * Clear the terminal.
     */
    function clear(): void
    {
        (new Clear)->display();
    }
}

if (! function_exists('\Hypervel\Prompts\suggest')) {
    /**
     * Prompt the user for text input with auto-completion.
     *
     * @param array<string>|Closure(string): (array<string>|Collection<int, string>)|Collection<int, string> $options
     */
    function suggest(string $label, array|Closure|Collection $options, string $placeholder = '', string $default = '', int $scroll = 5, bool|string $required = false, mixed $validate = null, string $hint = '', ?Closure $transform = null, string|Closure $info = ''): string
    {
        return (new SuggestPrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\search')) {
    /**
     * Allow the user to search for an option.
     *
     * @param Closure(string): array<int|string, string> $options
     * @param string|true $required
     * @return ($transform is null ? ($options is Closure(string): (array<string, string>|list<string>) ? string : int|string) : int|string)
     */
    function search(string $label, Closure $options, string $placeholder = '', int $scroll = 5, mixed $validate = null, string $hint = '', bool|string $required = true, ?Closure $transform = null, string|Closure $info = ''): int|string
    {
        return (new SearchPrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\multisearch')) {
    /**
     * Allow the user to search for multiple option.
     *
     * @param Closure(string): array<int|string, string> $options
     * @return ($transform is null ? ($options is Closure(string): (array<string, string>|list<string>) ? array<int, string> : array<int|string>) : array<int|string>)
     */
    function multisearch(string $label, Closure $options, string $placeholder = '', int $scroll = 5, bool|string $required = false, mixed $validate = null, string $hint = 'Use the space bar to select options.', ?Closure $transform = null, string|Closure $info = ''): array
    {
        return (new MultiSearchPrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\spin')) {
    /**
     * Render a spinner while the given callback is executing.
     *
     * @template TReturn of mixed
     *
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    function spin(Closure $callback, string $message = ''): mixed
    {
        return (new Spinner($message))->spin($callback);
    }
}

if (! function_exists('\Hypervel\Prompts\note')) {
    /**
     * Display a note.
     */
    function note(string $message, ?string $type = null): void
    {
        (new Note($message, $type))->display();
    }
}

if (! function_exists('\Hypervel\Prompts\callout')) {
    /**
     * Display a callout.
     *
     * @param array<int, ElementContract|string>|string $content
     */
    function callout(string $label, string|array $content, ?string $type = null, string $info = ''): void
    {
        (new Callout($label, $content, $type, $info))->display();
    }
}

if (! function_exists('\Hypervel\Prompts\error')) {
    /**
     * Display an error.
     */
    function error(string $message): void
    {
        (new Note($message, 'error'))->display();
    }
}

if (! function_exists('\Hypervel\Prompts\warning')) {
    /**
     * Display a warning.
     */
    function warning(string $message): void
    {
        (new Note($message, 'warning'))->display();
    }
}

if (! function_exists('\Hypervel\Prompts\alert')) {
    /**
     * Display an alert.
     */
    function alert(string $message): void
    {
        (new Note($message, 'alert'))->display();
    }
}

if (! function_exists('\Hypervel\Prompts\info')) {
    /**
     * Display an informational message.
     */
    function info(string $message): void
    {
        (new Note($message, 'info'))->display();
    }
}

if (! function_exists('\Hypervel\Prompts\intro')) {
    /**
     * Display an introduction.
     */
    function intro(string $message): void
    {
        (new Note($message, 'intro'))->display();
    }
}

if (! function_exists('\Hypervel\Prompts\outro')) {
    /**
     * Display a closing message.
     */
    function outro(string $message): void
    {
        (new Note($message, 'outro'))->display();
    }
}

if (! function_exists('\Hypervel\Prompts\notify')) {
    /**
     * Send a notification to the user. (macOS and Linux only).
     *
     * The icon option is Linux only. The subtitle and sound options are macOS only.
     *
     * @param string $subtitle macOS only
     * @param string $sound macOS only
     * @param string $icon Linux only
     */
    function notify(string $title, string $body = '', string $subtitle = '', string $sound = '', string $icon = ''): void
    {
        (new NotifyPrompt(...get_defined_vars()))->display();
    }
}

if (! function_exists('\Hypervel\Prompts\table')) {
    /**
     * Display a table.
     *
     * @param array<int, array<int, string>|string>|Collection<int, array<int, string>|string> $headers
     * @param array<int, array<int, string>>|Collection<int, array<int, string>> $rows
     *
     * @phpstan-param ($rows is null ? list<list<string>>|Collection<int, list<string>> : list<string|list<string>>|Collection<int, string|list<string>>) $headers
     */
    function table(array|Collection $headers = [], array|Collection|null $rows = null): void
    {
        (new Table($headers, $rows))->display();
    }
}

if (! function_exists('\Hypervel\Prompts\grid')) {
    /**
     * Display a grid.
     *
     * @param array<int, string>|Collection<int, string> $items
     */
    function grid(array|Collection $items = [], ?int $maxWidth = null): void
    {
        (new Grid($items, $maxWidth))->display();
    }
}

if (! function_exists('\Hypervel\Prompts\progress')) {
    /**
     * Display a progress bar.
     *
     * @template TSteps of iterable<mixed>|int
     * @template TReturn
     *
     * @param TSteps $steps
     * @param ?Closure((TSteps is int ? int : value-of<TSteps>), Progress<TSteps>): TReturn $callback
     * @return ($callback is null ? Progress<TSteps> : array<TReturn>)
     */
    function progress(string $label, int|iterable $steps, ?Closure $callback = null, string $hint = ''): array|Progress
    {
        $progress = new Progress($label, $steps, $hint);

        if ($callback !== null) {
            return $progress->map($callback);
        }

        return $progress;
    }
}

if (! function_exists('\Hypervel\Prompts\form')) {
    function form(): FormBuilder
    {
        return new FormBuilder;
    }
}

if (! function_exists('\Hypervel\Prompts\title')) {
    /**
     * Update the title of the terminal.
     */
    function title(string $title): void
    {
        (new Title($title))->display();
    }
}

if (! function_exists('\Hypervel\Prompts\stream')) {
    /**
     * Display a stream of text.
     */
    function stream(): Stream
    {
        return new Stream;
    }
}

if (! function_exists('\Hypervel\Prompts\task')) {
    /**
     * Display a task with a spinner and live output.
     *
     * @template TReturn of mixed
     *
     * @param Closure(Logger): TReturn $callback
     * @return TReturn
     */
    function task(string $label, Closure $callback, ?int $limit = null, bool $keepSummary = false, ?string $subLabel = null): mixed
    {
        return (new Task($label, $limit ?? 10, $keepSummary, $subLabel))->run($callback);
    }
}

if (! function_exists('\Hypervel\Prompts\datepicker')) {
    /**
     * Prompt the user for a date.
     *
     * @return ($transform is null ? null|DateTimeImmutable : mixed)
     */
    function datepicker(
        string $label,
        DateTimeInterface|string|null $default = null,
        DateTimeInterface|string|null $min = null,
        DateTimeInterface|string|null $max = null,
        bool|string $required = false,
        mixed $validate = null,
        ?string $hint = null,
        ?Closure $transform = null,
    ): mixed {
        return (new DatePickerPrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\datetimepicker')) {
    /**
     * Prompt the user for a date and time.
     *
     * @return ($transform is null ? null|DateTimeImmutable : mixed)
     */
    function datetimepicker(
        string $label,
        DateTimeInterface|string|null $default = null,
        DateTimeInterface|string|null $min = null,
        DateTimeInterface|string|null $max = null,
        bool|string $required = false,
        mixed $validate = null,
        ?string $hint = null,
        ?Closure $transform = null,
        bool $withSeconds = false,
        bool $use12Hours = false,
    ): mixed {
        return (new DateTimePickerPrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\timepicker')) {
    /**
     * Prompt the user for a time.
     *
     * @return ($transform is null ? null|DateTimeImmutable : mixed)
     */
    function timepicker(
        string $label,
        DateTimeInterface|string|null $default = null,
        DateTimeInterface|string|null $min = null,
        DateTimeInterface|string|null $max = null,
        bool|string $required = false,
        mixed $validate = null,
        ?string $hint = null,
        ?Closure $transform = null,
        bool $withSeconds = false,
        bool $use12Hours = false,
    ): mixed {
        return (new TimePickerPrompt(...get_defined_vars()))->prompt();
    }
}

if (! function_exists('\Hypervel\Prompts\datatable')) {
    /**
     * Display an interactive data table.
     *
     * @template TKey of array-key
     *
     * @param array<int, array<int, string>|string>|Collection<int, array<int, string>|string> $headers
     * @param null|array<TKey, array<int, string>>|Collection<TKey, array<int, string>> $rows
     *
     * @phpstan-param ($rows is null ? list<list<string>>|Collection<int, list<string>> : list<string|list<string>>|Collection<int, string|list<string>>) $headers
     */
    function datatable(
        array|Collection $headers = [],
        array|Collection|null $rows = null,
        int $scroll = 10,
        string $label = '',
        string $hint = '',
        bool|string $required = false,
        mixed $validate = null,
        ?Closure $transform = null,
        ?Closure $filter = null,
    ): mixed {
        return (new DataTablePrompt(
            headers: $headers,
            rows: $rows,
            scroll: $scroll,
            label: $label,
            hint: $hint,
            required: $required,
            validate: $validate,
            transform: $transform,
            filter: $filter,
        ))->prompt();
    }
}
