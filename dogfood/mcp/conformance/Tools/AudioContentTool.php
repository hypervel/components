<?php

declare(strict_types=1);

namespace Hypervel\Dogfood\Mcp\Conformance\Tools;

use Hypervel\Dogfood\Mcp\Conformance\Fixtures;
use Hypervel\Mcp\Request;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\Server\Tool;

use function base64_decode;

class AudioContentTool extends Tool
{
    protected string $name = 'test_audio_content';

    protected string $description = 'Tests audio content response';

    /**
     * Return the audio content fixture.
     */
    public function handle(Request $request): Response
    {
        return Response::audio(base64_decode(Fixtures::AUDIO_BASE64, true), 'audio/wav');
    }
}
