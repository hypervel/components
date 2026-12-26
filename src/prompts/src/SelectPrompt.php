<?php

declare(strict_types=1);

namespace Hypervel\Prompts;

use Closure;
use Hypervel\Support\Collection;
use InvalidArgumentException;

use function array_is_list;
use function array_keys;
use function array_map;
use function array_search;
use function array_slice;
use function array_values;
use function count;

class SelectPrompt extends Prompt
{
    use Concerns\HasInfo;
    use Concerns\Scrolling;

    /**
     * The options for the select prompt.
     *
     * @var array<int|string, string>
     */
    public array $options;

    /**
     * Create a new SelectPrompt instance.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, string>|Collection<TKey, string> $options
     */
    public function __construct(
        public string $label,
        array|Collection $options,
        public int|string|null $default = null,
        public int $scroll = 5,
        public mixed $validate = null,
        public string $hint = '',
        public bool|string $required = true,
        public ?Closure $transform = null,
        public string|Closure $info = '',
    ) {
        if ($this->required === false) {
            throw new InvalidArgumentException('Argument [required] must be true or a string.');
        }

        $this->options = $options instanceof Collection ? $options->all() : $options;

        if ($this->default !== null) {
            $choices = array_is_list($this->options) ? $this->options : array_keys($this->options);

            $this->initializeScrolling(array_search((string) $this->default, array_map(strval(...), $choices), true) ?: 0);
            $this->scrollToHighlighted(count($this->options));
        } else {
            $this->initializeScrolling(0);
        }

        $this->on('key', fn ($key) => match ($key) {
            Key::UP, Key::UP_ARROW, Key::LEFT, Key::LEFT_ARROW, Key::SHIFT_TAB, Key::CTRL_P, Key::CTRL_B, 'k', 'h' => $this->highlightPrevious(count($this->options)),
            Key::DOWN, Key::DOWN_ARROW, Key::RIGHT, Key::RIGHT_ARROW, Key::TAB, Key::CTRL_N, Key::CTRL_F, 'j', 'l' => $this->highlightNext(count($this->options)),
            Key::oneOf([Key::HOME, Key::CTRL_A], $key) => $this->highlight(0),
            Key::oneOf([Key::END, Key::CTRL_E], $key) => $this->highlight(count($this->options) - 1),
            Key::ENTER => $this->submit(),
            default => null,
        });
    }

    /**
     * Get the value of the highlighted option.
     */
    public function highlightedValue(): int|string|null
    {
        if (array_is_list($this->options)) {
            // @phpstan-ignore offsetAccess.invalidOffset (this prompt always highlights an option)
            return $this->options[$this->highlighted] ?? null;
        }

        // @phpstan-ignore offsetAccess.invalidOffset (this prompt always highlights an option)
        return array_keys($this->options)[$this->highlighted] ?? null;
    }

    /**
     * Get the selected value.
     */
    public function value(): int|string|null
    {
        if (static::isInteractive() === false) {
            return $this->default;
        }

        return $this->highlightedValue();
    }

    /**
     * Get the selected label.
     */
    public function label(): ?string
    {
        // @phpstan-ignore offsetAccess.invalidOffset (this prompt always highlights an option)
        return array_values($this->options)[$this->highlighted] ?? null;
    }

    /**
     * The currently visible options.
     *
     * @return array<int|string, string>
     */
    public function visible(): array
    {
        return array_slice($this->options, $this->firstVisible, $this->scroll, preserve_keys: true);
    }

    /**
     * Determine whether the given value is invalid when the prompt is required.
     */
    protected function isInvalidWhenRequired(mixed $value): bool
    {
        return $value === null;
    }
}
