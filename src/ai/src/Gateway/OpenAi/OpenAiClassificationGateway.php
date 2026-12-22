<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\OpenAi;

use Hypervel\Ai\Classification\Boolean;
use Hypervel\Ai\Classification\Choice;
use Hypervel\Ai\Classification\Score;
use Hypervel\Ai\Contracts\Gateway\ClassificationGateway;
use Hypervel\Ai\Contracts\Providers\ClassificationProvider;
use Hypervel\Ai\Contracts\Question;
use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Files\File;
use Hypervel\Ai\Gateway\Concerns\HandlesFailoverErrors;
use Hypervel\Ai\Gateway\Concerns\ResolvesInlineImages;
use Hypervel\Ai\Gateway\OpenAi\Concerns\CreatesOpenAiClient;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Responses\ClassificationResponse;
use Hypervel\Ai\Responses\Data\Answer;
use Hypervel\Ai\Responses\Data\BooleanAnswer;
use Hypervel\Ai\Responses\Data\ChoiceAnswer;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\Data\ScoreAnswer;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Http\UploadedFile;
use InvalidArgumentException;

use function array_column;
use function array_filter;
use function array_keys;
use function array_map;
use function array_merge;
use function base64_encode;
use function is_null;
use function is_string;
use function json_encode;
use function ucfirst;

class OpenAiClassificationGateway implements ClassificationGateway
{
    use CreatesOpenAiClient;
    use HandlesFailoverErrors;
    use ResolvesInlineImages;

    /**
     * Answer the given questions about the state.
     *
     * @param array<array-key, mixed>|string $state
     * @param array<string, Question> $questions
     * @param array<string, mixed> $providerOptions
     * @param array<int|string, File|UploadedFile> $attachments
     */
    public function classify(
        ClassificationProvider $provider,
        string $model,
        string|array $state,
        array $questions,
        int $timeout = 30,
        array $providerOptions = [],
        array $attachments = [],
    ): ClassificationResponse {
        /** @var ClassificationProvider&Provider $provider */
        $input = $this->mapInput($state, $attachments);

        $response = $this->withErrorHandling(
            $provider->name(),
            fn () => $this->client($provider, $timeout)->post('decisions', array_merge($providerOptions, [
                'model' => $model,
                'input' => $input,
                'questions' => array_map($this->mapQuestion(...), array_keys($questions), $questions),
            ])),
        );

        $data = $response->json();

        $answers = [];

        foreach ($data['answers'] ?? [] as $answer) {
            $key = $answer['name'] ?? null;

            if (is_string($key) && $mapped = $this->mapAnswer($answer, $questions[$key] ?? null)) {
                $answers[$key] = $mapped;
            }
        }

        return (new ClassificationResponse(
            $answers,
            new TextUsage(
                inputTokens: $data['usage']['input_tokens'] ?? 0,
                outputTokens: $data['usage']['output_tokens'] ?? 0,
            ),
            new Meta($provider->name(), $data['model'] ?? $model),
        ))->withRawResponse($response);
    }

    /**
     * Map the state and attachments to the decisions input.
     *
     * @param array<array-key, mixed>|string $state
     * @param array<int|string, File|UploadedFile> $attachments
     * @return list<array<string, mixed>>|string
     */
    protected function mapInput(string|array $state, array $attachments): string|array
    {
        $text = $this->toText($state);

        if ($attachments === []) {
            return $text;
        }

        $content = [['type' => 'input_text', 'text' => $text]];

        foreach ($attachments as $name => $attachment) {
            if (is_string($name)) {
                $content[] = ['type' => 'input_text', 'text' => "{$name}:"];
            }

            $content[] = $this->mapImage($attachment);
        }

        return [['role' => 'user', 'content' => $content]];
    }

    /**
     * Map an image to an input image part, which the decisions endpoint only accepts as an inline data URL.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException if the attachment is not a JPEG, PNG, GIF, or WebP image with inline content
     */
    protected function mapImage(File|UploadedFile $attachment): array
    {
        [$image, $content, $mime] = $this->resolveInlineImage($attachment, 'OpenAI decisions', [
            'image/jpeg' => 'JPEG', 'image/png' => 'PNG', 'image/gif' => 'GIF', 'image/webp' => 'WebP',
        ]);

        return array_merge($image->providerOptions($this->providerOptionsKey()), [
            'type' => 'input_image',
            'image_url' => 'data:' . $mime . ';base64,' . base64_encode($content),
        ]);
    }

    /**
     * Get the provider key used to resolve image attachment options.
     */
    protected function providerOptionsKey(): Lab
    {
        return Lab::OpenAI;
    }

    /**
     * Map a question to the OpenAI decisions wire format.
     *
     * @return array<string, mixed>
     */
    protected function mapQuestion(string $name, Question $question): array
    {
        return match (true) {
            $question instanceof Boolean => [
                'type' => 'predicate',
                'name' => $name,
                'instructions' => $this->predicateInstructions($question),
            ],
            $question instanceof Choice => [
                'type' => 'choice',
                'name' => $name,
                'instructions' => $this->toText($question->instructions),
                'choices' => array_map(fn (string $value, string|array|null $description): array => array_filter([
                    'value' => $value,
                    'description' => is_null($description) ? null : $this->toText($description),
                ], fn (mixed $value): bool => $value !== null), array_keys($question->options), $question->options),
            ],
            $question instanceof Score => [
                'type' => 'score',
                'name' => $name,
                'instructions' => $this->toText($question->instructions),
                'levels' => array_map($this->mapLevel(...), $question->levels),
            ],
            default => ['name' => $name, ...$question->toArray()],
        };
    }

    /**
     * Map a score level to a label, keeping the description of levels given as a label and description.
     *
     * @param array<array-key, mixed>|string $level
     * @return array<string, mixed>
     */
    protected function mapLevel(string|array $level): array
    {
        if (is_string($level) || ! is_string($level['label'] ?? null)) {
            return ['label' => $this->toText($level)];
        }

        return array_filter([
            'label' => $level['label'],
            'description' => isset($level['description']) ? $this->toText($level['description']) : null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * Get the predicate instructions, folding in the true and false criteria the endpoint has no field for.
     */
    protected function predicateInstructions(Boolean $question): string
    {
        $instructions = $this->toText($question->instructions);

        foreach ($question->criteria ?? [] as $case => $description) {
            $instructions .= "\n\n" . ucfirst($case) . ': ' . $this->toText($description);
        }

        return $instructions;
    }

    /**
     * Map an answer to an answer object, skipping refusals and unknown answer types.
     *
     * @param array<string, mixed> $answer
     */
    protected function mapAnswer(array $answer, ?Question $question): ?Answer
    {
        $probabilities = array_column($answer['probabilities'] ?? [], 'probability', 'value');

        return match ($answer['type'] ?? null) {
            'predicate' => new BooleanAnswer($answer['probability']),
            'choice' => new ChoiceAnswer((string) $answer['choice'], $probabilities, $answer['confidence'] ?? null),
            'score' => new ScoreAnswer(
                $answer['score'],
                $probabilities,
                $question instanceof Score ? $question->levels : array_column($answer['probabilities'] ?? [], 'label', 'value'),
                $answer['confidence'] ?? null,
            ),
            default => null,
        };
    }

    /**
     * Convert structured content to the text the endpoint accepts.
     *
     * @param array<array-key, mixed>|string $value
     */
    protected function toText(string|array $value): string
    {
        return is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
