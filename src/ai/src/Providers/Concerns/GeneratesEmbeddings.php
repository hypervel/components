<?php

declare(strict_types=1);

namespace Hypervel\Ai\Providers\Concerns;

use Hypervel\Ai\Ai;
use Hypervel\Ai\Events\EmbeddingsFailed;
use Hypervel\Ai\Events\EmbeddingsGenerated;
use Hypervel\Ai\Events\GeneratingEmbeddings;
use Hypervel\Ai\Exceptions\AiException;
use Hypervel\Ai\Exceptions\EmbeddingsCountMismatchException;
use Hypervel\Ai\Files\Audio;
use Hypervel\Ai\Files\Document;
use Hypervel\Ai\Files\Image;
use Hypervel\Ai\Files\Video;
use Hypervel\Ai\Prompts\EmbeddingsPrompt;
use Hypervel\Ai\Responses\EmbeddingsResponse;
use Hypervel\Support\Str;
use InvalidArgumentException;
use Throwable;

use function array_any;
use function array_is_list;
use function count;
use function intdiv;
use function is_array;
use function is_float;
use function is_int;
use function is_string;

trait GeneratesEmbeddings
{
    abstract public function defaultEmbeddingsDimensions(): ?int;

    /**
     * Get embedding vectors representing the given inputs.
     *
     * @param array<int, Audio|Document|Image|string|Video> $inputs
     * @param array<string, mixed> $providerOptions
     */
    public function embeddings(array $inputs, ?int $dimensions = null, ?string $model = null, int $timeout = 30, array $providerOptions = []): EmbeddingsResponse
    {
        $model ??= $this->defaultEmbeddingsModel();
        $dimensions = $this->resolveEmbeddingDimensions($model, $dimensions) ?? 0;
        $invocationId = (string) Str::uuid7();
        $prompt = new EmbeddingsPrompt($inputs, $dimensions, $this, $model, $timeout, $providerOptions);

        $faked = Ai::embeddingsAreFaked();
        if ($faked) {
            Ai::recordEmbeddingsGeneration($prompt);
        } else {
            $this->validateEmbeddingInputs($inputs, $model);
        }

        if ($this->events->hasListeners(GeneratingEmbeddings::class)) {
            $this->events->dispatch(new GeneratingEmbeddings(
                $invocationId,
                $this,
                $model,
                $prompt,
            ));
        }

        $response = $this->dispatchingFailure(
            function () use ($prompt, $faked): EmbeddingsResponse {
                $response = $this->embeddingGateway()->generateEmbeddings(
                    $this,
                    $prompt->model,
                    $prompt->inputs,
                    $prompt->dimensions,
                    $prompt->timeout,
                    $prompt->providerOptions,
                );

                if (! $faked) {
                    $this->validateEmbeddingVectors($response->embeddings, count($prompt->inputs), $prompt->dimensions);
                }

                return $response;
            },
            fn (Throwable $exception) => new EmbeddingsFailed($invocationId, $this, $model, $prompt, $exception),
        );

        if ($this->events->hasListeners(EmbeddingsGenerated::class)) {
            $this->events->dispatch(new EmbeddingsGenerated($invocationId, $this, $model, $prompt, $response));
        }

        return $response;
    }

    public function resolveEmbeddingDimensions(string $model, ?int $dimensions): ?int
    {
        if ($dimensions === null) {
            $default = $this->defaultEmbeddingsDimensions();
            if ($default !== null && $this->isDefaultEmbeddingModel($model)) {
                $dimensions = $default;
            }
        }

        if ($dimensions === null ? ! $this->supportsNativeEmbeddingDimensions() : $dimensions <= 0) {
            throw new InvalidArgumentException("Provide positive embedding dimensions for [{$model}] using dimensions() or configure [models.embeddings.dimensions] for the default model.");
        }

        return $dimensions;
    }

    protected function isDefaultEmbeddingModel(string $model): bool
    {
        return $model === $this->defaultEmbeddingsModel();
    }

    /**
     * @param array<array-key, mixed> $vectors
     */
    private function validateEmbeddingVectors(array $vectors, int $expected, int $dimensions): void
    {
        if (count($vectors) !== $expected) {
            throw new EmbeddingsCountMismatchException($expected, count($vectors));
        }

        if (! array_is_list($vectors)) {
            throw new AiException('The provider must return embeddings in input order.');
        }

        foreach ($vectors as $vector) {
            if (! is_array($vector) || ! array_is_list($vector) || $vector === []) {
                throw new AiException('Invalid embedding. Request one non-empty numeric vector per input.');
            }

            foreach ($vector as $coordinate) {
                if (! is_float($coordinate) && ! is_int($coordinate)) {
                    throw new AiException('Invalid embedding. Every coordinate must be numeric.');
                }
            }

            $width = count($vector);
            if ($dimensions === 0 || $width === $dimensions) {
                continue;
            }

            // Packed binary embeddings carry eight dimensions per byte.
            if ($width !== intdiv($dimensions - 1, 8) + 1 || array_any($vector, static fn (float|int $value): bool => is_float($value))) {
                throw new AiException("Expected {$dimensions} embedding dimensions, received {$width}. Check dimensions() or [models.embeddings.dimensions] for this model.");
            }
        }
    }

    /**
     * Determine if the provider may omit dimensions and use a model's native embedding dimensions.
     */
    protected function supportsNativeEmbeddingDimensions(): bool
    {
        return false;
    }

    /**
     * Validate embeddings inputs against the provider's supported media types.
     *
     * @param array<int, Audio|Document|Image|string|Video> $inputs
     */
    protected function validateEmbeddingInputs(array $inputs, string $model): void
    {
        foreach ($inputs as $input) {
            if (is_string($input)) {
                continue;
            }

            throw new InvalidArgumentException(
                'Provider [' . $this->driver() . '] only supports text embeddings inputs.'
            );
        }
    }
}
