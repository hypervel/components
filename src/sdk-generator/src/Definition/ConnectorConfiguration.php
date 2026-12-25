<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\SourceUri;
use InvalidArgumentException;
use Nette\PhpGenerator\Helpers as PhpHelpers;

use function array_change_key_case;
use function in_array;
use function is_array;
use function is_scalar;
use function is_string;
use function strtolower;
use function trim;

/**
 * @phpstan-type ConnectorValue null|array<array-key, ConnectorValue>|scalar
 */
class ConnectorConfiguration
{
    private ?string $connection = null;

    /** @var array<string, list<string>|string> */
    private array $headers = [];

    /** @var array<string, ConnectorValue> */
    private array $query = [];

    /** @var array<string, ConnectorValue> */
    private array $options = [];

    private ?string $baseUrl = null;

    private bool $useSourceServer = true;

    private ?int $serverIndex = null;

    /** @var array<string, string> */
    private array $serverVariables = [];

    private ?string $origin = null;

    private bool $allowBaseUrlOverride = false;

    /**
     * Use a named Hypervel HTTP connection.
     */
    public function connection(string $name): static
    {
        $this->connection = $name;

        return $this;
    }

    /**
     * Add a static connector header.
     *
     * @param list<string>|string $value
     */
    public function header(string $name, string|array $value): static
    {
        $this->headers[$name] = $value;

        return $this;
    }

    /**
     * Add a static connector query parameter.
     *
     * @param ConnectorValue $value
     */
    public function query(string $name, array|string|int|float|bool|null $value): static
    {
        $this->query[$name] = $value;

        return $this;
    }

    /**
     * Set a static HTTP request option.
     *
     * @param ConnectorValue $value
     */
    public function option(string $name, array|string|int|float|bool|null $value): static
    {
        $this->options[$name] = $value;

        return $this;
    }

    /**
     * Use a fixed base URL instead of a source server.
     */
    public function baseUrl(string $url): static
    {
        $this->baseUrl = $url;
        $this->useSourceServer = false;
        $this->serverIndex = null;
        $this->serverVariables = [];

        return $this;
    }

    /**
     * Require the caller to supply the connector base URL.
     */
    public function withoutDefaultBaseUrl(): static
    {
        $this->baseUrl = null;
        $this->useSourceServer = false;
        $this->serverIndex = null;
        $this->serverVariables = [];

        return $this;
    }

    /**
     * Select a source server and its variable values.
     *
     * @param array<string, string> $variables
     */
    public function server(int $index, array $variables = []): static
    {
        $this->serverIndex = $index;
        $this->serverVariables = $variables;
        $this->baseUrl = null;
        $this->useSourceServer = true;

        return $this;
    }

    /**
     * Resolve relative source server URLs against the given HTTP origin.
     */
    public function origin(string $url): static
    {
        $this->origin = $url;

        return $this;
    }

    /**
     * Allow operation servers to replace the connector base URL.
     */
    public function allowBaseUrlOverride(bool $allow = true): static
    {
        $this->allowBaseUrlOverride = $allow;

        return $this;
    }

    /**
     * Validate names, URLs and static values before reading source documents.
     */
    public function freeze(string $definition, string $name): ConnectorSettings
    {
        if (! PhpHelpers::isIdentifier($name) || isset(array_change_key_case(PhpHelpers::Keywords)[strtolower($name)])) {
            throw new InvalidDefinitionException("Invalid connector class name [{$name}] in [{$definition}].");
        }

        if ($this->connection !== null && trim($this->connection) === '') {
            throw new InvalidDefinitionException("The HTTP connection name in [{$definition}] must not be empty.");
        }

        if ($this->serverIndex !== null && $this->serverIndex < 0) {
            throw new InvalidDefinitionException("The server index in [{$definition}] must be zero or greater.");
        }

        foreach (['base URL' => $this->baseUrl, 'server origin' => $this->origin] as $label => $url) {
            if ($url === null) {
                continue;
            }

            try {
                $uri = SourceUri::parse($url, "The {$label} must use valid URI escaping.");

                if (! in_array($uri->getScheme(), ['http', 'https'], true) || $uri->getHost() === '') {
                    throw new InvalidArgumentException("The {$label} must be an absolute HTTP or HTTPS URI.");
                }
            } catch (InvalidArgumentException $exception) {
                throw new InvalidDefinitionException("Connector in [{$definition}]: {$exception->getMessage()}", previous: $exception);
            }
        }

        foreach ($this->serverVariables as $variable => $value) {
            if (! is_string($value)) {
                throw new InvalidDefinitionException("Server variable [{$variable}] in [{$definition}] must be a string.");
            }
        }

        return new ConnectorSettings(
            $name,
            $this->connection,
            $this->copyValues($this->headers, $definition),
            $this->copyValues($this->query, $definition),
            $this->copyValues($this->options, $definition),
            $this->baseUrl,
            $this->useSourceServer,
            $this->serverIndex,
            $this->copyValues($this->serverVariables, $definition),
            $this->origin,
            $this->allowBaseUrlOverride,
        );
    }

    /**
     * Snapshot literal arrays without retaining PHP references or mutable objects.
     *
     * @template TValues of array<array-key, mixed>
     *
     * @param TValues $values
     * @return TValues
     */
    private function copyValues(array $values, string $definition): array
    {
        $copy = [];

        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $copy[$key] = $this->copyValues($value, $definition);
            } elseif (is_scalar($value) || $value === null) {
                $copy[$key] = $value;
            } else {
                throw new InvalidDefinitionException("Static connector defaults in [{$definition}] must contain only arrays, scalars or null; use a class customizer for runtime values.");
            }
        }

        // @phpstan-ignore return.type (the copy holds the keys and values of its input)
        return $copy;
    }
}
