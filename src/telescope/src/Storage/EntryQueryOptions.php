<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Storage;

use Hypervel\Http\Request;

use function array_filter;
use function is_string;
use function trim;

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
    public ?int $beforeSequence = null;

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
        // The batch and entry IDs are UUID columns, which PostgreSQL refuses to compare with anything else.
        $input = $request->validate([
            'batch_id' => ['nullable', 'uuid'],
            'uuids' => ['nullable', 'list'],
            'uuids.*' => ['required', 'uuid'],
            'before' => ['nullable', 'integer', 'min:1'],
            'tag' => ['nullable', 'string'],
            'family_hash' => ['nullable', 'string'],
            'take' => ['nullable', 'integer', 'min:1'],
        ]);

        // The dashboard sends an empty string for a filter that is not set. Validation skips a blank
        // string, so one made only of spaces is absent too, whether or not a middleware trimmed it.
        $input = array_filter($input, static fn (mixed $value): bool => $value !== null && (! is_string($value) || trim($value) !== ''));

        return (new static)
            ->batchId($input['batch_id'] ?? null)
            ->uuids($input['uuids'] ?? null)
            ->beforeSequence(isset($input['before']) ? (int) $input['before'] : null)
            ->tag($input['tag'] ?? null)
            ->exactTag($request->boolean('exact_tag'))
            ->familyHash($input['family_hash'] ?? null)
            ->limit((int) ($input['take'] ?? 50));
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
    public function beforeSequence(?int $id): static
    {
        $this->beforeSequence = $id;

        return $this;
    }

    /**
     * Set the tag that must belong to retrieved entries.
     *
     * @return $this
     */
    public function tag(?string $tag): static
    {
        $this->tag = $tag;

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
