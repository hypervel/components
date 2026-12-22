<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mcp\Unit;

use Closure;
use Hypervel\Mcp\Server;
use Hypervel\Mcp\Server\Attributes\Description;
use Hypervel\Mcp\Server\Attributes\Instructions;
use Hypervel\Mcp\Server\Attributes\MimeType;
use Hypervel\Mcp\Server\Attributes\Name;
use Hypervel\Mcp\Server\Attributes\Title;
use Hypervel\Mcp\Server\Attributes\Uri;
use Hypervel\Mcp\Server\Attributes\Version;
use Hypervel\Mcp\Server\Contracts\HasUriTemplate;
use Hypervel\Mcp\Server\Prompt;
use Hypervel\Mcp\Server\Resource;
use Hypervel\Mcp\Server\Tool;
use Hypervel\Mcp\Support\UriTemplate;
use Hypervel\Tests\Mcp\Fixtures\ArrayTransport;
use Hypervel\Tests\Mcp\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

class AttributesTest extends TestCase
{
    // REMOVED: Laravel's metadata attributes and their precedence over properties.
    #[DataProvider('unsupportedAttributes')]
    public function testUnsupportedAttributesNameTheirReplacement(Closure $read, string $replacement): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($replacement);

        $read();
    }

    /**
     * Provide metadata reads that must reject unsupported declarations.
     */
    public static function unsupportedAttributes(): iterable
    {
        yield 'inherited tool name' => [fn () => (new class extends ParentToolWithAttribute {})->name(), '$name'];
        yield 'tool title' => [fn () => (new #[Title('Title')] class extends Tool {})->title(), '$title'];
        yield 'prompt description' => [fn () => (new #[Description('Description')] class extends Prompt {})->description(), '$description'];
        yield 'resource URI' => [fn () => (new #[Uri('file://test')] class extends Resource {})->uri(), '$uri'];
        yield 'resource template' => [fn () => (new #[Uri('file://test')] class extends TemplateResource {})->uri(), 'uriTemplate()'];
        yield 'resource MIME type' => [fn () => (new #[MimeType('image/png')] class extends Resource {})->mimeType(), '$mimeType'];
        yield 'server name' => [fn () => (new #[Name('Server')] class(new ArrayTransport) extends Server {})->createContext(), '$name'];
        yield 'server version' => [fn () => (new #[Version('2.0.0')] class(new ArrayTransport) extends Server {})->createContext(), '$version'];
        yield 'server instructions' => [fn () => (new #[Instructions('Read me')] class(new ArrayTransport) extends Server {})->createContext(), '$instructions'];
    }

    public function testChildToolCanOverrideItsNameAndInheritOtherProperties(): void
    {
        $tool = new class extends ConfiguredTool {
            protected string $name = 'child-tool-name';
        };

        $this->assertSame('parent-tool-name', (new ConfiguredTool)->name());
        $this->assertSame('child-tool-name', $tool->name());
        $this->assertSame('Multi Tool', $tool->title());
        $this->assertSame('Tool description', $tool->description());
        $this->assertSame('Tool description', $tool->toArray()['description']);
    }

    public function testGeneratesTheToolNameFromTheClassName(): void
    {
        $tool = new FallbackNameTool;

        $this->assertSame('fallback-name-tool', $tool->name());
    }

    public function testResourcePropertiesDetermineTheSerializedMetadata(): void
    {
        $resource = new class extends Resource {
            protected string $name = 'my-resource';

            protected string $uri = 'file://custom/path';

            protected string $mimeType = 'application/json';
        };

        $this->assertSame('my-resource', $resource->name());
        $this->assertSame('file://custom/path', $resource->uri());
        $this->assertSame('application/json', $resource->mimeType());
        $this->assertSame('file://custom/path', $resource->toArray()['uri']);
    }

    public function testGeneratesTheResourceUriFromTheClassName(): void
    {
        $resource = new FallbackUriResource;

        $this->assertSame('file://resources/fallback-uri-resource', $resource->uri());
    }

    public function testResourceMimeTypeDefaultsToTextPlain(): void
    {
        $resource = new FallbackMimeTypeResource;

        $this->assertSame('text/plain', $resource->mimeType());
    }

    public function testPromptPropertiesDetermineTheSerializedMetadata(): void
    {
        $prompt = new class extends Prompt {
            protected string $name = 'my-prompt';

            protected string $description = 'Prompt description';
        };

        $this->assertSame('my-prompt', $prompt->name());
        $this->assertSame('Prompt description', $prompt->description());
        $this->assertSame('Prompt description', $prompt->toArray()['description']);
    }

    public function testResourceTemplateTakesPrecedenceOverTheUriProperty(): void
    {
        $this->assertSame('file://users/{userId}', (new TemplateResource)->uri());
    }

    public function testChildServerCanOverrideItsNameAndInheritOtherProperties(): void
    {
        $server = new class(new ArrayTransport) extends ConfiguredServer {
            protected string $name = 'Child Server';
        };

        $context = $server->createContext();

        $this->assertSame('Parent Server', (new ConfiguredServer(new ArrayTransport))->createContext()->implementation->name);
        $this->assertSame('Child Server', $context->implementation->name);
        $this->assertSame('2.0.0', $context->implementation->version);
        $this->assertSame('Server instructions', $context->instructions);
    }
}

#[Name('parent-tool-name')]
abstract class ParentToolWithAttribute extends Tool
{
}

class ConfiguredTool extends Tool
{
    protected string $name = 'parent-tool-name';

    protected string $title = 'Multi Tool';

    protected string $description = 'Tool description';
}

class ConfiguredServer extends Server
{
    protected string $name = 'Parent Server';

    protected string $version = '2.0.0';

    protected string $instructions = 'Server instructions';
}

class FallbackNameTool extends Tool
{
}

class FallbackUriResource extends Resource
{
}

class FallbackMimeTypeResource extends Resource
{
}

class TemplateResource extends Resource implements HasUriTemplate
{
    protected string $uri = 'file://ignored/uri';

    /**
     * Return the resource URI template.
     */
    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('file://users/{userId}');
    }
}
