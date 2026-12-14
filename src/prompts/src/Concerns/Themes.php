<?php

declare(strict_types=1);

namespace Hypervel\Prompts\Concerns;

use Hypervel\Prompts\AutoCompletePrompt;
use Hypervel\Prompts\Callout;
use Hypervel\Prompts\Clear;
use Hypervel\Prompts\ConfirmPrompt;
use Hypervel\Prompts\DataTablePrompt;
use Hypervel\Prompts\DatePickerPrompt;
use Hypervel\Prompts\DateTimePickerPrompt;
use Hypervel\Prompts\Grid;
use Hypervel\Prompts\MultiSearchPrompt;
use Hypervel\Prompts\MultiSelectPrompt;
use Hypervel\Prompts\Note;
use Hypervel\Prompts\NumberPrompt;
use Hypervel\Prompts\PasswordPrompt;
use Hypervel\Prompts\PausePrompt;
use Hypervel\Prompts\Progress;
use Hypervel\Prompts\Prompt;
use Hypervel\Prompts\SearchPrompt;
use Hypervel\Prompts\SelectPrompt;
use Hypervel\Prompts\Spinner;
use Hypervel\Prompts\Stream;
use Hypervel\Prompts\SuggestPrompt;
use Hypervel\Prompts\Table;
use Hypervel\Prompts\Task;
use Hypervel\Prompts\TextareaPrompt;
use Hypervel\Prompts\TextPrompt;
use Hypervel\Prompts\Themes\Default\AutoCompletePromptRenderer;
use Hypervel\Prompts\Themes\Default\CalloutRenderer;
use Hypervel\Prompts\Themes\Default\ClearRenderer;
use Hypervel\Prompts\Themes\Default\ConfirmPromptRenderer;
use Hypervel\Prompts\Themes\Default\DataTableRenderer;
use Hypervel\Prompts\Themes\Default\DatePickerPromptRenderer;
use Hypervel\Prompts\Themes\Default\GridRenderer;
use Hypervel\Prompts\Themes\Default\MultiSearchPromptRenderer;
use Hypervel\Prompts\Themes\Default\MultiSelectPromptRenderer;
use Hypervel\Prompts\Themes\Default\NoteRenderer;
use Hypervel\Prompts\Themes\Default\NumberPromptRenderer;
use Hypervel\Prompts\Themes\Default\PasswordPromptRenderer;
use Hypervel\Prompts\Themes\Default\PausePromptRenderer;
use Hypervel\Prompts\Themes\Default\ProgressRenderer;
use Hypervel\Prompts\Themes\Default\SearchPromptRenderer;
use Hypervel\Prompts\Themes\Default\SelectPromptRenderer;
use Hypervel\Prompts\Themes\Default\SpinnerRenderer;
use Hypervel\Prompts\Themes\Default\StreamRenderer;
use Hypervel\Prompts\Themes\Default\SuggestPromptRenderer;
use Hypervel\Prompts\Themes\Default\TableRenderer;
use Hypervel\Prompts\Themes\Default\TaskRenderer;
use Hypervel\Prompts\Themes\Default\TextareaPromptRenderer;
use Hypervel\Prompts\Themes\Default\TextPromptRenderer;
use Hypervel\Prompts\Themes\Default\TimePickerPromptRenderer;
use Hypervel\Prompts\Themes\Default\TitleRenderer;
use Hypervel\Prompts\TimePickerPrompt;
use Hypervel\Prompts\Title;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use InvalidArgumentException;

use function get_class;

trait Themes
{
    /**
     * The default theme name.
     */
    protected const string DEFAULT_THEME = 'default';

    /**
     * The default theme registry.
     *
     * @var array<string, array<class-string<Prompt>, class-string<callable&object>>>
     */
    protected const array DEFAULT_THEMES = [
        self::DEFAULT_THEME => [
            TextPrompt::class => TextPromptRenderer::class,
            NumberPrompt::class => NumberPromptRenderer::class,
            TextareaPrompt::class => TextareaPromptRenderer::class,
            PasswordPrompt::class => PasswordPromptRenderer::class,
            SelectPrompt::class => SelectPromptRenderer::class,
            MultiSelectPrompt::class => MultiSelectPromptRenderer::class,
            ConfirmPrompt::class => ConfirmPromptRenderer::class,
            PausePrompt::class => PausePromptRenderer::class,
            SearchPrompt::class => SearchPromptRenderer::class,
            MultiSearchPrompt::class => MultiSearchPromptRenderer::class,
            SuggestPrompt::class => SuggestPromptRenderer::class,
            Spinner::class => SpinnerRenderer::class,
            Note::class => NoteRenderer::class,
            Table::class => TableRenderer::class,
            Progress::class => ProgressRenderer::class,
            Clear::class => ClearRenderer::class,
            Grid::class => GridRenderer::class,
            AutoCompletePrompt::class => AutoCompletePromptRenderer::class,
            Title::class => TitleRenderer::class,
            Stream::class => StreamRenderer::class,
            Task::class => TaskRenderer::class,
            DataTablePrompt::class => DataTableRenderer::class,
            Callout::class => CalloutRenderer::class,
            DatePickerPrompt::class => DatePickerPromptRenderer::class,
            DateTimePickerPrompt::class => DatePickerPromptRenderer::class,
            TimePickerPrompt::class => TimePickerPromptRenderer::class,
        ],
    ];

    /**
     * The name of the active theme.
     */
    protected static string $theme = self::DEFAULT_THEME;

    /**
     * The available themes.
     *
     * @var array<string, array<class-string<Prompt>, class-string<callable&object>>>
     */
    protected static array $themes = self::DEFAULT_THEMES;

    /**
     * Get or set the active theme.
     *
     * A given theme persists in a static property for the worker lifetime and
     * applies to every subsequent prompt render.
     *
     * @throws InvalidArgumentException
     */
    #[BootOnly(whenNotDefault: 'name')]
    public static function theme(?string $name = null): string
    {
        if ($name === null) {
            return static::$theme;
        }

        if (! isset(static::$themes[$name])) {
            throw new InvalidArgumentException("Prompt theme [{$name}] not found.");
        }

        return static::$theme = $name;
    }

    /**
     * Add a new theme.
     *
     * Themes persist in a static property for the worker lifetime and are
     * available to every subsequent prompt render.
     *
     * @param array<class-string<Prompt>, class-string<callable&object>> $renderers
     */
    #[BootOnly]
    public static function addTheme(string $name, array $renderers): void
    {
        if ($name === self::DEFAULT_THEME) {
            throw new InvalidArgumentException('The default theme cannot be overridden.');
        }

        static::$themes[$name] = $renderers;
    }

    /**
     * Get the renderer for the current prompt.
     */
    protected function getRenderer(): callable
    {
        $class = get_class($this);
        $renderer = static::$themes[static::$theme][$class] ?? static::$themes[self::DEFAULT_THEME][$class] ?? null;

        if ($renderer === null) {
            throw new InvalidArgumentException("Prompt renderer for [{$class}] not found.");
        }

        return new $renderer($this, static::output()->getFormatter());
    }

    /**
     * Render the prompt using the active theme.
     */
    protected function renderTheme(): string
    {
        $renderer = $this->getRenderer();

        return $renderer($this);
    }

    /**
     * Reset theme state to defaults.
     *
     * Clears worker-wide prompt theme configuration; concurrent prompts may
     * render with different themes depending on timing.
     */
    #[BootOrTestsOnly]
    public static function resetTheme(): void
    {
        static::$theme = self::DEFAULT_THEME;
        static::$themes = self::DEFAULT_THEMES;
    }
}
