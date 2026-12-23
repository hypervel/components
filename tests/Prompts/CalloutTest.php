<?php

declare(strict_types=1);

namespace Hypervel\Tests\Prompts;

use Hypervel\Prompts\Callout;
use Hypervel\Prompts\Elements\BulletedList;
use Hypervel\Prompts\Elements\Element;
use Hypervel\Prompts\Elements\ElementContract;
use Hypervel\Prompts\Elements\KeyValueList;
use Hypervel\Prompts\Elements\NumberedList;
use Hypervel\Prompts\Output\BufferedConsoleOutput;
use Hypervel\Prompts\Prompt;
use Hypervel\Prompts\Support\Utils;
use Hypervel\Prompts\Themes\Default\CalloutRenderer;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Formatter\OutputFormatterStyle;

use function array_filter;
use function array_map;
use function array_unique;
use function explode;
use function Hypervel\Prompts\callout;
use function str_repeat;

class CalloutTest extends TestCase
{
    #[DataProvider('decorationModes')]
    public function testCustomStylesAndEscapedMarkupHaveMatchingVisibleWidths(bool $decorated): void
    {
        Prompt::fake();
        $output = new BufferedConsoleOutput(decorated: $decorated);
        $output->getFormatter()->setStyle('warning', new OutputFormatterStyle('yellow'));
        Prompt::setOutput($output);

        callout('<warning>Title</warning>', [
            '<warning>Careful</warning> ' . OutputFormatter::escape('<info>Literal</info>'),
            "\e]8;;https://example.com\e\\" . OutputFormatter::escape('<fg=black;bg=black>Link') . "\e]8;;\e\\",
        ], info: '<warning>Info</warning>');

        $content = Prompt::content();
        if ($decorated) {
            $this->assertStringContainsString("\e[33mCareful", $content);
        } else {
            $this->assertStringNotContainsString("\e", $content);
        }

        $this->assertStringContainsString('<info>Literal</info>', $content);
        $this->assertStringContainsString('<fg=black;bg=black>Link', $content);
        $this->assertStringNotContainsString('<warning>', $content);
        $this->assertStringNotContainsString('Link\\', Utils::stripTerminalControls($content));
        $widths = array_map(mb_strwidth(...), array_filter(explode(PHP_EOL, Utils::stripTerminalControls($content))));
        $this->assertCount(1, array_unique($widths));
    }

    /**
     * Provide decorated and plain output modes.
     */
    public static function decorationModes(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('styledLabels')]
    public function testTruncatesStyledLabelsWithoutCuttingTags(string $label, string $expected): void
    {
        Prompt::fake();
        Prompt::terminal()->shouldReceive('cols')->andReturn(30); // @phpstan-ignore-line

        callout("\e[2J\e]52;c;c2VjcmV0\x07<info>" . $label . '</info>', 'Body');

        $content = Prompt::content();
        $this->assertStringContainsString($expected, Utils::stripTerminalControls($content));
        $this->assertStringNotContainsString("\e[2J", $content);
        $this->assertStringNotContainsString("\e]52;", $content);
        $this->assertStringNotContainsString('<info', $content);
        $this->assertStringContainsString('Body', $content);
    }

    /**
     * Provide labels that fit and labels requiring truncation.
     */
    public static function styledLabels(): array
    {
        return [
            ['Hello', 'Hello'],
            [str_repeat('A', 40), str_repeat('A', 23) . '…'],
        ];
    }

    public function testRendersACalloutWithALabelAndStringContent(): void
    {
        Prompt::fake();

        callout('My Title', 'Hello, World!');

        Prompt::assertOutputContains('My Title');
        Prompt::assertOutputContains('Hello, World!');
    }

    public function testRendersAWarningCallout(): void
    {
        Prompt::fake();

        callout('Deprecation Notice', 'This will be removed.', 'warning');

        Prompt::assertOutputContains('⚠ Deprecation Notice');
        Prompt::assertOutputContains('This will be removed.');
    }

    public function testRendersAnErrorCallout(): void
    {
        Prompt::fake();

        callout('Connection Failed', 'Could not connect.', 'error');

        Prompt::assertOutputContains('⚠ Connection Failed');
        Prompt::assertOutputContains('Could not connect.');
    }

    public function testRendersACalloutWithInfoFooter(): void
    {
        Prompt::fake();

        callout('Deploy', 'Deployed successfully.', info: 'deploy-id: abc123');

        Prompt::assertOutputContains('Deploy');
        Prompt::assertOutputContains('Deployed successfully.');
        Prompt::assertOutputContains('deploy-id: abc123');

        callout('Queue', 'Pending jobs', info: '0');
        Prompt::assertStrippedOutputContains(' 0 ┘');
    }

    public function testRendersACalloutWithABulletedList(): void
    {
        Prompt::fake();

        callout('Summary', [
            'Changes made:',
            Element::bulletedList([
                'First item',
                'Second item',
            ]),
        ]);

        Prompt::assertOutputContains('Summary');
        Prompt::assertOutputContains('Changes made:');
        Prompt::assertStrippedOutputContains('· First item');
        Prompt::assertStrippedOutputContains('· Second item');
    }

    public function testRendersACalloutWithANumberedList(): void
    {
        Prompt::fake();

        callout('Steps', [
            'Follow these steps:',
            Element::numberedList([
                'Step one',
                'Step two',
                'Step three',
            ]),
        ]);

        Prompt::assertOutputContains('Steps');
        Prompt::assertStrippedOutputContains('1. Step one');
        Prompt::assertStrippedOutputContains('2. Step two');
        Prompt::assertStrippedOutputContains('3. Step three');
    }

    public function testRendersACalloutWithAKeyValueList(): void
    {
        Prompt::fake();

        callout('Details', [
            'Connection info:',
            Element::keyValueList([
                'Host' => '127.0.0.1',
                'Port' => '3306',
            ]),
        ]);

        Prompt::assertOutputContains('Details');
        Prompt::assertStrippedOutputContains('Host  127.0.0.1');
        Prompt::assertStrippedOutputContains('Port  3306');
    }

    public function testRendersACalloutWithAHeading(): void
    {
        Prompt::fake();

        callout('Report', [
            'Summary of changes.',
            Element::heading('What Changed'),
            Element::bulletedList(['Item one']),
        ]);

        Prompt::assertOutputContains('Report');
        Prompt::assertOutputContains('What Changed');
        Prompt::assertOutputContains('Item one');
    }

    public function testRendersACalloutWithMixedContent(): void
    {
        Prompt::fake();

        callout('Deployment', [
            'Deployed to production.',
            Element::heading('Changes'),
            Element::bulletedList(['Migration ran', 'Cache cleared']),
            Element::heading('Next Steps'),
            Element::numberedList(['Check health endpoint', 'Monitor errors']),
        ], info: 'deploy-id: xyz');

        Prompt::assertOutputContains('Deployment');
        Prompt::assertOutputContains('Deployed to production.');
        Prompt::assertOutputContains('Changes');
        Prompt::assertOutputContains('Migration ran');
        Prompt::assertOutputContains('Next Steps');
        Prompt::assertOutputContains('Check health endpoint');
        Prompt::assertOutputContains('deploy-id: xyz');
    }

    public function testRendersACalloutWithASpacedBulletedList(): void
    {
        Prompt::fake();

        callout('Summary', [
            Element::bulletedList([
                'First item',
                'Second item',
                'Third item',
            ], spaced: true),
        ]);

        $content = Prompt::strippedContent();

        $this->assertStringContainsString('· First item', $content);
        $this->assertStringContainsString('· Second item', $content);
        $this->assertStringContainsString('· Third item', $content);
        $this->assertMatchesRegularExpression('/· First item.*\n(.*)\n.*· Second item/s', $content);
    }

    public function testRendersACalloutWithASpacedNumberedList(): void
    {
        Prompt::fake();

        callout('Steps', [
            Element::numberedList([
                'Step one',
                'Step two',
                'Step three',
            ], spaced: true),
        ]);

        $content = Prompt::strippedContent();

        $this->assertStringContainsString('1. Step one', $content);
        $this->assertStringContainsString('2. Step two', $content);
        $this->assertStringContainsString('3. Step three', $content);
        $this->assertMatchesRegularExpression('/1\. Step one.*\n(.*)\n.*2\. Step two/s', $content);
    }

    public function testRendersACalloutWithALinkElement(): void
    {
        Prompt::fake();

        callout('Info', [
            'Visit the dashboard:',
            Element::link('https://example.com', 'Dashboard'),
        ]);

        Prompt::assertOutputContains('Info');
        Prompt::assertOutputContains('Dashboard');
        Prompt::assertOutputContains("\e]8;;https://example.com\e\\");
    }

    public function testRendersACalloutWithAnInlineLink(): void
    {
        Prompt::fake();

        callout('Info', [
            'Go here: ' . Element::link('https://example.com', 'My Link'),
        ]);

        Prompt::assertOutputContains('Go here:');
        Prompt::assertOutputContains('My Link');
        Prompt::assertOutputContains("\e]8;;https://example.com\e\\");
    }

    public function testRendersAnEmptyKeyValueList(): void
    {
        Prompt::fake();

        callout('Details', [Element::keyValueList([])]);

        Prompt::assertOutputContains('Details');
    }

    public function testRejectsUnsupportedContentElements(): void
    {
        Prompt::fake();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Unsupported callout content part: ' . ElementContract::class . '@anonymous');

        callout('Details', [new class implements ElementContract {
        }]);
    }

    public function testInlineLinksAreHighlightedWithoutResettingTheSurroundingStyle(): void
    {
        Prompt::fake();

        callout('Info', [
            Element::heading('See ' . Element::link('https://example.com', 'docs') . ' first'),
        ]);

        Prompt::assertOutputContains("\e[4m\e[36mdocs");
        Prompt::assertOutputContains("\e[1m first");
    }

    public function testSparseBulletedListsUseDisplayOrderForSpacing(): void
    {
        $renderer = new CalloutTestRenderer(new Callout('Summary', ''));

        $lines = array_map(Utils::stripEscapeSequences(...), $renderer->renderBulletedListForTest(
            new BulletedList([2 => 'First item', 8 => 'Second item'], spaced: true),
        ));

        $this->assertSame(['· First item', PHP_EOL . '· Second item'], $lines);
    }

    public function testSparseNumberedListsUseConsecutiveDisplayNumbers(): void
    {
        $renderer = new CalloutTestRenderer(new Callout('Steps', ''));

        $lines = array_map(Utils::stripEscapeSequences(...), $renderer->renderNumberedListForTest(
            new NumberedList([2 => 'First step', 8 => 'Second step'], spaced: true),
        ));

        $this->assertSame(['1. First step', PHP_EOL . '2. Second step'], $lines);
    }

    public function testNumericKeyValueKeysAreRenderedAsText(): void
    {
        $renderer = new CalloutTestRenderer(new Callout('Details', ''));

        $lines = array_map(Utils::stripEscapeSequences(...), $renderer->renderKeyValueListForTest(
            new KeyValueList(['123' => 'Value']),
        ));

        $this->assertSame(['123  Value'], $lines);
    }

    public function testNarrowCalloutsWrapEveryContentTypeBeforeDrawingTheBox(): void
    {
        Prompt::fake();
        Prompt::terminal()->shouldReceive('cols')->andReturn(20); // @phpstan-ignore-line

        callout('Narrow', [
            'plain content wraps here',
            Element::bulletedList(['bullet content wraps here']),
            Element::numberedList(['number content wraps here']),
            Element::keyValueList(['K' => 'value content wraps here']),
        ]);

        $content = Prompt::strippedContent();

        $this->assertStringContainsString('plain content', $content);
        $this->assertStringContainsString('· bullet', $content);
        $this->assertStringContainsString('1. number', $content);
        $this->assertStringContainsString('K  value', $content);

        foreach (explode(PHP_EOL, $content) as $line) {
            $this->assertLessThanOrEqual(20, \mb_strwidth($line), "Callout line exceeded the terminal width: [{$line}]");
        }
    }

    public function testCanFallBack(): void
    {
        Prompt::fallbackWhen(true);
        $invoked = false;

        Callout::fallbackUsing(function (Callout $callout) use (&$invoked): bool {
            $invoked = true;
            $this->assertSame('Test', $callout->label);
            $this->assertSame('Content', $callout->content);

            return true;
        });

        (new Callout('Test', 'Content'))->display();

        $this->assertTrue($invoked);
    }
}

class CalloutTestRenderer extends CalloutRenderer
{
    /**
     * Render a bulleted list for testing.
     *
     * @return array<int, string>
     */
    public function renderBulletedListForTest(BulletedList $part): array
    {
        return $this->renderBulletedList($part);
    }

    /**
     * Render a numbered list for testing.
     *
     * @return array<int, string>
     */
    public function renderNumberedListForTest(NumberedList $part): array
    {
        return $this->renderNumberedList($part);
    }

    /**
     * Render a key-value list for testing.
     *
     * @return array<int, string>
     */
    public function renderKeyValueListForTest(KeyValueList $part): array
    {
        return $this->renderKeyValueList($part);
    }
}
