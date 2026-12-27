<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mcp\Unit;

use Hypervel\Context\CoroutineContext;
use Hypervel\Mcp\Enums\Role;
use Hypervel\Mcp\Request;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\Schema\Icon;
use Hypervel\Mcp\Server\Attributes\Icon as IconAttribute;
use Hypervel\Mcp\Server\Content\Audio;
use Hypervel\Mcp\Server\Content\Blob;
use Hypervel\Mcp\Server\Content\EmbeddedResource;
use Hypervel\Mcp\Server\Content\Image;
use Hypervel\Mcp\Server\Content\Notification;
use Hypervel\Mcp\Server\Content\ResourceLink;
use Hypervel\Mcp\Server\Content\Text;
use Hypervel\Mcp\Server\Resource;
use Hypervel\Support\Facades\File;
use Hypervel\Tests\Mcp\Fixtures\AnnotatedResource;
use Hypervel\Tests\Mcp\Fixtures\DailyPlanResource;
use Hypervel\Tests\Mcp\Fixtures\UriTemplateUserFileResource;
use Hypervel\Tests\Mcp\TestCase;
use InvalidArgumentException;
use JsonException;

use function base64_encode;
use function file_put_contents;
use function is_dir;
use function json_decode;
use function json_encode;
use function mkdir;

class ResponseTest extends TestCase
{
    protected array $createdFiles = [];

    protected function tearDown(): void
    {
        File::delete($this->createdFiles);

        parent::tearDown();
    }

    public function testCreatesANotificationResponse(): void
    {
        $response = Response::notification('test.method', ['key' => 'value']);

        $this->assertInstanceOf(Notification::class, $response->content());
        $this->assertTrue($response->isNotification());
        $this->assertFalse($response->isError());
        $this->assertSame(Role::User, $response->role());
    }

    public function testCreatesATextResponse(): void
    {
        $response = Response::text('Hello world');

        $this->assertInstanceOf(Text::class, $response->content());
        $this->assertFalse($response->isNotification());
        $this->assertFalse($response->isError());
        $this->assertSame(Role::User, $response->role());
    }

    public function testCreatesABlobResponse(): void
    {
        $response = Response::blob('binary content');

        $this->assertInstanceOf(Blob::class, $response->content());
        $this->assertFalse($response->isNotification());
        $this->assertFalse($response->isError());
        $this->assertSame(Role::User, $response->role());
    }

    public function testCreatesAnErrorResponse(): void
    {
        $response = Response::error('Something went wrong');

        $this->assertInstanceOf(Text::class, $response->content());
        $this->assertFalse($response->isNotification());
        $this->assertTrue($response->isError());
        $this->assertSame(Role::User, $response->role());
    }

    public function testCreatesAnImageResponse(): void
    {
        $response = Response::image('raw-bytes');

        $this->assertInstanceOf(Image::class, $response->content());
        $this->assertFalse($response->isNotification());
        $this->assertFalse($response->isError());
        $this->assertSame(Role::User, $response->role());
    }

    public function testCreatesAnImageResponseWithCustomMimeType(): void
    {
        $response = Response::image('raw-bytes', 'image/webp');

        $this->assertInstanceOf(Image::class, $response->content());
        $this->assertSame('image/webp', $response->content()->toArray()['mimeType']);
    }

    public function testCreatesAnAudioResponse(): void
    {
        $response = Response::audio('raw-bytes');

        $this->assertInstanceOf(Audio::class, $response->content());
        $this->assertFalse($response->isNotification());
        $this->assertFalse($response->isError());
        $this->assertSame(Role::User, $response->role());
    }

    public function testCreatesAnAudioResponseWithCustomMimeType(): void
    {
        $response = Response::audio('raw-bytes', 'audio/mp3');

        $this->assertInstanceOf(Audio::class, $response->content());
        $this->assertSame('audio/mp3', $response->content()->toArray()['mimeType']);
    }

    public function testCreatesImageResponseWithContentMeta(): void
    {
        $response = Response::image('raw-bytes')->withMeta(['source' => 'camera']);

        $this->assertInstanceOf(Image::class, $response->content());
        $this->assertArrayHasKey('_meta', $response->content()->toArray());
        $this->assertSame(['source' => 'camera'], $response->content()->toArray()['_meta']);
    }

    public function testCreatesAudioResponseWithContentMeta(): void
    {
        $response = Response::audio('raw-bytes')->withMeta(['duration' => '3.5s']);

        $this->assertInstanceOf(Audio::class, $response->content());
        $this->assertArrayHasKey('_meta', $response->content()->toArray());
        $this->assertSame(['duration' => '3.5s'], $response->content()->toArray()['_meta']);
    }

    public function testCanConvertResponseToAssistantRole(): void
    {
        $response = Response::text('Original message');
        $assistantResponse = $response->asAssistant();

        $this->assertInstanceOf(Text::class, $assistantResponse->content());
        $this->assertSame(Role::Assistant, $assistantResponse->role());
        $this->assertFalse($assistantResponse->isError());
    }

    public function testPreservesErrorStateWhenConvertingToAssistantRole(): void
    {
        $response = Response::error('Error message');
        $assistantResponse = $response->asAssistant();

        $this->assertInstanceOf(Text::class, $assistantResponse->content());
        $this->assertSame(Role::Assistant, $assistantResponse->role());
        $this->assertTrue($assistantResponse->isError());
    }

    public function testCreatesAJsonResponse(): void
    {
        $data = ['key' => 'value', 'number' => 123];
        $response = Response::json($data);

        $this->assertInstanceOf(Text::class, $response->content());
        $this->assertFalse($response->isNotification());
        $this->assertFalse($response->isError());
        $this->assertSame(Role::User, $response->role());

        $content = $response->content();
        $this->assertSame(json_encode($data, JSON_THROW_ON_ERROR), (string) $content);
    }

    public function testHandlesNestedArraysInJsonResponse(): void
    {
        $data = [
            'user' => [
                'name' => 'John Doe',
                'email' => 'john@example.com',
                'roles' => ['admin', 'developer'],
            ],
            'active' => true,
        ];
        $response = Response::json($data);

        $this->assertInstanceOf(Text::class, $response->content());

        $content = $response->content();
        $this->assertSame(json_encode($data, JSON_THROW_ON_ERROR), (string) $content);
    }

    public function testThrowsJsonExceptionForInvalidJsonData(): void
    {
        $data = ['invalid' => INF];

        $this->expectException(JsonException::class);
        Response::json($data);
    }

    public function testHandlesEmptyArrayInJsonResponse(): void
    {
        $data = [];
        $response = Response::json($data);

        $this->assertInstanceOf(Text::class, $response->content());

        $content = $response->content();
        $this->assertSame(json_encode($data, JSON_THROW_ON_ERROR), (string) $content);
    }

    public function testCreatesTextResponseWithContentMeta(): void
    {
        $response = Response::text('Hello')->withMeta(['author' => 'John']);

        $this->assertInstanceOf(Text::class, $response->content());
        $this->assertArrayHasKey('_meta', $response->content()->toArray());
        $this->assertSame(['author' => 'John'], $response->content()->toArray()['_meta']);
    }

    public function testCreatesBlobResponseWithContentMeta(): void
    {
        $response = Response::blob('binary')->withMeta(['encoding' => 'utf-8']);

        $this->assertInstanceOf(Blob::class, $response->content());
        $this->assertArrayHasKey('_meta', $response->content()->toArray());
        $this->assertSame(['encoding' => 'utf-8'], $response->content()->toArray()['_meta']);
    }

    public function testCreatesANotificationResponseWithContentMeta(): void
    {
        $response = Response::notification('test/event', ['data' => 'value'])->withMeta(['author' => 'system']);

        $this->assertInstanceOf(Notification::class, $response->content());
        $this->assertArrayHasKey('_meta', $response->content()->toArray()['params']);
        $this->assertSame(['author' => 'system'], $response->content()->toArray()['params']['_meta']);
    }

    public function testThrowsExceptionWhenArrayContainsANonResponseObject(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Response::make([
            Response::text('Valid'),
            'Invalid string',
        ]);
    }

    public function testThrowsExceptionWhenArrayContainsNestedResponseFactory(): void
    {
        $nestedFactory = Response::make(Response::text('Nested'));

        $this->expectException(InvalidArgumentException::class);
        Response::make([
            Response::text('First'),
            $nestedFactory,
            Response::text('Third'),
        ]);
    }

    public function testThrowsExceptionWhenAnArrayContainsNull(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Response::make([
            Response::text('Valid'),
            null,
        ]);
    }

    public function testReadsHtmlContentFromARelativeFilePath(): void
    {
        $dir = resource_path();

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $this->createdFiles[] = $dir . '/test-response.html';
        file_put_contents($dir . '/test-response.html', '<html><body>From File</body></html>');

        $response = Response::html('test-response.html');

        $this->assertInstanceOf(Text::class, $response->content());
        $this->assertSame('<html><body>From File</body></html>', (string) $response->content());
    }

    public function testReadsHtmlContentFromAnAbsoluteFilePath(): void
    {
        $path = base_path('mcp-test-absolute.html');
        $this->createdFiles[] = $path;

        file_put_contents($path, '<div>Absolute</div>');

        $response = Response::html($path);

        $this->assertSame('<div>Absolute</div>', (string) $response->content());
    }

    public function testCreatesAResponseFromABladeView(): void
    {
        $viewDir = resource_path('views');

        if (! is_dir($viewDir)) {
            mkdir($viewDir, 0755, true);
        }

        $this->createdFiles[] = $viewDir . '/mcp-view-test.blade.php';
        file_put_contents($viewDir . '/mcp-view-test.blade.php', '<p>{{ $name }}</p>');

        $response = Response::view('mcp-view-test', ['name' => 'Test']);

        $this->assertInstanceOf(Text::class, $response->content());
        $this->assertStringContainsString('<p>Test</p>', (string) $response->content());
        $this->assertFalse($response->isError());
    }

    public function testThrowsExceptionForMissingHtmlFile(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('File not found at path [/nonexistent/path/missing.html].');
        Response::html('/nonexistent/path/missing.html');
    }

    public function testCreatesCompactJsonResponse(): void
    {
        $data = ['key' => 'value', 'number' => 123];
        $response = Response::json($data);

        $this->assertInstanceOf(Text::class, $response->content());

        $content = (string) $response->content();
        $this->assertSame('{"key":"value","number":123}', $content);
        $this->assertStringNotContainsString("\n", $content);
    }

    public function testCreatesAResourceLinkFromAUriString(): void
    {
        $response = Response::resourceLink(
            'file:///data/report.json',
            'Monthly Report',
            'application/json',
            description: 'Generated sales report',
        );

        $this->assertEquals([
            'type' => 'resource_link',
            'uri' => 'file:///data/report.json',
            'name' => 'Monthly Report',
            'description' => 'Generated sales report',
            'mimeType' => 'application/json',
        ], $response->content()->toArray());
    }

    public function testRequiresANameWhenCreatingAResourceLinkFromAUriString(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Resource link name is required when using a URI string.');
        Response::resourceLink('file:///data/report.json');
    }

    public function testCreatesAResourceLinkFromAResourceClassString(): void
    {
        $response = Response::resourceLink(DailyPlanResource::class);

        $payload = $response->content()->toArray();

        $this->assertSame('resource_link', $payload['type']);
        $this->assertSame((new DailyPlanResource)->uri(), $payload['uri']);
        $this->assertSame((new DailyPlanResource)->name(), $payload['name']);
        $this->assertSame((new DailyPlanResource)->mimeType(), $payload['mimeType']);
    }

    public function testCreatesAResourceLinkFromAResourceInstance(): void
    {
        $resource = new DailyPlanResource;
        $response = Response::resourceLink($resource);

        $this->assertSame($resource->uri(), $response->content()->toArray()['uri']);
    }

    public function testInheritsAnnotationsFromAResource(): void
    {
        $response = Response::resourceLink(AnnotatedResource::class);

        $this->assertEquals([
            'audience' => ['user'],
            'priority' => 0.7,
            'lastModified' => '2026-05-01T00:00:00Z',
        ], $response->content()->toArray()['annotations']);
    }

    public function testWrapsAPreBuiltResourceLinkInstance(): void
    {
        $link = new ResourceLink(
            'file:///data/report.json',
            'Monthly Report',
            annotations: [
                'audience' => ['user', 'assistant'],
                'priority' => 0.9,
                'lastModified' => '2026-05-07T12:00:00Z',
            ],
        );

        $response = Response::resourceLink($link);

        $this->assertSame($link, $response->content());
        $this->assertEquals([
            'type' => 'resource_link',
            'uri' => 'file:///data/report.json',
            'name' => 'Monthly Report',
            'annotations' => [
                'audience' => ['user', 'assistant'],
                'priority' => 0.9,
                'lastModified' => '2026-05-07T12:00:00Z',
            ],
        ], $response->content()->toArray());
    }

    public function testAllowsOverridingFieldsWhenGivenAResource(): void
    {
        $response = Response::resourceLink(
            DailyPlanResource::class,
            title: 'Custom Title',
            size: 4096,
        );

        $payload = $response->content()->toArray();

        $this->assertSame('Custom Title', $payload['title']);
        $this->assertSame(4096, $payload['size']);
    }

    public function testInheritsIconsFromAResourceWhenNoneAreProvided(): void
    {
        $resource = new class extends Resource {
            protected string $uri = 'file://resources/iconic';

            public function handle(): string
            {
                return 'content';
            }

            public function icons(): array
            {
                return [new Icon('https://example.com/resource.png', mimeType: 'image/png')];
            }
        };

        $response = Response::resourceLink($resource);

        $this->assertSame([
            ['src' => 'https://example.com/resource.png', 'mimeType' => 'image/png'],
        ], $response->content()->toArray()['icons']);
    }

    public function testInheritsIconAttributesFromAResourceWhenNoneAreProvided(): void
    {
        $response = Response::resourceLink(new ResponseResourceWithIconAttribute);

        $this->assertSame([
            ['src' => 'https://example.com/attribute-resource.png', 'mimeType' => 'image/png'],
        ], $response->content()->toArray()['icons']);
    }

    public function testLetsExplicitIconsOverrideTheResourceIcons(): void
    {
        $resource = new class extends Resource {
            protected string $uri = 'file://resources/iconic';

            public function handle(): string
            {
                return 'content';
            }

            public function icons(): array
            {
                return [new Icon('https://example.com/inherited.png')];
            }
        };

        $response = Response::resourceLink(
            $resource,
            icons: [new Icon('https://example.com/override.png', mimeType: 'image/png')],
        );

        $this->assertSame([
            ['src' => 'https://example.com/override.png', 'mimeType' => 'image/png'],
        ], $response->content()->toArray()['icons']);
    }

    public function testAttachesIconsToAResourceLinkBuiltFromAUriString(): void
    {
        $response = Response::resourceLink(
            'https://example.com/data.json',
            name: 'Dataset',
            icons: [new Icon('https://example.com/data.png', mimeType: 'image/png')],
        );

        $this->assertSame([
            ['src' => 'https://example.com/data.png', 'mimeType' => 'image/png'],
        ], $response->content()->toArray()['icons']);
    }

    public function testCreatesAnEmbeddedResourceFromAResourceClassString(): void
    {
        $response = Response::embeddedResource(DailyPlanResource::class);

        $this->assertInstanceOf(EmbeddedResource::class, $response->content());
        $this->assertSame([
            'type' => 'resource',
            'resource' => [
                'text' => "# Daily Plan\n\n- [ ] Task 1\n- [ ] Task 2\n- [ ] Task 3",
                'uri' => 'file://resources/daily-plan.md',
                'mimeType' => 'text/markdown',
            ],
        ], $response->content()->toArray());
    }

    public function testCreatesAnEmbeddedResourceFromAResourceInstance(): void
    {
        $response = Response::embeddedResource(new DailyPlanResource);

        $this->assertSame('file://resources/daily-plan.md', $response->content()->toArray()['resource']['uri']);
    }

    public function testEmbedsBinaryResourceContentsAsABase64Blob(): void
    {
        $resource = new class extends Resource {
            protected string $uri = 'file://images/logo.png';

            protected string $mimeType = 'image/png';

            public function handle(): Response
            {
                return Response::blob("\x89PNG\0bytes");
            }
        };

        $this->assertSame([
            'blob' => base64_encode("\x89PNG\0bytes"),
            'uri' => 'file://images/logo.png',
            'mimeType' => 'image/png',
        ], Response::embeddedResource($resource)->content()->toArray()['resource']);
    }

    public function testMergesResourceAnnotationsIntoAnEmbeddedResource(): void
    {
        $response = Response::embeddedResource(AnnotatedResource::class, annotations: ['priority' => 0.2]);

        $this->assertSame([
            'audience' => ['user'],
            'priority' => 0.2,
            'lastModified' => '2026-05-01T00:00:00Z',
        ], $response->content()->toArray()['annotations']);
    }

    public function testExpandsResourceTemplateArgumentsIntoTheEmbeddedUri(): void
    {
        $response = Response::embeddedResource(UriTemplateUserFileResource::class, ['userId' => 42, 'fileId' => 'notes.md']);

        $this->assertSame([
            'text' => '{"userId":"42","fileId":"notes.md","uri":"file://users/42/files/notes.md"}',
            'uri' => 'file://users/42/files/notes.md',
            'mimeType' => 'text/plain',
        ], $response->content()->toArray()['resource']);
    }

    public function testRequiresEveryResourceTemplateArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing a value for the [fileId] variable of URI template [file://users/{userId}/files/{fileId}].');

        Response::embeddedResource(UriTemplateUserFileResource::class, ['userId' => 42]);
    }

    public function testRejectsArgumentsForResourcesThatAreNotTemplates(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only resource templates accept arguments when embedded.');

        Response::embeddedResource(DailyPlanResource::class, ['day' => 'monday']);
    }

    public function testRequiresAResourceClassOrInstanceToEmbed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Embedded resources require a Resource class or instance, [file:///notes/standup.md] given.');

        Response::embeddedResource('file:///notes/standup.md');
    }

    public function testRequiresAResourceToReturnExactlyOneContentItemToBeEmbedded(): void
    {
        $resource = new class extends Resource {
            protected string $uri = 'file://resources/pair';

            public function handle(): array
            {
                return [Response::text('one'), Response::text('two')];
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Resource [file://resources/pair] must return exactly one content item to be embedded, but returned 2.');

        Response::embeddedResource($resource);
    }

    public function testReturnsTheErrorWhenAnEmbeddedResourceRespondsWithOne(): void
    {
        $resource = new class extends Resource {
            protected string $uri = 'file://resources/missing';

            public function handle(): Response
            {
                return Response::error('The plan is not ready yet.')->asAssistant()->withMeta('retryAfter', 30);
            }
        };

        $response = Response::embeddedResource($resource);

        $this->assertTrue($response->isError());
        $this->assertSame(Role::Assistant, $response->role());
        $this->assertSame(['type' => 'text', 'text' => 'The plan is not ready yet.', '_meta' => ['retryAfter' => 30]], $response->content()->toArray());
    }

    public function testReadsAnEmbeddedResourceWithoutTheArgumentsOfTheCallingRequest(): void
    {
        $resource = new class extends Resource {
            protected string $uri = 'file://resources/echo';

            public function handle(Request $request): string
            {
                return json_encode(['arguments' => $request->all(), 'meta' => $request->meta(), 'uri' => $request->uri()]);
            }
        };

        $parent = new Request(['name' => 'Taylor'], ['trace' => 'abc']);
        CoroutineContext::set(Request::class, $parent);

        $response = Response::embeddedResource($resource);

        $this->assertSame([
            'arguments' => [],
            'meta' => ['trace' => 'abc'],
            'uri' => 'file://resources/echo',
        ], json_decode((string) $response->content(), true));
        $this->assertSame($parent, CoroutineContext::get(Request::class));
        $this->assertSame(['name' => 'Taylor'], app(Request::class)->all());
    }

    public function testEmbedsTextContentsUnderAUri(): void
    {
        $response = Response::text('# Standup')->asResource('file:///notes/standup.md', 'text/markdown', ['audience' => ['assistant']]);

        $this->assertSame([
            'type' => 'resource',
            'resource' => [
                'uri' => 'file:///notes/standup.md',
                'mimeType' => 'text/markdown',
                'text' => '# Standup',
            ],
            'annotations' => ['audience' => ['assistant']],
        ], $response->content()->toArray());
    }

    public function testEmbedsBlobContentsUnderAUriAsBase64(): void
    {
        $response = Response::blob('raw-bytes')->asResource('file:///images/logo.png', 'image/png');

        $this->assertSame([
            'uri' => 'file:///images/logo.png',
            'mimeType' => 'image/png',
            'blob' => base64_encode('raw-bytes'),
        ], $response->content()->toArray()['resource']);
    }

    public function testKeepsEmptyContentsAndTheRoleWhenEmbeddingUnderAUri(): void
    {
        $response = Response::text('')->asAssistant()->asResource('file:///notes/empty.txt');

        $this->assertSame(Role::Assistant, $response->role());
        $this->assertSame(['uri' => 'file:///notes/empty.txt', 'text' => ''], $response->content()->toArray()['resource']);
    }

    public function testEmbeddingAnErrorPreservesItsErrorFlag(): void
    {
        $response = Response::error('Resource unavailable')->asResource('file:///notes/standup.md');

        $this->assertTrue($response->isError());
    }

    public function testKeepsContentMetaOnTheEmbeddedResourceContents(): void
    {
        $response = Response::text('# Standup')->withMeta('source', 'notes')->asResource('file:///notes/standup.md');

        $this->assertSame([
            'uri' => 'file:///notes/standup.md',
            'text' => '# Standup',
            '_meta' => ['source' => 'notes'],
        ], $response->content()->toArray()['resource']);
    }

    public function testMayOnlyEmbedTextOrBlobContentsUnderAUri(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Image content may not be embedded as a resource.');

        Response::image('png-bytes')->asResource('file:///images/logo.png');
    }

    public function testRequiresAConcreteUriWhenLinkingAResourceTemplate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Resource links require a concrete URI. Pass the resolved URI string for resource templates.');

        Response::resourceLink(UriTemplateUserFileResource::class);
    }
}

#[IconAttribute('https://example.com/attribute-resource.png', mimeType: 'image/png')]
class ResponseResourceWithIconAttribute extends Resource
{
    protected string $uri = 'file://resources/icon-attribute';

    public function handle(): string
    {
        return 'content';
    }
}
