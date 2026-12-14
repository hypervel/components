<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\Concerns;

use Generator;
use Hypervel\Ai\Gateway\StepContext;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Http\Client\LineReader;
use Psr\Http\Message\StreamInterface;
use WeakMap;

use function json_decode;
use function json_last_error;
use function str_starts_with;
use function substr;
use function trim;

trait ParsesServerSentEvents
{
    /**
     * Isolate pending bytes while readLine overrides still receive the original stream.
     *
     * @var null|WeakMap<StreamInterface, LineReader>
     */
    private ?WeakMap $lineReaders = null;

    /**
     * The generation attempt for each active response body.
     *
     * @var null|WeakMap<StreamInterface, StepContext>
     */
    private ?WeakMap $streamSteps = null;

    /**
     * Associate the attempt with its response body without changing the protected parser signature.
     */
    private function trackStreamStep(StreamInterface $stream, StepContext $step): void
    {
        $this->streamSteps ??= new WeakMap;
        $this->streamSteps[$stream] = $step;
    }

    /**
     * Keep the last reported counts available if a later stream read fails.
     */
    private function recordStreamUsage(StreamInterface $stream, TextUsage $usage): TextUsage
    {
        if (isset($this->streamSteps[$stream])) {
            $this->streamSteps[$stream]->reportedUsage = $usage;
        }

        return $usage;
    }

    /**
     * Parse an SSE stream body into decoded JSON data objects.
     */
    protected function parseServerSentEvents(StreamInterface $streamBody): Generator
    {
        while (($line = $this->readLine($streamBody)) !== '' || ! $streamBody->eof()) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (! str_starts_with($line, 'data:')) {
                continue;
            }

            $data = trim(substr($line, 5));

            if ($data === '[DONE]') {
                return;
            }

            $decoded = json_decode($data, true);

            if (json_last_error() === JSON_ERROR_NONE && $decoded !== null) {
                yield $decoded;
            }
        }
    }

    /**
     * Read one line without waiting for a larger body buffer to fill.
     */
    protected function readLine(StreamInterface $streamBody): string
    {
        $this->lineReaders ??= new WeakMap;

        return ($this->lineReaders[$streamBody] ??= new LineReader)->readLine($streamBody);
    }
}
