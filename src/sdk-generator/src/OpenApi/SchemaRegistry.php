<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use Generator;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;

use function str_contains;
use function str_starts_with;
use function strlen;
use function strtr;
use function substr;

readonly class SchemaRegistry
{
    private ?SourceTarget $source;

    private string $prefix;

    /**
     * Keep component-name lookup local to the configured entry document.
     */
    public function __construct(public SourceTarget $entry, OpenApiVersion $version)
    {
        $this->source = $version === OpenApiVersion::Swagger20
            ? $entry->get('definitions')
            : $entry->get('components')?->get('schemas');
        $this->prefix = $version === OpenApiVersion::Swagger20 ? '/definitions/' : '/components/schemas/';
    }

    /**
     * Find an entry schema without following its references or interpreting its shape.
     */
    public function find(string $name): ?SourceTarget
    {
        return $this->registry()?->get($name);
    }

    /**
     * Return a target's declared name without inspecting unrelated components.
     */
    public function name(SourceTarget $target): ?string
    {
        if ($target->address->file !== $this->entry->address->file || ! str_starts_with($target->address->pointer, $this->prefix)) {
            return null;
        }

        $token = substr($target->address->pointer, strlen($this->prefix));

        return str_contains($token, '/') ? null : strtr($token, ['~1' => '/', '~0' => '~']);
    }

    /**
     * Iterate declared names without loading their schemas.
     *
     * @return Generator<string, SourceTarget>
     */
    public function all(): Generator
    {
        $registry = $this->registry();

        if ($registry === null) {
            return;
        }

        foreach ($registry->node->members() as $name => $node) {
            yield (string) $name => new SourceTarget($node, $registry->address->child($name));
        }
    }

    /**
     * Validate the registry only when its members are consumed.
     */
    private function registry(): ?SourceTarget
    {
        if ($this->source !== null && $this->source->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException('The schema registry must be an object.', $this->source->node->location);
        }

        return $this->source;
    }
}
