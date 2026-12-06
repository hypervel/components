<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server\Content;

use Hypervel\Mcp\Server\Concerns\HasMeta;
use Hypervel\Mcp\Server\Contracts\Content;
use Hypervel\Mcp\Server\Prompt;
use Hypervel\Mcp\Server\Resource;
use Hypervel\Mcp\Server\Tool;
use Hypervel\Support\Attributes\Unsupported;
use InvalidArgumentException;

use function array_key_exists;
use function is_string;

class EmbeddedResource implements Content
{
    use HasMeta;

    /**
     * Create an embedded resource.
     *
     * @param array<string, mixed> $resource
     * @param array<string, mixed> $annotations
     */
    public function __construct(
        protected array $resource,
        protected array $annotations = [],
    ) {
        if (! is_string($resource['uri'] ?? null)) {
            throw new InvalidArgumentException('Embedded resource contents require a [uri].');
        }

        if (array_key_exists('text', $resource) === array_key_exists('blob', $resource)) {
            throw new InvalidArgumentException('Embedded resource contents require either [text] or [blob], but not both.');
        }
    }

    /**
     * Format the embedded resource for a tool response.
     *
     * @return array<string, mixed>
     */
    public function toTool(Tool $tool): array
    {
        return $this->toArray();
    }

    /**
     * Format the embedded resource for a prompt response.
     *
     * @return array<string, mixed>
     */
    public function toPrompt(Prompt $prompt): array
    {
        return $this->toArray();
    }

    /**
     * Reject embedded resources in a resource response.
     *
     * @return array<string, mixed>
     */
    #[Unsupported]
    public function toResource(Resource $resource): array
    {
        throw new InvalidArgumentException(
            'EmbeddedResource content may not be used in resources.',
        );
    }

    /**
     * Get the embedded text, or the resource URI for blob contents.
     */
    public function __toString(): string
    {
        return (string) ($this->resource['text'] ?? $this->resource['uri']);
    }

    /**
     * Convert the embedded resource to an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'type' => 'resource',
            'resource' => $this->resource,
        ];

        if ($this->annotations !== []) {
            $data['annotations'] = $this->annotations;
        }

        return $this->mergeMeta($data);
    }
}
