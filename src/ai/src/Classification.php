<?php

declare(strict_types=1);

namespace Hypervel\Ai;

use Closure;
use Hypervel\Ai\Files\File;
use Hypervel\Ai\Gateway\FakeClassificationGateway;
use Hypervel\Ai\PendingResponses\PendingClassification;
use Hypervel\Ai\Responses\ClassificationResponse;
use Hypervel\Ai\Responses\Data\Answer;
use Hypervel\Http\UploadedFile;
use Hypervel\Support\Attributes\TestsOnly;
use InvalidArgumentException;

class Classification
{
    /**
     * Create a new pending classification for the given state.
     *
     * @param array<array-key, mixed>|string $state
     * @param array<int|string, File|UploadedFile> $attachments
     *
     * @throws InvalidArgumentException if the state is blank
     */
    public static function of(string|array $state, array $attachments = []): PendingClassification
    {
        return new PendingClassification($state, $attachments);
    }

    /**
     * Fake classification operations.
     *
     * The fake gateway is shared across requests in the worker.
     *
     * @param array<int, null|array<array-key, Answer>|ClassificationResponse|Closure>|Closure $responses
     */
    #[TestsOnly]
    public static function fake(Closure|array $responses = []): FakeClassificationGateway
    {
        return Ai::fakeClassification($responses);
    }

    /**
     * Assert that a classification was performed matching a given truth test.
     */
    public static function assertClassified(Closure $callback): void
    {
        Ai::assertClassified($callback);
    }

    /**
     * Assert that a classification was not performed matching a given truth test.
     */
    public static function assertNotClassified(Closure $callback): void
    {
        Ai::assertNotClassified($callback);
    }

    /**
     * Assert that no classifications were performed.
     */
    public static function assertNothingClassified(): void
    {
        Ai::assertNothingClassified();
    }

    /**
     * Determine if classification is faked.
     */
    public static function isFaked(): bool
    {
        return Ai::classificationIsFaked();
    }
}
