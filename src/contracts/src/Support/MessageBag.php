<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Support;

use Countable;
use JsonException;
use JsonSerializable;
use Stringable;

/**
 * @extends Arrayable<array<array-key, array<array-key, string>>>
 */
interface MessageBag extends Arrayable, Countable, Jsonable, JsonSerializable, MessageProvider, Stringable
{
    /**
     * Get the keys present in the message bag.
     *
     * @return list<array-key>
     */
    public function keys(): array;

    /**
     * Add a message to the bag.
     *
     * @return $this
     */
    public function add(string $key, string $message): static;

    /**
     * Add a message to the bag if the given conditional is "true".
     *
     * @return $this
     */
    public function addIf(bool $boolean, string $key, string $message): static;

    /**
     * Merge a new array of messages into the bag.
     *
     * @param array<array-key, array<array-key, string>|string>|MessageProvider $messages
     * @return $this
     */
    public function merge(MessageProvider|array $messages): static;

    /**
     * Determine if messages exist for all of the given keys.
     *
     * @param null|array<array-key, string>|string $key
     */
    public function has(array|string|null $key = null): bool;

    /**
     * Determine if messages exist for any of the given keys.
     *
     * @param null|array<array-key, string>|string $keys
     */
    public function hasAny(array|string|null $keys = []): bool;

    /**
     * Determine if messages don't exist for all of the given keys.
     *
     * @param null|array<array-key, string>|string $key
     */
    public function missing(array|string|null $key = null): bool;

    /**
     * Get the first message from the bag for a given key.
     */
    public function first(?string $key = null, ?string $format = null): string;

    /**
     * Get all of the messages from the bag for a given key.
     *
     * @return array<array-key, array<array-key, string>>|array<array-key, string>
     */
    public function get(string $key, ?string $format = null): array;

    /**
     * Get all of the messages for every key in the bag.
     *
     * @return list<string>
     */
    public function all(?string $format = null): array;

    /**
     * Get all of the unique messages for every key in the bag.
     *
     * @return array<int, string>
     */
    public function unique(?string $format = null): array;

    /**
     * Remove a message from the bag.
     *
     * @return $this
     */
    public function forget(string $key): static;

    /**
     * Get the raw messages in the bag.
     *
     * @return array<array-key, array<array-key, string>>
     */
    public function messages(): array;

    /**
     * Get the raw messages in the bag.
     *
     * @return array<array-key, array<array-key, string>>
     */
    public function getMessages(): array;

    /**
     * Get the default message format.
     */
    public function getFormat(): string;

    /**
     * Set the default message format.
     *
     * @return $this
     */
    public function setFormat(string $format = ':message'): static;

    /**
     * Determine if the message bag has any messages.
     */
    public function isEmpty(): bool;

    /**
     * Determine if the message bag has any messages.
     */
    public function isNotEmpty(): bool;

    /**
     * Determine if the message bag has any messages.
     */
    public function any(): bool;

    /**
     * Convert the object into something JSON serializable.
     *
     * @return array<array-key, array<array-key, string>>
     */
    public function jsonSerialize(): array;

    /**
     * Convert the object to pretty print formatted JSON.
     *
     * @throws JsonException
     */
    public function toPrettyJson(int $options = 0): string;
}
