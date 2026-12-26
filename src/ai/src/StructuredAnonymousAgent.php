<?php

declare(strict_types=1);

namespace Hypervel\Ai;

use Closure;
use Hypervel\Ai\Contracts\HasStructuredOutput;
use Hypervel\Ai\Contracts\HasTools;
use Hypervel\Ai\Messages\Message;
use Hypervel\Contracts\JsonSchema\JsonSchema;
use Laravel\SerializableClosure\SerializableClosure;

use function call_user_func;
use function iterator_to_array;

/**
 * @phpstan-import-type AgentToolInput from HasTools
 */
class StructuredAnonymousAgent extends AnonymousAgent implements HasStructuredOutput
{
    public ?SerializableClosure $schema;

    /**
     * Create an ad-hoc agent with a structured output schema.
     *
     * @param iterable<array-key, Message> $messages
     * @param iterable<array-key, AgentToolInput> $tools
     */
    public function __construct(
        public string $instructions,
        public iterable $messages,
        public iterable $tools,
        ?Closure $schema = null,
    ) {
        $this->messages = iterator_to_array($messages, false);
        $this->tools = iterator_to_array($tools, false);
        $this->schema = $schema instanceof Closure ? new SerializableClosure($schema) : null;
    }

    /**
     * Get the structured output schema.
     */
    public function schema(JsonSchema $schema): array
    {
        // @phpstan-ignore argument.type (`agent()` creates a structured agent only when a schema is given)
        return call_user_func($this->schema, $schema);
    }
}
