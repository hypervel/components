<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use InvalidArgumentException;
use Nette\PhpGenerator\Helpers as PhpHelpers;
use stdClass;

use function array_change_key_case;
use function array_values;
use function in_array;
use function strtolower;

/**
 * @phpstan-import-type ParameterValue from ParameterMapping
 */
class OperationVariant
{
    private ?ParameterMapping $parameters = null;

    /** @var list<string> */
    private array $requestMedia = [];

    /** @var list<string> */
    private array $accept = [];

    private ?ResponseMapping $response = null;

    private ?Transport $transport = null;

    private bool $paginate = true;

    /**
     * Start an additional request with operation policy inherited by default.
     */
    private function __construct(private readonly string $name)
    {
    }

    /**
     * Name an additional request without replacing the ordinary operation.
     */
    public static function make(string $name): self
    {
        return new self($name);
    }

    /**
     * Fix a wire parameter, qualifying its location when its name is ambiguous.
     *
     * @param ParameterValue $value
     */
    public function fixedParameter(string $name, array|stdClass|string|int|float|bool|null $value, ?string $in = null): static
    {
        ($this->parameters ??= ParameterMapping::make())->fixed($name, $value, $in);

        return $this;
    }

    /**
     * Replace the ordinary request's parameter policy for this variant.
     */
    public function parameters(ParameterMapping $mapping): static
    {
        $this->parameters = $mapping;

        return $this;
    }

    /**
     * Prefer request body media in the given order.
     */
    public function requestMedia(string ...$types): static
    {
        $this->requestMedia = array_values($types);

        return $this;
    }

    /**
     * Prefer response media in the given order.
     */
    public function accept(string ...$types): static
    {
        $this->accept = array_values($types);

        return $this;
    }

    /**
     * Replace the operation's response policy for this variant.
     */
    public function response(ResponseMapping $response): static
    {
        $this->response = $response;

        return $this;
    }

    /**
     * Classify the transport required by this variant.
     */
    public function transport(Transport $transport): static
    {
        $this->transport = $transport;

        return $this;
    }

    /**
     * Stream the response without buffering it before consumption.
     */
    public function streaming(): static
    {
        return $this->transport(Transport::StreamingResponse);
    }

    /**
     * Generate this variant without the ordinary operation's pagination protocol.
     */
    public function withoutPagination(): static
    {
        $this->paginate = false;

        return $this;
    }

    /**
     * Freeze the overlay before checking its selected source operation.
     */
    public function freeze(PackageLayout $package): VariantConfiguration
    {
        $definition = $package->definition;
        if (! PhpHelpers::isIdentifier($this->name) || isset(array_change_key_case(PhpHelpers::Keywords)[strtolower($this->name)])) {
            throw new InvalidDefinitionException("Invalid variant name [{$this->name}] in [{$definition}].");
        }

        $response = $this->response?->freeze($package);

        if ($this->transport === Transport::Ordinary && in_array($response?->mode, [ResponseMode::Stream, ResponseMode::JsonLines], true)) {
            throw new InvalidDefinitionException("Variant [{$this->name}] in [{$definition}] cannot use ordinary transport with a streaming response mapping.");
        }

        return new VariantConfiguration(
            $this->name,
            $this->parameters?->freeze($definition),
            $this->parseMedia($this->requestMedia, $definition),
            $this->parseMedia($this->accept, $definition),
            $response,
            $this->transport,
            $this->paginate,
        );
    }

    /**
     * Normalize media preferences without changing their order.
     *
     * @param list<string> $values
     * @return list<MediaType>
     */
    private function parseMedia(array $values, string $definition): array
    {
        $media = [];

        foreach ($values as $value) {
            try {
                $type = MediaType::parse($value);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidDefinitionException("Variant media in [{$definition}]: {$exception->getMessage()}", previous: $exception);
            }

            $media[$type->key()] ??= $type;
        }

        return array_values($media);
    }
}
