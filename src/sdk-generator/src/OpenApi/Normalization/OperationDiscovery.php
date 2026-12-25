<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\PathItem;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function in_array;
use function is_string;
use function ksort;
use function preg_match;
use function str_starts_with;
use function strtoupper;

class OperationDiscovery
{
    private const array METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch'];

    /**
     * Load only the operation fields required for selection.
     *
     * @return list<OperationMetadata>
     */
    public function discover(ReferenceResolver $references): array
    {
        $entry = $references->entry();
        $paths = $entry->get('paths');

        if ($paths === null) {
            if (in_array($references->version($entry), [OpenApiVersion::Swagger20, OpenApiVersion::OpenApi30], true)) {
                throw new InvalidOpenApiException('The entry document must declare a paths object.', $entry->node->location);
            }

            return [];
        }

        $this->requireKind($paths, SourceKind::Object, 'Paths must be an object.');
        $children = $paths->node->members();
        ksort($children, SORT_STRING);
        $operations = [];

        foreach ($children as $path => $node) {
            $path = (string) $path;

            if (str_starts_with($path, 'x-')) {
                continue;
            }

            if (! str_starts_with($path, '/')) {
                throw new InvalidOpenApiException('An API path must begin with a slash.', $node->location);
            }

            $item = $this->pathItem(new SourceTarget($node, $paths->address->child($path)), $references);

            foreach ($item->fields as $field => $target) {
                $version = $references->version($target);

                if (in_array($field, self::METHODS, true)
                    || ($field === 'trace' && $version !== OpenApiVersion::Swagger20)
                    || ($field === 'query' && $version === OpenApiVersion::OpenApi32)) {
                    $operations[] = $this->metadata($entry->node->location->source, $path, strtoupper($field), $target, $item, $references);
                }

                if ($field === 'additionalOperations' && $version === OpenApiVersion::OpenApi32) {
                    $this->requireKind($target, SourceKind::Object, 'Additional operations must be an object.');
                    $additional = $target->node->members();
                    ksort($additional, SORT_STRING);

                    foreach ($additional as $method => $operation) {
                        $method = (string) $method;

                        if (! preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', $method)) {
                            throw new InvalidOpenApiException('An additional operation method must be an HTTP token.', $operation->location);
                        }

                        $occurrence = new SourceTarget($operation, $target->address->child($method));
                        $operations[] = $this->metadata($entry->node->location->source, $path, $method, $occurrence, $item, $references, additional: true);
                    }
                }
            }
        }

        return $operations;
    }

    /**
     * Combine unambiguous Path Item fields without relocating referenced values.
     */
    private function pathItem(SourceTarget $occurrence, ReferenceResolver $references): PathItem
    {
        $fields = [];
        $visited = [];
        $target = $occurrence;

        while (true) {
            $this->requireKind($target, SourceKind::Object, 'A Path Item must be an object.');

            if (isset($visited[$target->address->key()])) {
                throw new InvalidOpenApiException('Cyclic Path Item reference.', $target->node->location);
            }

            $visited[$target->address->key()] = true;

            foreach ($target->node->members() as $field => $node) {
                if ($field === '$ref') {
                    continue;
                }

                if (isset($fields[$field])) {
                    $previous = $fields[$field]->node->location;

                    throw new InvalidOpenApiException("Path Item field [{$field}] also appears at [{$previous}]; reference precedence is undefined.", $node->location);
                }

                $fields[$field] = new SourceTarget($node, $target->address->child($field));
            }

            $reference = $target->get('$ref');

            if ($reference === null) {
                ksort($fields, SORT_STRING);

                return new PathItem($occurrence, $fields);
            }

            $target = $references->resolve($reference, ReferenceKind::PathItem);
        }
    }

    /**
     * Resolve split operations while preserving the referring route context.
     */
    private function metadata(
        string $source,
        string $path,
        string $method,
        SourceTarget $occurrence,
        PathItem $pathItem,
        ReferenceResolver $references,
        bool $additional = false,
    ): OperationMetadata {
        $target = $occurrence;
        $visited = [];

        while (true) {
            $this->requireKind($target, SourceKind::Object, 'An operation must be an object.');

            if (isset($visited[$target->address->key()])) {
                throw new InvalidOpenApiException('Cyclic operation reference.', $target->node->location);
            }

            $visited[$target->address->key()] = true;
            $reference = $target->get('$ref');

            if ($reference === null) {
                break;
            }

            foreach ($target->node->members() as $field => $node) {
                if ($field !== '$ref') {
                    throw new InvalidOpenApiException('An operation reference cannot have sibling fields.', $node->location);
                }
            }

            $target = $references->resolve($reference, ReferenceKind::Operation);
        }

        $identifier = $target->get('operationId');

        if ($identifier !== null) {
            $this->requireKind($identifier, SourceKind::String, 'An operation ID must be a string.');
        }

        $tags = [];

        if (($declaredTags = $target->get('tags')) !== null) {
            $this->requireKind($declaredTags, SourceKind::Array, 'Operation tags must be an array of strings.');

            foreach ($declaredTags->node->items() as $index => $tag) {
                $this->requireKind(new SourceTarget($tag, $declaredTags->address->child($index)), SourceKind::String, 'An operation tag must be a string.');
                $tags[] = $tag->string();
            }
        }

        $deprecated = $target->get('deprecated');

        if ($deprecated !== null) {
            $this->requireKind($deprecated, SourceKind::Boolean, 'Operation deprecation must be a boolean.');
        }

        $extensions = [];

        foreach ($target->node->members() as $key => $node) {
            if (is_string($key) && str_starts_with($key, 'x-')) {
                $extensions[$key] = $node;
            }
        }

        return new OperationMetadata(
            $source,
            $path,
            $method,
            $identifier?->node->string(),
            $tags,
            $deprecated?->node->boolean() ?? false,
            $extensions,
            $target,
            $occurrence,
            $pathItem,
            $additional,
        );
    }

    /**
     * Validate a consumed metadata field at its original source pointer.
     */
    private function requireKind(SourceTarget $target, SourceKind $kind, string $message): void
    {
        if ($target->node->kind !== $kind) {
            throw new InvalidOpenApiException($message, $target->node->location);
        }
    }
}
