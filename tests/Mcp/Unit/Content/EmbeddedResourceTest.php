<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mcp\Unit\Content;

use Hypervel\Mcp\Server\Content\EmbeddedResource;
use Hypervel\Mcp\Server\Prompt;
use Hypervel\Mcp\Server\Resource;
use Hypervel\Mcp\Server\Tool;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class EmbeddedResourceTest extends TestCase
{
    public function testMayBeUsedInToolsAndPrompts(): void
    {
        $embedded = new EmbeddedResource([
            'uri' => 'file:///notes/standup.md',
            'mimeType' => 'text/markdown',
            'text' => '# Standup',
        ]);

        $expected = [
            'type' => 'resource',
            'resource' => [
                'uri' => 'file:///notes/standup.md',
                'mimeType' => 'text/markdown',
                'text' => '# Standup',
            ],
        ];

        $this->assertSame($expected, $embedded->toTool(new class extends Tool {}));
        $this->assertSame($expected, $embedded->toPrompt(new class extends Prompt {}));
    }

    public function testMayNotBeUsedInResources(): void
    {
        $embedded = new EmbeddedResource(['uri' => 'file:///notes/standup.md', 'text' => '# Standup']);

        $resource = new class extends Resource {
            protected string $uri = 'file://store/items.json';
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('EmbeddedResource content may not be used in resources.');

        $embedded->toResource($resource);
    }

    public function testIncludesAnnotationsAndMetaWhenProvided(): void
    {
        $embedded = new EmbeddedResource(
            ['uri' => 'file:///notes/standup.md', 'text' => '# Standup'],
            ['audience' => ['assistant'], 'priority' => 0.5],
        );
        $embedded->setMeta(['source' => 'notes']);

        $this->assertSame([
            'type' => 'resource',
            'resource' => [
                'uri' => 'file:///notes/standup.md',
                'text' => '# Standup',
            ],
            'annotations' => ['audience' => ['assistant'], 'priority' => 0.5],
            '_meta' => ['source' => 'notes'],
        ], $embedded->toArray());
    }

    public function testOmitsAnnotationsAndMetaWhenNotProvided(): void
    {
        $array = (new EmbeddedResource(['uri' => 'file:///notes/standup.md', 'text' => '# Standup']))->toArray();

        $this->assertArrayNotHasKey('annotations', $array);
        $this->assertArrayNotHasKey('_meta', $array);
    }

    public function testCastsToItsTextOrItsUriForBlobContents(): void
    {
        $this->assertSame('# Standup', (string) new EmbeddedResource(['uri' => 'file:///notes/standup.md', 'text' => '# Standup']));
        $this->assertSame('file:///images/logo.png', (string) new EmbeddedResource(['uri' => 'file:///images/logo.png', 'blob' => 'YmluYXJ5']));
    }

    public function testRequiresAUri(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Embedded resource contents require a [uri].');

        new EmbeddedResource(['text' => '# Standup']);
    }

    /**
     * @param array<string, string> $contents
     */
    #[DataProvider('invalidContentsProvider')]
    public function testRequiresEitherTextOrBlobContents(array $contents): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Embedded resource contents require either [text] or [blob], but not both.');

        new EmbeddedResource(['uri' => 'file:///notes/standup.md', ...$contents]);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function invalidContentsProvider(): array
    {
        return [
            'neither' => [[]],
            'both' => [['text' => '# Standup', 'blob' => 'YmluYXJ5']],
        ];
    }
}
