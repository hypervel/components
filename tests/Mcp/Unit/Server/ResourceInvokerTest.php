<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mcp\Unit\Server;

use Generator;
use Hypervel\Context\CoroutineContext;
use Hypervel\Mcp\Request;
use Hypervel\Mcp\Server\AppResource;
use Hypervel\Mcp\Server\Contracts\HasUriTemplate;
use Hypervel\Mcp\Server\RequestContext;
use Hypervel\Mcp\Server\ResourceInvoker;
use Hypervel\Mcp\Server\Ui\AppMeta;
use Hypervel\Mcp\Server\Ui\Enums\Library;
use Hypervel\Mcp\Support\UriTemplate;
use Hypervel\Tests\Mcp\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

use function iterator_to_array;

class ResourceInvokerTest extends TestCase
{
    #[TestWith([false], 'eager')]
    #[TestWith([true], 'streamed')]
    public function testInvokesAResourceWithItsUriAndTemplateArgumentsAndRestoresTheCallerContext(bool $streamed): void
    {
        $resource = new class($streamed) extends AppResource implements HasUriTemplate {
            /**
             * Create the resource.
             */
            public function __construct(private bool $streamed)
            {
            }

            /**
             * Match a document format.
             */
            public function uriTemplate(): UriTemplate
            {
                return new UriTemplate('ui://documents/{format}');
            }

            /**
             * Require Alpine for every document.
             */
            public function appMeta(): AppMeta
            {
                return AppMeta::make()->libraries(Library::Alpine);
            }

            /**
             * Report what the handler received.
             */
            public function handle(Request $request): array|Generator
            {
                $received = fn (): array => [
                    'uri' => $request->uri(),
                    'format' => $request->get('format'),
                    'caller' => $request->get('caller'),
                    'scripts' => app('mcp.library_scripts'),
                ];

                return $this->streamed ? (fn (): Generator => yield $received())() : $received();
            }
        };

        $caller = new Request(['caller' => 'tool']);

        RequestContext::run($caller, function () use ($resource, $caller, $streamed): void {
            CoroutineContext::set(RequestContext::LIBRARY_SCRIPTS_CONTEXT_KEY, 'caller scripts');

            $result = (new ResourceInvoker)->invoke($resource, 'ui://documents/html');
            $received = $streamed ? iterator_to_array($result, false)[0] : $result;

            $this->assertSame('ui://documents/html', $received['uri']);
            $this->assertSame('html', $received['format']);
            $this->assertSame('tool', $received['caller']);
            $this->assertStringContainsString('alpinejs', $received['scripts']);
            $this->assertSame($caller, CoroutineContext::get(Request::class));
            $this->assertSame('caller scripts', CoroutineContext::get(RequestContext::LIBRARY_SCRIPTS_CONTEXT_KEY));
        });
    }
}
