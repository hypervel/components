<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature\Providers\OpenAiCompatible;

use Hypervel\Ai\Files\Audio;
use Hypervel\Ai\Files\Document;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Client\Request;
use Hypervel\Http\UploadedFile;
use Hypervel\Support\Facades\Http;
use Hypervel\Support\Facades\Storage;
use Hypervel\Tests\Ai\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function base64_encode;
use function Hypervel\Ai\agent;
use function Hypervel\Tests\Ai\Fixtures\fakeOpenAiCompatibleResponse;
use function json_decode;
use function pack;
use function str_starts_with;

require_once __DIR__ . '/../../../Fixtures/helpers.php';

class MessageMappingTest extends TestCase
{
    /**
     * Configure the OpenAI-compatible provider.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('ai.providers.openai-compatible', [
            'driver' => 'openai-compatible',
            'url' => 'http://localhost:1234/v1',
            'key' => 'test-key',
            'models' => ['text' => ['default' => 'local-model']],
        ]);
    }

    /**
     * Extract the audio content part sent to the OpenAI-compatible endpoint.
     *
     * @return null|array<string, mixed>
     */
    private function openAiCompatibleAudioPart(): ?array
    {
        $request = Http::recorded(fn (Request $request): bool => str_starts_with($request->url(), 'http://localhost:1234'))->first()[0];
        $body = json_decode((string) $request->body(), true);
        $userMessage = collect($body['messages'])->firstWhere('role', 'user');

        return collect($userMessage['content'])->firstWhere('type', 'input_audio');
    }

    /**
     * Build minimal valid WAV audio bytes.
     */
    private function wavBytes(): string
    {
        return 'RIFF' . pack('V', 36) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8) . 'data' . pack('V', 0);
    }

    public function testBase64AudioAttachmentMapsToInputAudioWithFormatFromMimeType(): void
    {
        Http::fake(['*' => fakeOpenAiCompatibleResponse('Heard it')]);

        agent()->prompt(
            'Transcribe this.',
            attachments: [Audio::fromBase64(base64_encode('fake-audio'), 'audio/mpeg')],
            provider: 'openai-compatible',
        );

        $this->assertSame([
            'type' => 'input_audio',
            'input_audio' => ['data' => base64_encode('fake-audio'), 'format' => 'mp3'],
        ], $this->openAiCompatibleAudioPart());
    }

    public function testStoredAudioAttachmentIsReadFromTheDiskAndSentAsBase64(): void
    {
        Storage::fake('recordings');
        Storage::disk('recordings')->put('call.wav', 'wav-bytes');

        Http::fake(['*' => fakeOpenAiCompatibleResponse('Heard it')]);

        agent()->prompt(
            'Transcribe this call.',
            attachments: [Audio::fromStorage('call.wav', 'recordings')],
            provider: 'openai-compatible',
        );

        $this->assertSame(['data' => base64_encode('wav-bytes'), 'format' => 'wav'], $this->openAiCompatibleAudioPart()['input_audio']);
    }

    public function testRemoteAudioAttachmentIsDownloadedAndSentAsBase64(): void
    {
        Http::fake([
            'https://example.com/note.wav' => Http::response('wav-bytes', 200, ['Content-Type' => 'audio/wav']),
            'http://localhost:1234/*' => fakeOpenAiCompatibleResponse('Heard it'),
        ]);

        agent()->prompt(
            'Transcribe this.',
            attachments: [Audio::fromUrl('https://example.com/note.wav')],
            provider: 'openai-compatible',
        );

        $this->assertSame(['data' => base64_encode('wav-bytes'), 'format' => 'wav'], $this->openAiCompatibleAudioPart()['input_audio']);
    }

    #[TestWith(['note.mp3', 'mp3-bytes', null, 'mp3'])]
    #[TestWith(['note.wav', 'wav-bytes', 'Audio/WAV', 'wav'])]
    public function testUploadedAudioFileMapsToInputAudio(string $filename, string $content, ?string $mimeType, string $format): void
    {
        Http::fake(['*' => fakeOpenAiCompatibleResponse('Heard it')]);

        $backingFile = UploadedFile::fake()->createWithContent($filename, $content);
        $file = $mimeType !== null
            ? new UploadedFile($backingFile->getPathname(), $filename, $mimeType, test: true)
            : $backingFile;

        agent()->prompt(
            'Transcribe this.',
            attachments: [$file],
            provider: 'openai-compatible',
        );

        $this->assertSame(['data' => base64_encode($content), 'format' => $format], $this->openAiCompatibleAudioPart()['input_audio']);
    }

    #[DataProvider('audioMimeFormats')]
    public function testAudioFormatIsDerivedFromTheMimeType(string $mimeType, string $format): void
    {
        Http::fake(['*' => fakeOpenAiCompatibleResponse('Heard it')]);

        agent()->prompt(
            'Transcribe this.',
            attachments: [Audio::fromBase64(base64_encode('fake-audio'), $mimeType)],
            provider: 'openai-compatible',
        );

        $this->assertSame($format, $this->openAiCompatibleAudioPart()['input_audio']['format']);
    }

    /**
     * Return audio MIME types and expected input_audio formats.
     */
    public static function audioMimeFormats(): array
    {
        return [
            ['audio/x-wav', 'wav'],
            ['audio/mp4', 'm4a'],
            ['audio/x-flac', 'flac'],
            ['audio/ogg; codecs=opus', 'ogg'],
            ['audio/webm', 'webm'],
        ];
    }

    public function testAudioFormatIsDetectedFromTheContentWhenTheMimeTypeIsMissing(): void
    {
        Http::fake(['*' => fakeOpenAiCompatibleResponse('Heard it')]);

        agent()->prompt(
            'Transcribe this.',
            attachments: [Audio::fromBase64(base64_encode($this->wavBytes()))],
            provider: 'openai-compatible',
        );

        $this->assertSame(['data' => base64_encode($this->wavBytes()), 'format' => 'wav'], $this->openAiCompatibleAudioPart()['input_audio']);
    }

    public function testAudioFormatIsDetectedFromTheContentWhenTheRemoteMimeTypeIsNotAudio(): void
    {
        Http::fake([
            'https://example.com/note' => Http::response($this->wavBytes(), 200, ['Content-Type' => 'application/octet-stream']),
            'http://localhost:1234/*' => fakeOpenAiCompatibleResponse('Heard it'),
        ]);

        agent()->prompt(
            'Transcribe this.',
            attachments: [Audio::fromUrl('https://example.com/note')],
            provider: 'openai-compatible',
        );

        $this->assertSame('wav', $this->openAiCompatibleAudioPart()['input_audio']['format']);
    }

    public function testAudioAttachmentsWhoseContentIsNotAudioThrow(): void
    {
        Http::fake(['*' => fakeOpenAiCompatibleResponse('Heard it')]);

        try {
            agent()->prompt(
                'Transcribe this.',
                attachments: [Audio::fromBase64(base64_encode('not audio'))],
                provider: 'openai-compatible',
            );
            $this->fail('Expected non-audio attachment content to throw.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Unable to determine the audio format of [text/plain] content.', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function testDocumentAttachmentsThrow(): void
    {
        Http::fake(['*' => fakeOpenAiCompatibleResponse('Hello')]);

        try {
            agent()->prompt(
                'What is in this document?',
                attachments: [Document::fromString('contents', 'text/plain')],
                provider: 'openai-compatible',
            );
            $this->fail('Expected unsupported document attachments to throw.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'OpenAiCompatible does not support document attachments. Only image and audio attachments are supported.',
                $exception->getMessage(),
            );
        }

        Http::assertNothingSent();
    }
}
