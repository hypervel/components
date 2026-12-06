<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Countable;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Contracts\Support\MessageBag as MessageBagContract;
use Hypervel\Contracts\Support\MessageProvider;
use JsonException;
use JsonSerializable;
use Stringable;

use function array_first;
use function array_key_exists;
use function array_keys;
use function array_unique;
use function count;
use function func_get_args;
use function in_array;
use function is_array;
use function is_int;
use function is_null;
use function json_encode;
use function str_contains;
use function str_replace;

class MessageBag implements Countable, Jsonable, JsonSerializable, MessageBagContract, MessageProvider, Stringable, Transient
{
    /**
     * All of the registered messages.
     *
     * @var array<array-key, array<string>>
     */
    protected array $messages = [];

    /**
     * Default format for message output.
     */
    protected string $format = ':message';

    /**
     * Create a new message bag instance.
     *
     * @param array<array-key, array<string>|Arrayable|string> $messages
     */
    public function __construct(array $messages = [])
    {
        foreach ($messages as $key => $value) {
            $value = $value instanceof Arrayable ? $value->toArray() : (array) $value;

            $this->messages[$key] = array_unique($value);
        }
    }

    /**
     * Get the keys present in the message bag.
     *
     * @return list<array-key>
     */
    public function keys(): array
    {
        return array_keys($this->messages);
    }

    /**
     * Add a message to the message bag.
     *
     * @return $this
     */
    public function add(string $key, string $message): static
    {
        if ($this->isUnique($key, $message)) {
            $this->messages[$key][] = $message;
        }

        return $this;
    }

    /**
     * Add a message to the message bag if the given conditional is "true".
     *
     * @return $this
     */
    public function addIf(bool $boolean, string $key, string $message): static
    {
        return $boolean ? $this->add($key, $message) : $this;
    }

    /**
     * Determine if a key and message combination already exists.
     */
    protected function isUnique(string $key, string $message): bool
    {
        return ! isset($this->messages[$key]) || ! in_array($message, $this->messages[$key]);
    }

    /**
     * Merge a new array of messages into the message bag.
     *
     * @param array<array-key, array<string>|string>|MessageProvider $messages
     * @return $this
     */
    public function merge(MessageProvider|array $messages): static
    {
        if ($messages instanceof MessageProvider) {
            $messages = $messages->getMessageBag()->getMessages();
        }

        foreach ($messages as $key => $fieldMessages) {
            $this->messages[$key] ??= [];

            foreach ((array) $fieldMessages as $messageKey => $message) {
                // A message key already used for this field is appended instead of nesting both messages.
                if (is_int($messageKey) || array_key_exists($messageKey, $this->messages[$key])) {
                    $this->messages[$key][] = $message;
                } else {
                    $this->messages[$key][$messageKey] = $message;
                }
            }
        }

        return $this;
    }

    /**
     * Determine if messages exist for all of the given keys.
     *
     * @param null|array<string>|string $key
     */
    public function has(array|string|null $key = null): bool
    {
        if ($this->isEmpty()) {
            return false;
        }

        if (is_null($key)) {
            return $this->any();
        }

        $keys = is_array($key) ? $key : func_get_args();

        // Keep this loop to avoid an extra callback per item.
        foreach ($keys as $key) {
            if ($this->first($key) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if messages exist for any of the given keys.
     *
     * @param null|array<string>|string $keys
     */
    public function hasAny(array|string|null $keys = []): bool
    {
        if ($this->isEmpty()) {
            return false;
        }

        $keys = is_array($keys) ? $keys : func_get_args();

        // Keep this loop to avoid an extra callback per item.
        foreach ($keys as $key) {
            if ($this->has($key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if messages don't exist for all of the given keys.
     *
     * @param null|array<string>|string $key
     */
    public function missing(array|string|null $key = null): bool
    {
        $keys = is_array($key) ? $key : func_get_args();

        return ! $this->hasAny($keys);
    }

    /**
     * Get the first message from the message bag for a given key.
     */
    public function first(?string $key = null, ?string $format = null): string
    {
        $messages = is_null($key) ? $this->all($format) : $this->get($key, $format);

        $firstMessage = Arr::first($messages, null, '');

        return is_array($firstMessage) ? array_first($firstMessage) : $firstMessage;
    }

    /**
     * Get all of the messages from the message bag for a given key.
     *
     * @return array<array-key, array<string>>|array<string>
     */
    public function get(string $key, ?string $format = null): array
    {
        // If the message exists in the message bag, we will transform it and return
        // the message. Otherwise, we will check if the key is implicit & collect
        // all the messages that match the given key and output it as an array.
        if (array_key_exists($key, $this->messages)) {
            return $this->transform(
                $this->messages[$key],
                $this->checkFormat($format),
                $key
            );
        }

        if (str_contains($key, '*')) {
            return $this->getMessagesForWildcardKey($key, $format);
        }

        return [];
    }

    /**
     * Get the messages for a wildcard key.
     *
     * @return array<array-key, array<string>>
     */
    protected function getMessagesForWildcardKey(string $key, ?string $format): array
    {
        return (new Collection($this->messages))
            ->filter(fn ($messages, $messageKey) => Str::is($key, $messageKey))
            ->map(function ($messages, $messageKey) use ($format) {
                return $this->transform($messages, $this->checkFormat($format), $messageKey);
            })
            ->all();
    }

    /**
     * Get all of the messages for every key in the message bag.
     *
     * @return array<string>
     */
    public function all(?string $format = null): array
    {
        $format = $this->checkFormat($format);

        $all = [];

        foreach ($this->messages as $key => $messages) {
            // Append individually: merging would collapse keyed messages shared by different
            // fields, and spreading into array_push() would treat those keys as named arguments.
            foreach ($this->transform($messages, $format, $key) as $message) {
                $all[] = $message;
            }
        }

        return $all;
    }

    /**
     * Get all of the unique messages for every key in the message bag.
     *
     * @return array<string>
     */
    public function unique(?string $format = null): array
    {
        return array_unique($this->all($format));
    }

    /**
     * Remove a message from the message bag.
     *
     * @return $this
     */
    public function forget(string $key): static
    {
        unset($this->messages[$key]);

        return $this;
    }

    /**
     * Format an array of messages.
     *
     * @param array<string> $messages
     * @return array<string>
     */
    protected function transform(array $messages, string $format, int|string $messageKey): array
    {
        if ($format === ':message') {
            return $messages;
        }

        return (new Collection($messages))
            ->map(function ($message) use ($format, $messageKey) {
                // We will simply spin through the given messages and transform each one
                // replacing the :message place holder with the real message allowing
                // the messages to be easily formatted to each developer's desires.
                return str_replace([':message', ':key'], [$message, $messageKey], $format);
            })->all();
    }

    /**
     * Get the appropriate format based on the given format.
     */
    protected function checkFormat(?string $format): string
    {
        return $format ?: $this->format;
    }

    /**
     * Get the raw messages in the message bag.
     *
     * @return array<array-key, array<string>>
     */
    public function messages(): array
    {
        return $this->messages;
    }

    /**
     * Get the raw messages in the message bag.
     *
     * @return array<array-key, array<string>>
     */
    public function getMessages(): array
    {
        return $this->messages();
    }

    /**
     * Get the messages for the instance.
     */
    public function getMessageBag(): MessageBagContract
    {
        return $this;
    }

    /**
     * Get the default message format.
     */
    public function getFormat(): string
    {
        return $this->format;
    }

    /**
     * Set the default message format.
     *
     * @return $this
     */
    public function setFormat(string $format = ':message'): static
    {
        $this->format = $format;

        return $this;
    }

    /**
     * Determine if the message bag has any messages.
     */
    public function isEmpty(): bool
    {
        return ! $this->any();
    }

    /**
     * Determine if the message bag has any messages.
     */
    public function isNotEmpty(): bool
    {
        return $this->any();
    }

    /**
     * Determine if the message bag has any messages.
     */
    public function any(): bool
    {
        foreach ($this->messages as $messages) {
            if ($messages !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the number of messages in the message bag.
     */
    public function count(): int
    {
        return count($this->messages, COUNT_RECURSIVE) - count($this->messages);
    }

    /**
     * Get the instance as an array.
     *
     * @return array<array-key, array<string>>
     */
    public function toArray(): array
    {
        return $this->getMessages();
    }

    /**
     * Convert the object into something JSON serializable.
     *
     * @return array<array-key, array<string>>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Convert the object to its JSON representation.
     *
     * @throws JsonException
     */
    public function toJson(int $options = 0): string
    {
        return json_encode($this->jsonSerialize(), $options | JSON_THROW_ON_ERROR);
    }

    /**
     * Convert the object to pretty print formatted JSON.
     *
     * @throws JsonException
     */
    public function toPrettyJson(int $options = 0): string
    {
        return $this->toJson(JSON_PRETTY_PRINT | $options);
    }

    /**
     * Convert the message bag to its string representation.
     */
    public function __toString(): string
    {
        return $this->toJson();
    }
}
