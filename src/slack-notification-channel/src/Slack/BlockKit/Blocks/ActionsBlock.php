<?php

declare(strict_types=1);

namespace Hypervel\Notifications\Slack\BlockKit\Blocks;

use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Notifications\Slack\BlockKit\Elements\ButtonElement;
use Hypervel\Notifications\Slack\BlockKit\Elements\Selects\StaticSelectElement;
use Hypervel\Notifications\Slack\BlockKit\Elements\Selects\UsersSelectElement;
use Hypervel\Notifications\Slack\Contracts\BlockContract;
use Hypervel\Notifications\Slack\Contracts\ElementContract;
use InvalidArgumentException;
use LogicException;

use function array_filter;
use function array_map;
use function array_merge;
use function count;
use function mb_strlen;

class ActionsBlock implements BlockContract
{
    /**
     * A string acting as a unique identifier for a block.
     *
     * If not specified, a block_id will be generated.
     *
     * You can use this block_id when you receive an interaction payload to identify the source of the action.
     */
    protected ?string $blockId = null;

    /**
     * An array of interactive element objects - buttons, select menus, overflow menus, or date pickers.
     *
     * There is a maximum of 25 elements in each action block.
     *
     * @var ElementContract[]
     */
    protected array $elements = [];

    /**
     * Set the block identifier.
     */
    public function id(string $id): static
    {
        $this->blockId = $id;

        return $this;
    }

    /**
     * Add a button element to the block.
     */
    public function button(string $text): ButtonElement
    {
        return tap(new ButtonElement($text), function (ButtonElement $button): void {
            $this->elements[] = $button;
        });
    }

    /**
     * Add a static select menu to the block.
     */
    public function staticSelect(string $text): StaticSelectElement
    {
        return tap(new StaticSelectElement($text), function (StaticSelectElement $select): void {
            $this->elements[] = $select;
        });
    }

    /**
     * Add a users select menu to the block.
     */
    public function usersSelect(string $text): UsersSelectElement
    {
        return tap(new UsersSelectElement($text), function (UsersSelectElement $select): void {
            $this->elements[] = $select;
        });
    }

    /**
     * Get the instance as an array.
     */
    public function toArray(): array
    {
        if ($this->blockId && mb_strlen($this->blockId, 'UTF-8') > 255) {
            throw new InvalidArgumentException('Maximum length for the block_id field is 255 characters.');
        }

        if (empty($this->elements)) {
            throw new LogicException('There must be at least one element in each actions block.');
        }

        if (count($this->elements) > 25) {
            throw new LogicException('There is a maximum of 25 elements in each actions block.');
        }

        $optionalFields = array_filter([
            'block_id' => $this->blockId,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        return array_merge([
            'type' => 'actions',
            'elements' => array_map(fn (Arrayable $element): array => $element->toArray(), $this->elements),
        ], $optionalFields);
    }
}
