<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Storage;

use Hypervel\Http\Request;

class EntryQueryOptions
{
    /**
     * The batch ID that entries should belong to.
     */
    public ?string $batchId = null;

    /**
     * The tag that must belong to retrieved entries.
     */
    public ?string $tag = null;

    /**
     * Whether the tag should be matched literally instead of as a search expression.
     */
    public bool $exactTag = false;

    /**
     * The family hash that must belong to retrieved entries.
     */
    public ?string $familyHash = null;

    /**
     * The ID that all retrieved entries should be less than.
     */
    public int|string|null $beforeSequence = null;

    /**
     * The list of UUIDs of entries to retrieve.
     *
     * @var null|array<int, string>
     */
    public ?array $uuids = null;

    /**
     * The number of entries to retrieve.
     */
    public int $limit = 50;

    /**
     * Create new entry query options from the incoming request.
     */
    public static function fromRequest(Request $request): static
    {
        return (new static)
            ->batchId($request->batch_id)
            ->uuids($request->uuids)
            ->beforeSequence($request->before)
            ->tag($request->tag)
            ->exactTag($request->boolean('exact_tag'))
            ->familyHash($request->family_hash)
            ->limit((int) ($request->take ?? 50));
    }

    /**
     * Create new entry query options for the given batch ID.
     */
    public static function forBatchId(?string $batchId): static
    {
        return (new static)->batchId($batchId);
    }

    /**
     * Set the batch ID for the query.
     *
     * @return $this
     */
    public function batchId(?string $batchId): static
    {
        $this->batchId = $batchId;

        return $this;
    }

    /**
     * Set the list of UUIDs of entries to retrieve.
     *
     * @param null|array<int, string> $uuids
     * @return $this
     */
    public function uuids(?array $uuids): static
    {
        $this->uuids = $uuids;

        return $this;
    }

    /**
     * Set the ID that all retrieved entries should be less than.
     *
     * @return $this
     */
    public function beforeSequence(int|string|null $id): static
    {
        $this->beforeSequence = $id === '' ? null : $id;

        return $this;
    }

    /**
     * Set the tag that must belong to retrieved entries.
     *
     * @return $this
     */
    public function tag(?string $tag): static
    {
        $this->tag = $tag === '' ? null : $tag;

        return $this;
    }

    /**
     * Match the tag literally instead of as a search expression.
     *
     * @return $this
     */
    public function exactTag(bool $exactTag = true): static
    {
        $this->exactTag = $exactTag;

        return $this;
    }

    /**
     * Set the family hash that must belong to retrieved entries.
     *
     * @return $this
     */
    public function familyHash(?string $familyHash): static
    {
        $this->familyHash = $familyHash;

        return $this;
    }

    /**
     * Set the number of entries that should be retrieved.
     *
     * @return $this
     */
    public function limit(int $limit): static
    {
        $this->limit = $limit;

        return $this;
    }
}
