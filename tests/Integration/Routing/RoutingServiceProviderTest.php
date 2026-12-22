<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Routing;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Hypervel\Context\RequestContext;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Http\Request;
use Hypervel\Http\UploadedFile;
use Hypervel\Testbench\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

use function error_get_last;
use function get_error_handler;
use function trigger_error;

class RoutingServiceProviderTest extends TestCase
{
    public function testResolvingPsrRequest(): void
    {
        $psrRequest = $this->app->make(ServerRequestInterface::class);

        $this->assertInstanceOf(ServerRequestInterface::class, $psrRequest);
        $this->assertInstanceOf(ServerRequest::class, $psrRequest);
        $this->assertNotSame($psrRequest, $this->app->make(ServerRequestInterface::class));
    }

    public function testReadingAnUploadDoesNotCatchAnotherCoroutinesWarning(): void
    {
        $file = UploadedFile::fake()->createWithContent('upload.txt', 'contents');
        RequestContext::set(Request::create('/', 'POST', files: ['documents' => [$file]]));
        $request = $this->app->make(ServerRequestInterface::class);
        $stream = $request->getUploadedFiles()['documents'][0]->getStream();
        $handler = get_error_handler();
        $reader = Coroutine::create(static function () use ($stream, &$contents): void {
            $contents = $stream->getContents();
        });

        try {
            $this->assertTrue(EngineCoroutine::exists($reader));
            @trigger_error('Sibling warning', E_USER_WARNING);
            $this->assertSame('Sibling warning', error_get_last()['message'] ?? null);
        } finally {
            $this->assertTrue(Coroutine::joinUninterruptibly([$reader], 2));
        }

        $this->assertSame('contents', $contents);
        $this->assertSame($handler, get_error_handler());

        $stream->close();
        $this->assertThrows($stream->getContents(...), RuntimeException::class);
    }

    public function testResolvingPsrResponse(): void
    {
        $psrResponse = $this->app->make(ResponseInterface::class);

        $this->assertInstanceOf(ResponseInterface::class, $psrResponse);
        $this->assertInstanceOf(Response::class, $psrResponse);
        $this->assertNotSame($psrResponse, $this->app->make(ResponseInterface::class));
    }
}
