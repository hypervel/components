<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\Saloon\Http\Response;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionException;

use function array_values;
use function in_array;
use function ksort;
use function preg_match;

class ResponseMapping
{
    /** @var list<int|string> */
    private array $statuses = [];

    /** @var list<string> */
    private array $media = [];

    /** @var list<string> */
    private array $servedAs = [];

    /** @var list<int|string>|string */
    private string|array $path = [];

    private string|ExternalType|null $type = null;

    private ResponseMode $mode = ResponseMode::Automatic;

    private ?string $responseClass = null;

    private bool $bigIntegersAsStrings = false;

    /**
     * Start a response policy without changing source data.
     */
    public static function make(): self
    {
        return new self;
    }

    /**
     * Select declared status codes, ranges or the default response.
     */
    public function statuses(int|string ...$statuses): static
    {
        $this->statuses = array_values($statuses);

        return $this;
    }

    /**
     * Prefer response media in the given order.
     */
    public function media(string ...$types): static
    {
        $this->media = array_values($types);

        return $this;
    }

    /**
     * Match these Content-Types while the selected representation owns Accept and decoding.
     */
    public function servedAs(string ...$types): static
    {
        $this->servedAs = array_values($types);

        return $this;
    }

    /**
     * Extract a JSON envelope, or an envelope within each JSON-lines record.
     *
     * @param list<int|string>|string $path
     */
    public function path(string|array $path): static
    {
        $this->path = $path;

        return $this;
    }

    /**
     * Map the extracted wire value using the ordinary bidirectional type contract.
     */
    public function type(string|ExternalType $type): static
    {
        $this->type = $type;

        return $this;
    }

    /**
     * Expose the untouched response stream without decoding it.
     */
    public function stream(): static
    {
        $this->mode = ResponseMode::Stream;

        return $this;
    }

    /**
     * Hydrate newline-delimited JSON records incrementally.
     */
    public function jsonLines(): static
    {
        $this->mode = ResponseMode::JsonLines;

        return $this;
    }

    /**
     * Preserve JSON integers outside PHP's integer range as decimal strings.
     */
    public function bigIntegersAsStrings(bool $enabled = true): static
    {
        $this->bigIntegersAsStrings = $enabled;

        return $this;
    }

    /**
     * Return null from DTO conversion without consuming the response body.
     */
    public function noContent(): static
    {
        $this->mode = ResponseMode::NoContent;

        return $this;
    }

    /**
     * Use a handwritten Saloon response subclass for additional response behavior.
     *
     * @param class-string<Response> $class
     */
    public function response(string $class): static
    {
        $this->responseClass = $class;

        return $this;
    }

    /**
     * Validate response policies without loading sources or constructing responses.
     */
    public function freeze(PackageLayout $package): ResponseConfiguration
    {
        $definition = $package->definition;
        $statuses = [];

        foreach ($this->statuses as $status) {
            $status = (string) $status;

            if (! preg_match('/\A(?:[1-5][0-9]{2}|[1-5]XX|default)\z/', $status)) {
                throw new InvalidDefinitionException("Invalid response status [{$status}] in [{$definition}].");
            }

            $statuses[$status] = $status;
        }

        ksort($statuses, SORT_STRING);
        $media = [];

        foreach ($this->media as $value) {
            try {
                $type = MediaType::parse($value);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidDefinitionException("Response media in [{$definition}]: {$exception->getMessage()}", previous: $exception);
            }

            $media[$type->key()] ??= $type;
        }

        $servedAs = [];

        foreach ($this->servedAs as $value) {
            try {
                $type = MediaType::parse($value);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidDefinitionException("Response Content-Type in [{$definition}]: {$exception->getMessage()}", previous: $exception);
            }

            if ($type->isRange()) {
                throw new InvalidDefinitionException("Response servedAs() in [{$definition}] requires a concrete Content-Type.");
            }

            $servedAs[$type->key()] ??= $type;
        }

        $segments = BodyPath::normalize($this->path, $definition);

        if (in_array($this->mode, [ResponseMode::Stream, ResponseMode::NoContent], true) && ($segments !== [] || $this->type !== null)) {
            throw new InvalidDefinitionException("Stream and no-content response mappings in [{$definition}] cannot have a decoded path or type.");
        }

        $type = $this->type instanceof ExternalType
            ? $this->type->freeze($package)
            : ($this->type === null ? null : NativeType::normalize($this->type, $definition));
        $responseClass = null;

        if ($this->responseClass !== null) {
            try {
                // @phpstan-ignore argument.type (reflection checks the name and the failure is caught)
                $response = new ReflectionClass($this->responseClass);
            } catch (ReflectionException $exception) {
                throw new InvalidDefinitionException("Cannot resolve response class [{$this->responseClass}] in [{$definition}].", previous: $exception);
            }

            if (! $response->isSubclassOf(Response::class) || $response->isAbstract()) {
                throw new InvalidDefinitionException("Response class [{$this->responseClass}] in [{$definition}] must be a concrete Saloon Response subclass.");
            }

            $package->ensureHandwrittenClass($response);

            $responseClass = $response->getName();
        }

        return new ResponseConfiguration(array_values($statuses), array_values($media), $segments, $type, $this->mode, $responseClass, array_values($servedAs), $this->bigIntegersAsStrings);
    }
}
