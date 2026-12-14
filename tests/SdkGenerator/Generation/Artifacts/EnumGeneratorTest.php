<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation\Artifacts;

use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Definition\Naming;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\Artifacts\EnumGenerator;
use Hypervel\SdkGenerator\Generation\NameResolver;
use Hypervel\SdkGenerator\OpenApi\Model\EnumShape;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\SdkGenerator\Rendering\Description;
use Hypervel\SdkGenerator\Rendering\PhpRenderer;
use Hypervel\Tests\SdkGenerator\TestCase;
use PhpParser\ParserFactory;
use ValueError;

use function array_keys;
use function str_repeat;

class EnumGeneratorTest extends TestCase
{
    public function testGeneratedStringEnumKeepsExactWireValuesAndSanitizedDocumentation(): void
    {
        $class = __NAMESPACE__ . '\GeneratedStringEnum';
        $source = $this->source(['in-progress', '200', '', 'class', 'a/b', 'default', 'null']);
        $shape = new EnumShape(EnumMode::Open, 'string', ['string'], $source->node->get('enum')->value);
        $artifact = $this->generator()->generate($class, 'Enums/GeneratedStringEnum.php', $shape, $source, " <b>States</b>\n &amp; values */.", deprecated: true);
        $code = (new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion()))->render($artifact);
        $file = $this->tempDir . '/Enum.php';
        $this->files->put($file, $code);
        require $file;

        $this->assertSame('in-progress', $class::InProgress->value);
        $this->assertSame('200', $class::Value200->value);
        $this->assertSame('', $class::Value->value);
        $this->assertSame('class', $class::ClassValue->value);
        $this->assertSame('a/b', $class::AB->value);
        $this->assertSame('default', $class::Default->value);
        $this->assertSame('null', $class::Null->value);
        $this->assertSame($class::InProgress, $class::from('in-progress'));
        $this->assertNull($class::tryFrom('future'));
        $this->assertStringContainsString(' * States', $code);
        $this->assertStringContainsString(' *  & values * /.', $code);
        $this->assertStringContainsString('@deprecated', $code);
        $this->assertSame($source->address->key(), $artifact->schemaId());

        $this->expectException(ValueError::class);
        $class::from('future');
    }

    public function testGeneratedIntegerEnumCastsSafeIntegralValuesWithoutChangingTheirMeaning(): void
    {
        $class = __NAMESPACE__ . '\GeneratedIntegerEnum';
        $source = $this->source([-1, 0, 1.0, PHP_INT_MAX]);
        $shape = new EnumShape(EnumMode::Native, 'int', ['integer'], $source->node->get('enum')->value);
        $artifact = $this->generator()->generate($class, 'Enums/GeneratedIntegerEnum.php', $shape, $source);
        $file = $this->tempDir . '/Enum.php';
        $this->files->put($file, (new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion()))->render($artifact));
        require $file;

        $this->assertSame(-1, $class::Negative1->value);
        $this->assertSame(0, $class::Value0->value);
        $this->assertSame(1, $class::Value1->value);
        $this->assertSame(PHP_INT_MAX, $class::from(PHP_INT_MAX)->value);
    }

    public function testCaseCollisionReportsBothValuesAndCanBeResolvedThroughNaming(): void
    {
        $source = $this->source(['in-progress', 'in_progress']);
        $shape = new EnumShape(EnumMode::Native, 'string', ['string'], $source->node->get('enum')->value);

        try {
            $this->generator()->generate('Example\Status', 'Enums/Status.php', $shape, $source);
            $this->fail('Colliding enum cases were accepted.');
        } catch (GenerationException $exception) {
            $this->assertStringContainsString('/enum/0', $exception->getMessage());
            $this->assertStringContainsString('/enum/1', $exception->getMessage());
        }

        $naming = (new Naming)->resolveUsing(static fn (string $name, NameKind $kind, SourceNode $source): ?string => $kind === NameKind::EnumCase && $source->value === 'in_progress' ? 'LegacyInProgress' : null);
        $artifact = $this->generator($naming)->generate('Example\Status', 'Enums/Status.php', $shape, $source);

        $this->assertSame(['InProgress', 'LegacyInProgress'], array_keys($artifact->type()->getCases()));
    }

    public function testScalarAndNullOnlyShapesGenerateNoEnumArtifact(): void
    {
        $source = $this->source([true]);

        $this->assertNull($this->generator()->generate('Example\Value', 'Enums/Value.php', new EnumShape(EnumMode::Scalar, null, ['boolean'], $source->node->get('enum')->value), $source));
        $this->assertNull($this->generator()->generate('Example\Value', 'Enums/Value.php', new EnumShape(EnumMode::Native, null, ['null'], []), $source));
    }

    public function testProviderDescriptionsAreBoundedWithoutSplittingUtf8(): void
    {
        $this->assertNull(Description::normalize(" <br>\n "));
        $this->assertNull(Description::normalize(null));
        $this->assertSame("First\n paragraph.\n\nSecond\tparagraph.", Description::normalize(" <b>First</b>\n paragraph.\r\n \r\n\r\nSecond\tparagraph. "));
        $this->assertSame("First\n\n    Second", Description::normalize("<p>First</p>\n\n<p>    Second</p>"));
        $this->assertSame("First\nSecond\n\nThird & fourth.\n    example: true", Description::normalize("<p>First<br />Second</p>Third &amp; fourth.\r    example: true "));
        $this->assertSame('Use <host>:<port>.', Description::normalize('Use &lt;host&gt;:&lt;port&gt;.'));
        $this->assertSame('Plan `<type>-<number of cores>-<memory size>`.', Description::normalize('Plan `<type>-<number of cores>-<memory size>`.'));
        $this->assertSame('Use <host>:<port> with `<br>` or ``<p>`value`</p>``.', Description::normalize('Use <host>:<port> with `<br>` or ``<p>`value`</p>``.'));
        $this->assertSame("Example:\n```html\n<div><p>value</p></div>\n```", Description::normalize("<strong>Example:</strong>\n```html\n<div><p>value</p></div>\n```"));
        $description = Description::normalize(str_repeat("\u{00e9}", Description::MAX_LENGTH + 10));

        $this->assertSame(str_repeat("\u{00e9}", Description::MAX_LENGTH) . '...', $description);
    }

    public function testDescriptionsEscapeQuotesAfterTruncationWithoutChangingTheirText(): void
    {
        $this->assertSame('JSON: `{&quot;name&quot;: &quot;web&quot;}`.', Description::normalize('JSON: `{"name": "web"}`.'));
        $this->assertSame('Scale&quot;.', Description::normalize('Scale&quot;.'));
        $prefix = str_repeat('a', Description::MAX_LENGTH - 1);

        $this->assertSame($prefix . '&quot;...', Description::normalize($prefix . '"value"'));
    }

    public function testHtmlListsTablesAndNotesKeepWordBoundaries(): void
    {
        $description = Description::normalize('Choices:<ul><li>First</li><li>Second</li></ul>'
            . '<blockquote>Note: <var>value</var> is <q>quoted</q>.</blockquote>'
            . '<table><tr><th>Unit</th><th>Count</th></tr><tr><td>DAY</td><td>365</td></tr></table>'
            . 'Range: 2<sup>(128 - prefix)</sup>.');

        $this->assertSame("Choices:\n\nFirst\n\nSecond\n\nNote: value is quoted.\n\n Unit  Count \n\n DAY  365 \n\nRange: 2<sup>(128 - prefix)</sup>.", $description);
    }

    /**
     * Use the same case naming policy as the rest of generation.
     */
    private function generator(?Naming $naming = null): EnumGenerator
    {
        return new EnumGenerator(new NameResolver(($naming ?? new Naming)->freeze('/sdk.php', [])));
    }

    /**
     * Keep wire literals and their exact diagnostic locations.
     */
    private function source(array $values): SourceTarget
    {
        $location = new SourcePointer('/sdk.php', 'default', '/api.json', '/components/schemas/Value');

        return new SourceTarget(SourceNode::from(['enum' => $values], $location), new SourceAddress('/api.json', $location->pointer));
    }
}
