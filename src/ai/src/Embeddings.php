<?php

declare(strict_types=1);

namespace Hypervel\Ai;

use Closure;
use Hypervel\Ai\Files\Audio;
use Hypervel\Ai\Files\Document;
use Hypervel\Ai\Files\Image;
use Hypervel\Ai\Files\Video;
use Hypervel\Ai\Gateway\FakeEmbeddingGateway;
use Hypervel\Ai\PendingResponses\PendingEmbeddingsGeneration;
use Hypervel\Ai\Responses\EmbeddingsResponse;
use Hypervel\Support\Attributes\TestsOnly;
use InvalidArgumentException;
use RuntimeException;

use function array_map;
use function array_sum;
use function mt_getrandmax;
use function mt_rand;
use function range;
use function sqrt;

class Embeddings
{
    /**
     * Get embedding vectors representing the given inputs.
     *
     * @param array<int, Audio|Document|Image|string|Video> $inputs
     *
     * @throws InvalidArgumentException if the given inputs are not a list, are empty, or contain an unsupported input type
     */
    public static function for(array $inputs): PendingEmbeddingsGeneration
    {
        return new PendingEmbeddingsGeneration($inputs);
    }

    /**
     * Fake embeddings generation.
     *
     * The fake gateway is shared across requests in the worker.
     *
     * @param array<int, null|array<int, array<float>>|Closure|EmbeddingsResponse>|Closure $responses
     */
    #[TestsOnly]
    public static function fake(Closure|array $responses = []): FakeEmbeddingGateway
    {
        return Ai::fakeEmbeddings($responses);
    }

    /**
     * Assert that embeddings were generated matching a given truth test.
     */
    public static function assertGenerated(Closure $callback): void
    {
        Ai::assertEmbeddingsGenerated($callback);
    }

    /**
     * Assert that embeddings were not generated matching a given truth test.
     */
    public static function assertNotGenerated(Closure $callback): void
    {
        Ai::assertEmbeddingsNotGenerated($callback);
    }

    /**
     * Assert that no embeddings were generated.
     */
    public static function assertNothingGenerated(): void
    {
        Ai::assertNoEmbeddingsGenerated();
    }

    /**
     * Assert that a queued embeddings generation was recorded matching a given truth test.
     */
    public static function assertQueued(Closure $callback): void
    {
        Ai::assertEmbeddingsQueued($callback);
    }

    /**
     * Assert that a queued embeddings generation was not recorded matching a given truth test.
     */
    public static function assertNotQueued(Closure $callback): void
    {
        Ai::assertEmbeddingsNotQueued($callback);
    }

    /**
     * Assert that no queued embeddings generations were recorded.
     */
    public static function assertNothingQueued(): void
    {
        Ai::assertNoEmbeddingsQueued();
    }

    /**
     * Determine if embeddings generation is faked.
     */
    public static function isFaked(): bool
    {
        return Ai::embeddingsAreFaked();
    }

    /**
     * Generate a fake embedding vector of the given dimensions.
     *
     * @return array<float>
     */
    public static function fakeEmbedding(int $dimensions): array
    {
        if ($dimensions <= 0) {
            throw new RuntimeException('Unable to generate fake embeddings without positive dimensions. Configure embedding dimensions or provide a fake response.');
        }

        // Generate random values...
        $values = array_map(
            fn (): float => (mt_rand() / mt_getrandmax()) * 2 - 1,
            range(1, $dimensions)
        );

        // Normalize the vector (unit length)...
        $magnitude = sqrt(array_sum(array_map(fn (float $value): float => $value * $value, $values)));

        return array_map(fn (float $value): float => $value / $magnitude, $values);
    }
}
