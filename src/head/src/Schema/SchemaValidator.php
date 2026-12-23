<?php

declare(strict_types=1);

namespace Hypervel\Head\Schema;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Head\Exceptions\InvalidSchema;
use Psr\Log\LoggerInterface;

use function array_is_list;
use function array_key_exists;
use function is_array;
use function is_null;

class SchemaValidator
{
    /**
     * Create the schema validator.
     */
    public function __construct(protected Application $app)
    {
    }

    /**
     * Validate a schema, logging invalid definitions in production.
     *
     * @param array<string, mixed> $schema
     */
    public function validate(array $schema): void
    {
        $message = match (true) {
            ($schema['@context'] ?? null) !== 'https://schema.org' => 'JSON-LD schemas must use the https://schema.org context.',
            array_key_exists('@graph', $schema) => $this->graphError($schema['@graph']),
            default => $this->nodeError($schema),
        };

        if (is_null($message)) {
            return;
        }

        if ($this->app->environment('production')) {
            if ($this->app->bound(LoggerInterface::class)) {
                $this->app->make(LoggerInterface::class)->warning($message, ['schema' => $schema]);
            }

            return;
        }

        throw new InvalidSchema($message);
    }

    /**
     * Get the first problem with a list of graph nodes.
     */
    protected function graphError(mixed $graph): ?string
    {
        if (! is_array($graph) || ! array_is_list($graph)) {
            return 'JSON-LD @graph must be a list of schema nodes.';
        }

        foreach ($graph as $node) {
            $message = match (true) {
                ! is_array($node) => 'JSON-LD @graph must be a list of schema nodes.',
                array_key_exists('@context', $node) => 'JSON-LD @graph nodes may not define their own @context.',
                default => $this->nodeError($node),
            };

            if (! is_null($message)) {
                return $message;
            }
        }

        return null;
    }

    /**
     * Get the first problem with a schema node.
     *
     * @param array<mixed> $node
     */
    protected function nodeError(array $node): ?string
    {
        return match (true) {
            ! isset($node['@type']) || $node['@type'] === '' => 'JSON-LD schemas must define an @type.',
            $this->containsEmptyValue($node) => 'JSON-LD schemas may not contain null or empty string values.',
            default => null,
        };
    }

    /**
     * Determine whether any nested value is null or an empty string.
     *
     * @param array<mixed> $values
     */
    protected function containsEmptyValue(array $values): bool
    {
        foreach ($values as $value) {
            if ($value === null || $value === '') {
                return true;
            }

            if ($value instanceof SchemaObject || $value instanceof SchemaReference) {
                $value = $value->toArray();
            }

            if (is_array($value) && $this->containsEmptyValue($value)) {
                return true;
            }
        }

        return false;
    }
}
