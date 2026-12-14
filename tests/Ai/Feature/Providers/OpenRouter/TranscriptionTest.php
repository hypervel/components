<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature\Providers\OpenRouter;

use GuzzleHttp\Promise\PromiseInterface;
use Hypervel\Ai\Exceptions\ProviderOverloadedException;
use Hypervel\Ai\Exceptions\RateLimitedException;
use Hypervel\Ai\Files\Audio;
use Hypervel\Ai\Transcription;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Client\Request;
use Hypervel\Http\Client\RequestException;
use Hypervel\Http\UploadedFile;
use Hypervel\Support\Facades\Http;
use Hypervel\Tests\Ai\TestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function array_key_exists;
use function base64_decode;
use function base64_encode;
use function Hypervel\Tests\Ai\Fixtures\wavBytes;
use function json_decode;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;
use function substr;

require_once __DIR__ . '/../../../Fixtures/helpers.php';

/**
 * Create an OpenRouter transcription response.
 */
function fakeOpenRouterTranscriptionResponse(string $text = 'Hello, world!'): PromiseInterface
{
    return Http::response([
        'text' => $text,
        'usage' => [
            'seconds' => 1.5,
            'total_tokens' => 30,
            'input_tokens' => 20,
            'output_tokens' => 10,
            'cost' => 0.000100,
        ],
    ]);
}

class TranscriptionTest extends TestCase
{
    /**
     * Configure the OpenRouter credentials.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('ai.providers.openrouter.key', 'test-key');
    }

    public function testTranscriptionRequestPostsToCorrectEndpointAsJson(): void
    {
        Http::fake(['*' => fakeOpenRouterTranscriptionResponse()]);

        Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')->generate(provider: 'openrouter');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://openrouter.ai/api/v1/audio/transcriptions'
            && str_contains($request->header('Content-Type')[0] ?? '', 'application/json'));
    }

    public function testTranscriptionRequestSendsAudioAsBase64WithFormatFromMimeType(): void
    {
        Http::fake(['*' => fakeOpenRouterTranscriptionResponse()]);

        Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')->generate(provider: 'openrouter');

        Http::assertSent(function (Request $request): bool {
            $body = json_decode($request->body(), true);

            return $body['input_audio']['data'] === base64_encode('fake-audio')
                && $body['input_audio']['format'] === 'mp3';
        });
    }

    public function testTranscriptionDiarizeThrowsLogicExceptionWithoutSendingRequest(): void
    {
        Http::fake(['*' => fakeOpenRouterTranscriptionResponse()]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('OpenRouter does not support diarized transcription. Use the ElevenLabs, Mistral, or Gemini provider for diarization.');

        try {
            Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
                ->diarize()
                ->generate(provider: 'openrouter');
        } finally {
            Http::assertNothingSent();
        }
    }

    #[DataProvider('audioMimeTypes')]
    public function testTranscriptionMapsAudioMimeTypesToOpenRouterFormatValues(string $mimeType, string $expectedFormat): void
    {
        Http::fake(['*' => fakeOpenRouterTranscriptionResponse()]);

        Transcription::fromBase64(base64_encode('fake-audio'), $mimeType)->generate(provider: 'openrouter');

        Http::assertSent(fn (Request $request): bool => json_decode($request->body(), true)['input_audio']['format'] === $expectedFormat);
    }

    /**
     * Get audio MIME types and their OpenRouter formats.
     */
    public static function audioMimeTypes(): array
    {
        return [
            'mp3 via audio/mpeg' => ['audio/mpeg', 'mp3'],
            'mp3 via audio/mp3' => ['audio/mp3', 'mp3'],
            'wav via audio/wav' => ['audio/wav', 'wav'],
            'wav via audio/x-wav' => ['audio/x-wav', 'wav'],
            'm4a via audio/m4a' => ['audio/m4a', 'm4a'],
            'm4a via audio/mp4' => ['audio/mp4', 'm4a'],
            'm4a via audio/x-m4a' => ['audio/x-m4a', 'm4a'],
            'ogg via audio/ogg' => ['audio/ogg', 'ogg'],
            'ogg via audio/ogg opus' => ['audio/ogg; codecs=opus', 'ogg'],
            'flac via audio/flac' => ['audio/flac', 'flac'],
            'aiff via audio/aiff' => ['audio/aiff', 'aiff'],
            'flac via audio/x-flac' => ['audio/x-flac', 'flac'],
            'webm via audio/webm' => ['audio/webm', 'webm'],
            'aac via audio/aac' => ['audio/aac', 'aac'],
        ];
    }

    #[TestWith(['audio/pcm'])]
    #[TestWith(['Audio/PCM'])]
    public function testTranscriptionWrapsRawPcmAudioInAWavHeaderAndSendsAsWavFormat(string $mimeType): void
    {
        Http::fake(['*' => fakeOpenRouterTranscriptionResponse()]);

        $pcm = str_repeat("\x01\x00", 1000);

        Transcription::fromBase64(base64_encode($pcm), $mimeType)->generate(provider: 'openrouter');

        Http::assertSent(function (Request $request) use ($pcm): bool {
            $body = json_decode($request->body(), true);

            $sent = base64_decode((string) $body['input_audio']['data']);

            return $body['input_audio']['format'] === 'wav'
                && str_starts_with($sent, 'RIFF')
                && substr($sent, 8, 4) === 'WAVE'
                && str_ends_with($sent, $pcm);
        });
    }

    #[TestWith(['base64'])]
    #[TestWith(['upload'])]
    public function testTranscriptionDetectsMissingOrGenericMimeTypeFromAudioBytes(string $source): void
    {
        $wav = wavBytes();

        Http::fake(['*' => fakeOpenRouterTranscriptionResponse()]);

        $pending = match ($source) {
            'base64' => Transcription::fromBase64(base64_encode($wav)),
            'upload' => Transcription::fromUpload(UploadedFile::fake()->createWithContent('note.bin', $wav)),
        };

        $pending->generate(provider: 'openrouter');

        Http::assertSent(function (Request $request) use ($wav): bool {
            $body = json_decode($request->body(), true);

            return $body['input_audio']['format'] === 'wav'
                && $body['input_audio']['data'] === base64_encode($wav);
        });
    }

    public function testTranscriptionRejectsInvalidBase64AudioBeforeSendingRequest(): void
    {
        Http::fake();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid base64 file content.');

        try {
            Transcription::fromBase64('invalid!', 'audio/wav')->generate(provider: 'openrouter');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function testTranscriptionRejectsRemoteParameterizedPcmAndRespectsExplicitOverride(): void
    {
        $pcm = str_repeat("\x01\x00", 100);

        Http::fake([
            'https://example.com/clip.pcm' => Http::response($pcm, 200, ['Content-Type' => 'audio/pcm; rate=16000']),
            'https://openrouter.ai/*' => fakeOpenRouterTranscriptionResponse(),
        ]);

        $remote = Audio::fromUrl('https://example.com/clip.pcm');
        $this->assertSame('audio/pcm', $remote->mimeType());

        try {
            Transcription::of($remote)->generate(provider: 'openrouter');
            $this->fail('Expected parameterized remote PCM to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Unsupported audio MIME type [audio/pcm; rate=16000]', $exception->getMessage());
        }

        Http::assertSentCount(1);

        Transcription::of(Audio::fromUrl('https://example.com/clip.pcm', 'audio/pcm'))
            ->generate(provider: 'openrouter');

        Http::assertSent(function (Request $request) use ($pcm): bool {
            if (! str_starts_with($request->url(), 'https://openrouter.ai/')) {
                return false;
            }

            $body = json_decode($request->body(), true);
            $sent = base64_decode((string) $body['input_audio']['data']);

            return $body['input_audio']['format'] === 'wav'
                && str_starts_with($sent, 'RIFF')
                && substr($sent, 8, 4) === 'WAVE'
                && str_ends_with($sent, $pcm);
        });
    }

    public function testTranscriptionRejectsUnrecognizedContentWhenMimeTypeIsAbsent(): void
    {
        Http::fake();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported audio MIME type [text/plain] for OpenRouter.');

        try {
            Transcription::fromBase64(base64_encode('not-audio'))->generate(provider: 'openrouter');
        } finally {
            Http::assertNothingSent();
        }
    }

    #[TestWith(['audio/midi'])]
    #[TestWith(['Audio/PCM; rate=16000'])]
    public function testTranscriptionThrowsInvalidArgumentExceptionForUnsupportedMimeType(string $mimeType): void
    {
        Http::fake();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unsupported audio MIME type [{$mimeType}]");

        try {
            Transcription::fromBase64(base64_encode('fake-audio'), $mimeType)->generate(provider: 'openrouter');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function testTranscriptionRequestIncludesLanguageWhenSpecified(): void
    {
        Http::fake(['*' => fakeOpenRouterTranscriptionResponse()]);

        Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
            ->language('fr')
            ->generate(provider: 'openrouter');

        Http::assertSent(fn (Request $request): bool => json_decode($request->body(), true)['language'] === 'fr');
    }

    public function testTranscriptionRequestOmitsLanguageWhenNotSpecified(): void
    {
        Http::fake(['*' => fakeOpenRouterTranscriptionResponse()]);

        Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')->generate(provider: 'openrouter');

        Http::assertSent(fn (Request $request): bool => ! array_key_exists('language', json_decode($request->body(), true)));
    }

    public function testTranscriptionUsesDefaultModelWhenNoneSpecified(): void
    {
        Http::fake(['*' => fakeOpenRouterTranscriptionResponse()]);

        Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')->generate(provider: 'openrouter');

        Http::assertSent(fn (Request $request): bool => json_decode($request->body(), true)['model'] === 'openai/gpt-transcribe');
    }

    public function testTranscriptionResponseTextIsCorrectlyParsed(): void
    {
        Http::fake(['*' => fakeOpenRouterTranscriptionResponse('Hello, world!')]);

        $response = Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')->generate(provider: 'openrouter');

        $this->assertSame('Hello, world!', $response->text);
        $this->assertCount(0, $response->segments);
        $this->assertSame('openrouter', $response->meta->provider);
        $this->assertSame('openai/gpt-transcribe', $response->meta->model);
    }

    public function testTheRawTranscriptionResponseExposesProviderSpecificUsage(): void
    {
        Http::fake(['*' => fakeOpenRouterTranscriptionResponse()]);

        $response = Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')->generate(provider: 'openrouter');

        $this->assertSame(0.000100, $response->raw->json('usage.cost'));
    }

    public function testTranscriptionUsageIsCorrectlyParsed(): void
    {
        Http::fake(['*' => Http::response([
            'text' => 'Hello',
            'usage' => [
                'seconds' => 2.0,
                'total_tokens' => 150,
                'input_tokens' => 100,
                'output_tokens' => 50,
                'cost' => 0.0005,
            ],
        ])]);

        $response = Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')->generate(provider: 'openrouter');

        $this->assertSame(100, $response->usage->inputTokens);
        $this->assertSame(50, $response->usage->outputTokens);
    }

    public function testTranscriptionRequestSendsBearerToken(): void
    {
        Http::fake(['*' => fakeOpenRouterTranscriptionResponse()]);

        Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')->generate(provider: 'openrouter');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer test-key'));
    }

    public function testTranscriptionRateLimitResponseThrowsRateLimitedException(): void
    {
        $this->expectException(RateLimitedException::class);
        Http::fake([
            'openrouter.ai/*' => Http::response([
                'error' => [
                    'message' => 'Rate limit exceeded',
                    'code' => 429,
                ],
            ], 429),
        ]);

        Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
            ->generate(provider: 'openrouter', model: 'openai/whisper-1');
    }

    public function testTranscriptionOverloadedResponseThrowsProviderOverloadedException(): void
    {
        $this->expectException(ProviderOverloadedException::class);
        Http::fake([
            'openrouter.ai/*' => Http::response([
                'error' => [
                    'message' => 'Service overloaded',
                    'code' => 503,
                ],
            ], 503),
        ]);

        Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
            ->generate(provider: 'openrouter', model: 'openai/whisper-1');
    }

    public function testTranscriptionHttpErrorResponseThrowsRequestException(): void
    {
        $this->expectException(RequestException::class);
        Http::fake([
            'openrouter.ai/*' => Http::response([
                'error' => [
                    'message' => 'Invalid audio format',
                    'code' => 400,
                ],
            ], 400),
        ]);

        Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
            ->generate(provider: 'openrouter', model: 'openai/whisper-1');
    }

    public function testTranscriptionReportsTheAudioDurationReturnedInUsage(): void
    {
        Http::fake(['*' => Http::response([
            'text' => 'Hello, world!',
            'usage' => ['seconds' => 9.2, 'input_tokens' => 83, 'output_tokens' => 30],
        ])]);

        $response = Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
            ->generate(provider: 'openrouter', model: 'openai/whisper-1');

        $this->assertSame(9.2, $response->usage->audioSeconds);
        $this->assertSame(83, $response->usage->inputTokens);
    }

    public function testTranscriptionLeavesTheAudioDurationNullWhenNotReturned(): void
    {
        Http::fake(['*' => Http::response(['text' => 'Hello, world!'])]);

        $response = Transcription::fromBase64(base64_encode('fake-audio'), 'audio/mp3')
            ->generate(provider: 'openrouter', model: 'openai/whisper-1');

        $this->assertNull($response->usage->audioSeconds);
    }
}
