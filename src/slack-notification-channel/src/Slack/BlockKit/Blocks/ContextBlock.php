<?php

declare(strict_types=1);

namespace Hypervel\Notifications\Slack\BlockKit\Blocks;

use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Notifications\Slack\BlockKit\Composites\TextObject;
use Hypervel\Notifications\Slack\BlockKit\Elements\ImageElement;
use Hypervel\Notifications\Slack\Contracts\BlockContract;
use Hypervel\Notifications\Slack\Contracts\ElementContract;
use InvalidArgumentException;
use LogicException;

use function array_filter;
use function array_map;
use function array_merge;
use function count;
use function mb_strlen;

class ContextBlock implements BlockContract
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
     * An array of image elements and text objects.
     *
     * Maximum number of items is 10.
     *
     * @var array<ElementContract|TextObject>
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
     * Add an image element to the block.
     */
    public function image(string $imageUrl, ?string $altText = null): ImageElement
    {
        return tap(new ImageElement($imageUrl, $altText), function (ImageElement $element): void {
            $this->elements[] = $element;
        });
    }

    /**
     * Add a text element to the block.
     */
    public function text(string $text): TextObject
    {
        return tap(new TextObject($text), function (TextObject $element): void {
            $this->elements[] = $element;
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
            throw new LogicException('There must be at least one element in each context block.');
        }

        if (count($this->elements) > 10) {
            throw new LogicException('There is a maximum of 10 elements in each context block.');
        }

        $optionalFields = array_filter([
            'block_id' => $this->blockId,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        return array_merge([
            'type' => 'context',
            'elements' => array_map(fn (Arrayable $element): array => $element->toArray(), $this->elements),
        ], $optionalFields);
    }
}
