<?php

declare(strict_types=1);

namespace Hypervel\Ai\Responses;

use Countable;
use Hypervel\Ai\Responses\Concerns\HasRawResponse;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\Data\Usage;
use Hypervel\Contracts\Support\Arrayable;
use IteratorAggregate;
use JsonSerializable;
use Traversable;

use function count;

/**
 * @implements IteratorAggregate<int, array<int, float|int>>
 */
class EmbeddingsResponse implements Arrayable, Countable, IteratorAggregate, JsonSerializable
{
    use HasRawResponse;

    /**
     * Create a new embeddings response instance.
     *
     * @param array<int, array<int, float|int>> $embeddings
     */
    public function __construct(public array $embeddings, public Usage $usage, public Meta $meta)
    {
    }

    /**
     * Get the first set of embeddings in the response.
     *
     * @return array<int, float|int>
     */
    public function first(): array
    {
        return $this->embeddings[0];
    }

    /**
     * @return array{embeddings: array<int, array<int, float|int>>, usage: Usage, meta: Meta}
     */
    public function toArray(): array
    {
        return [
            'embeddings' => $this->embeddings,
            'usage' => $this->usage,
            'meta' => $this->meta,
        ];
    }

    /**
     * Get the JSON serializable representation of the instance.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Get the number of generated embeddings in the response.
     */
    public function count(): int
    {
        return count($this->embeddings);
    }

    /**
     * Get an iterator for the object.
     *
     * @return Traversable<int, array<int, float|int>>
     */
    public function getIterator(): Traversable
    {
        foreach ($this->embeddings as $embedding) {
            yield $embedding;
        }
    }
}
