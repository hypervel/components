<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\LaravelCloud;

use Hypervel\Ai\Contracts\Gateway\ClassificationGateway;
use Hypervel\Ai\Contracts\Providers\ClassificationProvider;
use Hypervel\Ai\Contracts\Question;
use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Files\File;
use Hypervel\Ai\Gateway\Concerns\AnswersQuestions;
use Hypervel\Ai\Gateway\Concerns\CreatesClient;
use Hypervel\Ai\Gateway\Concerns\HandlesFailoverErrors;
use Hypervel\Ai\Gateway\Concerns\ResolvesInlineImages;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Http\Client\PendingRequest;
use Hypervel\Http\UploadedFile;

use function array_is_list;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function base64_encode;
use function is_array;
use function is_string;

class LaravelCloudClassificationGateway implements ClassificationGateway
{
    use AnswersQuestions;
    use Concerns\HandlesLaravelCloudErrors;
    use Concerns\ResolvesLaravelCloudUrl;
    use CreatesClient;
    use HandlesFailoverErrors {
        Concerns\HandlesLaravelCloudErrors::isInvalidApiKey insteadof HandlesFailoverErrors;
        Concerns\HandlesLaravelCloudErrors::overloadedStatusCodes insteadof HandlesFailoverErrors;
    }
    use ResolvesInlineImages;

    /**
     * Build the request payload, sending image attachments before the state and naming each named image in the state.
     *
     * @param array<array-key, mixed>|string $state
     * @param array<string, Question> $questions
     * @param array<int|string, File|UploadedFile> $attachments
     * @return array<string, mixed>
     */
    protected function payload(string $model, string|array $state, array $questions, array $attachments): array
    {
        $labels = [];

        foreach (array_keys($attachments) as $index => $name) {
            if (is_string($name)) {
                $labels[] = 'Image ' . ($index + 1) . ": {$name}";
            }
        }

        $payload = [
            'model' => $model,
            'state' => $labels === [] ? $state : [...(is_array($state) && array_is_list($state) ? $state : [$state]), ...$labels],
            // Numeric-string names become integer keys, so the cast keeps the questions a JSON object.
            'questions' => (object) array_map($this->mapQuestion(...), $questions),
        ];

        if ($attachments !== []) {
            $payload['images'] = array_values(array_map($this->mapImage(...), $attachments));
        }

        return $payload;
    }

    /**
     * Map an image to a base64 Clef image.
     *
     * @return array<string, mixed>
     */
    protected function mapImage(File|UploadedFile $attachment): array
    {
        [$image, $content, $mime] = $this->resolveInlineImage($attachment, 'Laravel Cloud decisions', [
            'image/jpeg' => 'JPEG', 'image/png' => 'PNG', 'image/webp' => 'WebP',
        ]);

        return array_merge($image->providerOptions(Lab::LaravelCloud), [
            'content_type' => $mime,
            'base64' => base64_encode($content),
        ]);
    }

    /**
     * Get the path of the endpoint that answers questions.
     */
    protected function classificationEndpoint(): string
    {
        return 'v1/cloudflare/v1/evaluate';
    }

    /**
     * Get an HTTP client for the gateway.
     *
     * @return PendingRequest<false>
     */
    protected function client(ClassificationProvider $provider, int $timeout = 30): PendingRequest
    {
        /** @var ClassificationProvider&Provider $provider */
        $key = $provider->providerCredentials()['key'] ?? null;

        return $this->createClient(
            $this->gatewayUrl($provider),
            filled($key) ? ['Authorization' => 'Bearer ' . $key] : [],
            $provider->additionalConfiguration()['headers'] ?? [],
            $timeout,
        )->connection($this->httpConnection($provider));
    }
}
