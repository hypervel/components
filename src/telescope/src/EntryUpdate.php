<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use function array_merge;
use function array_unique;
use function array_values;

class EntryUpdate
{
    /**
     * The changes to be applied on the tags.
     *
     * @var array{removed: list<string>, added: list<string>}
     */
    public array $tagsChanges = ['removed' => [], 'added' => []];

    /**
     * Create a new incoming entry instance.
     *
     * @param string $uuid the entry's UUID
     * @param string $type the entry's type
     * @param array<string, mixed> $changes the properties that should be updated on the entry
     */
    public function __construct(
        public string $uuid,
        public string $type,
        public array $changes
    ) {
    }

    /**
     * Create a new entry update instance.
     */
    public static function make(mixed ...$arguments): static
    {
        return new static(...$arguments);
    }

    /**
     * Set the properties that should be updated.
     *
     * @param array<string, mixed> $changes
     * @return $this
     */
    public function change(array $changes): static
    {
        $this->changes = array_merge($this->changes, $changes);

        return $this;
    }

    /**
     * Add tags to the entry.
     *
     * @param array<array-key, string> $tags
     * @return $this
     */
    public function addTags(array $tags): static
    {
        foreach ($tags as $tag) {
            $this->tagsChanges['added'][] = $tag;
        }

        $this->tagsChanges['added'] = array_values(array_unique($this->tagsChanges['added']));

        return $this;
    }

    /**
     * Remove tags from the entry.
     *
     * @param array<array-key, string> $tags
     * @return $this
     */
    public function removeTags(array $tags): static
    {
        foreach ($tags as $tag) {
            $this->tagsChanges['removed'][] = $tag;
        }

        $this->tagsChanges['removed'] = array_values(array_unique($this->tagsChanges['removed']));

        return $this;
    }
}
