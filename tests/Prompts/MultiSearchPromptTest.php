<?php

declare(strict_types=1);

namespace Hypervel\Tests\Prompts;

use Hypervel\Prompts\Key;
use Hypervel\Prompts\MultiSearchPrompt;
use Hypervel\Prompts\Prompt;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

use function array_filter;
use function array_map;
use function array_values;
use function Hypervel\Prompts\multisearch;
use function in_array;
use function str_contains;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;

class MultiSearchPromptTest extends TestCase
{
    public function testSupportsDefaultResults(): void
    {
        $promptFake = function () {
            Prompt::fake([
                Key::UP, // Highlight "Violet"
                Key::SPACE, // Select "Violet"
                'G', // Search for "Green"
                'r', // Search for "Green"
                Key::DOWN, // Highlight "Green"
                Key::SPACE, // Select "Green"
                Key::BACKSPACE, // Clear search
                Key::BACKSPACE, // Clear search
                Key::ENTER, // Confirm selection
            ]);
        };

        $promptFake();

        $result = multisearch(
            label: 'What are your favorite colors?',
            placeholder: 'Search...',
            options: function ($value) {
                $options = [
                    'red' => 'Red',
                    'orange' => 'Orange',
                    'yellow' => 'Yellow',
                    'green' => 'Green',
                    'blue' => 'Blue',
                    'indigo' => 'Indigo',
                    'violet' => 'Violet',
                ];

                if (strlen($value) === 0) {
                    return $options;
                }

                return array_filter($options, fn ($label) => str_contains(strtolower($label), strtolower($value)));
            },
        );

        $assertPrompt = function (): void {
            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Search...                                                    │
         ├──────────────────────────────────────────────────────────────┤
         │   ◻ Red                                                    ┃ │
         │   ◻ Orange                                                 │ │
         │   ◻ Yellow                                                 │ │
         │   ◻ Green                                                  │ │
         │   ◻ Blue                                                   │ │
         └────────────────────────────────────────────────── 0 selected ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Search...                                                    │
         ├──────────────────────────────────────────────────────────────┤
         │   ◻ Yellow                                                 │ │
         │   ◻ Green                                                  │ │
         │   ◻ Blue                                                   │ │
         │   ◻ Indigo                                                 │ │
         │ › ◻ Violet                                                 ┃ │
         └────────────────────────────────────────────────── 0 selected ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Search...                                                    │
         ├──────────────────────────────────────────────────────────────┤
         │   ◻ Yellow                                                 │ │
         │   ◻ Green                                                  │ │
         │   ◻ Blue                                                   │ │
         │   ◻ Indigo                                                 │ │
         │ › ◼ Violet                                                 ┃ │
         └────────────────────────────────────────────────── 1 selected ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Gr                                                           │
         ├──────────────────────────────────────────────────────────────┤
         │   ◻ Green                                                    │
         └─────────────────────────────────────── 1 selected (1 hidden) ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Gr                                                           │
         ├──────────────────────────────────────────────────────────────┤
         │ › ◻ Green                                                    │
         └─────────────────────────────────────── 1 selected (1 hidden) ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Gr                                                           │
         ├──────────────────────────────────────────────────────────────┤
         │ › ◼ Green                                                    │
         └─────────────────────────────────────── 2 selected (1 hidden) ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Search...                                                    │
         ├──────────────────────────────────────────────────────────────┤
         │   ◻ Red                                                    ┃ │
         │   ◻ Orange                                                 │ │
         │   ◻ Yellow                                                 │ │
         │   ◼ Green                                                  │ │
         │   ◻ Blue                                                   │ │
         └────────────────────────────────────────────────── 2 selected ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Violet                                                       │
         │ Green                                                        │
         └──────────────────────────────────────────────────────────────┘
        OUTPUT);
        };

        $assertPrompt();

        $this->assertSame(['violet', 'green'], $result);

        $promptFake();

        $result = multisearch(
            label: 'What are your favorite colors?',
            placeholder: 'Search...',
            options: function ($value) {
                $options = ['Red', 'Orange', 'Yellow', 'Green', 'Blue', 'Indigo', 'Violet'];

                if (strlen($value) === 0) {
                    return $options;
                }

                return array_values(array_filter($options, fn ($label) => str_contains(strtolower($label), strtolower($value))));
            },
        );

        $assertPrompt();

        $this->assertSame(['Violet', 'Green'], $result);
    }

    public function testSupportsNoDefaultResults(): void
    {
        $promptFake = function () {
            Prompt::fake([
                'V', // Search for "Violet"
                Key::UP, // Highlight "Violet"
                Key::SPACE, // Select "Violet"
                Key::BACKSPACE, // Clear search
                'G', // Search for "Green"
                'r', // Search for "Green"
                Key::DOWN, // Highlight "Green"
                Key::SPACE, // Select "Green"
                Key::BACKSPACE, // Clear search
                Key::BACKSPACE, // Clear search
                Key::ENTER, // Confirm selection
            ]);
        };

        $promptFake();

        $result = multisearch(
            label: 'What are your favorite colors?',
            placeholder: 'Search...',
            options: fn ($value) => strlen($value) > 0 ? array_filter([
                'red' => 'Red',
                'orange' => 'Orange',
                'yellow' => 'Yellow',
                'green' => 'Green',
                'blue' => 'Blue',
                'indigo' => 'Indigo',
                'violet' => 'Violet',
            ], fn ($label) => str_contains(strtolower($label), strtolower($value))) : [],
        );

        $assertPrompt = function () {
            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Search...                                                    │
         └────────────────────────────────────────────────── 0 selected ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ V                                                            │
         ├──────────────────────────────────────────────────────────────┤
         │   ◻ Violet                                                   │
         └────────────────────────────────────────────────── 0 selected ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ V                                                            │
         ├──────────────────────────────────────────────────────────────┤
         │ › ◻ Violet                                                   │
         └────────────────────────────────────────────────── 0 selected ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ V                                                            │
         ├──────────────────────────────────────────────────────────────┤
         │ › ◼ Violet                                                   │
         └────────────────────────────────────────────────── 1 selected ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Search...                                                    │
         ├──────────────────────────────────────────────────────────────┤
         │   ◼ Violet                                                   │
         └────────────────────────────────────────────────── 1 selected ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Gr                                                           │
         ├──────────────────────────────────────────────────────────────┤
         │   ◻ Green                                                    │
         └─────────────────────────────────────── 1 selected (1 hidden) ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Gr                                                           │
         ├──────────────────────────────────────────────────────────────┤
         │ › ◻ Green                                                    │
         └─────────────────────────────────────── 1 selected (1 hidden) ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Gr                                                           │
         ├──────────────────────────────────────────────────────────────┤
         │ › ◼ Green                                                    │
         └─────────────────────────────────────── 2 selected (1 hidden) ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Search...                                                    │
         ├──────────────────────────────────────────────────────────────┤
         │   ◼ Violet                                                   │
         │   ◼ Green                                                    │
         └────────────────────────────────────────────────── 2 selected ┘
        OUTPUT);

            Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         ┌ What are your favorite colors? ──────────────────────────────┐
         │ Violet                                                       │
         │ Green                                                        │
         └──────────────────────────────────────────────────────────────┘
        OUTPUT);
        };

        $assertPrompt();

        $this->assertSame(['violet', 'green'], $result);

        $promptFake();

        $result = multisearch(
            label: 'What are your favorite colors?',
            placeholder: 'Search...',
            options: fn ($value) => strlen($value) > 0 ? array_values(array_filter(['Red', 'Orange', 'Yellow', 'Green', 'Blue', 'Indigo', 'Violet'], fn ($label) => str_contains(strtolower($label), strtolower($value)))) : [],
        );

        $assertPrompt();

        $this->assertSame(['Violet', 'Green'], $result);
    }

    public function testShowsLongListOptionsAsSelected(): void
    {
        Prompt::fake([
            Key::DOWN, // Highlight the long option
            Key::SPACE, // Select the long option
            Key::ENTER, // Confirm selection
        ]);

        $result = multisearch(
            label: 'Which files do you want to publish?',
            options: fn () => [
                'resources/views/vendor/notifications/email-with-a-long-template-name.blade.php',
                'resources/views/vendor/mail/html/message.blade.php',
            ],
        );

        Prompt::assertStrippedOutputContains(<<<'OUTPUT'
         │ › ◼ resources/views/vendor/notifications/email-with-a-long-template-nam…   │
         │   ◻ resources/views/vendor/mail/html/message.blade.php                     │
         └──────────────────────────────────────────────────────────────── 1 selected ┘
        OUTPUT);

        $this->assertSame(['resources/views/vendor/notifications/email-with-a-long-template-name.blade.php'], $result);
    }

    public function testTransformsValues(): void
    {
        Prompt::fake([Key::DOWN, Key::CTRL_A, Key::ENTER]);

        $result = multisearch(
            label: 'What are your favorite colors?',
            options: fn () => [
                'red' => 'Red',
                'green' => 'Green',
                'blue' => 'Blue',
            ],
            transform: fn ($value) => array_map('strtoupper', $value),
        );

        $this->assertSame(['RED', 'GREEN', 'BLUE'], $result);
    }

    public function testZeroInfoIsDisplayedAlongsideTheSelectionCount(): void
    {
        Prompt::fake([Key::DOWN, Key::SPACE, Key::ENTER]);

        multisearch('Jobs', fn (): array => ['Pending', 'Completed'], info: '0');

        Prompt::assertStrippedOutputContains('0 · 1 selected');
    }

    public function testRendersInfoForTheHighlightedOptionWithTheSelectionCount(): void
    {
        Prompt::fake([Key::DOWN, Key::SPACE, Key::DOWN, Key::ENTER]);

        multisearch(
            label: 'What are your favorite colors?',
            options: fn (): array => ['red' => 'Red', 'green' => 'Green'],
            info: fn (int|string|null $value): string => $value === null ? '' : "Key: {$value}",
        );

        Prompt::assertStrippedOutputContains('Key: red · 1 selected');
        Prompt::assertStrippedOutputContains('Key: green · 1 selected');
    }

    public function testValidates(): void
    {
        Prompt::fake(['a', Key::DOWN, Key::SPACE, Key::ENTER, Key::DOWN, Key::SPACE, Key::ENTER]);

        $result = multisearch(
            label: 'What are your favorite colors?',
            options: fn () => [
                'red' => 'Red',
                'green' => 'Green',
                'blue' => 'Blue',
            ],
            validate: fn ($value) => ! in_array('green', $value) ? 'Please choose green.' : null
        );

        $this->assertSame(['red', 'green'], $result);

        Prompt::assertOutputContains('Please choose green.');
    }

    public function testCancelledZeroIsRenderedInsteadOfThePlaceholder(): void
    {
        Prompt::fake(['0', Key::CTRL_C]);

        multisearch('Value', fn (): array => [], placeholder: 'placeholder');

        $output = Prompt::strippedContent();
        $cancelFrame = substr($output, strrpos($output, ' ┌'));

        $this->assertStringContainsString('│ 0 ', $cancelFrame);
        $this->assertStringNotContainsString('placeholder', $cancelFrame);
    }

    public function testSupportsEmacsNavigationKeys(): void
    {
        Prompt::fake([Key::CTRL_N, Key::CTRL_N, Key::CTRL_P, Key::SPACE, Key::ENTER]);

        $result = multisearch(
            'Colors',
            fn (): array => [
                'red' => 'Red',
                'green' => 'Green',
                'blue' => 'Blue',
            ],
        );

        $this->assertSame(['red'], $result);
    }

    public function testNavigationPopulatesMatchesWhenACustomRendererDoesNotReadThem(): void
    {
        Prompt::fake([Key::DOWN, Key::SPACE, Key::ENTER]);
        Prompt::addTheme('without-multisearch-matches', [MultiSearchPrompt::class => MultiSearchPromptRendererWithoutMatches::class]);
        Prompt::theme('without-multisearch-matches');
        $calls = 0;

        $result = multisearch('Colors', function () use (&$calls): array {
            ++$calls;

            return ['red' => 'Red', 'blue' => 'Blue'];
        });

        $this->assertSame(['red'], $result);
        $this->assertSame(1, $calls);
    }

    public function testSupportsTheHomeAndEndKeysWhileNavigatingOptions(): void
    {
        Prompt::fake([Key::DOWN, Key::END[0], Key::SPACE, Key::HOME[0], Key::SPACE, Key::ENTER]);

        $result = multisearch(
            label: 'What are your favorite colors?',
            options: fn () => [
                'red' => 'Red',
                'green' => 'Green',
                'blue' => 'Blue',
            ]
        );

        $this->assertSame(['blue', 'red'], $result);
    }

    public function testCanFallback(): void
    {
        Prompt::fallbackWhen(true);

        MultiSearchPrompt::fallbackUsing(function (MultiSearchPrompt $prompt) {
            $this->assertSame('What are your favorite colors?', $prompt->label);

            return ['result'];
        });

        $result = multisearch(
            label: 'What are your favorite colors?',
            options: fn () => [
                'red' => 'Red',
                'green' => 'Green',
                'blue' => 'Blue',
            ],
        );

        $this->assertSame(['result'], $result);
    }

    public function testSupportsCustomValidation(): void
    {
        Prompt::fake(['a', Key::DOWN, Key::SPACE, Key::ENTER, Key::DOWN, Key::SPACE, Key::ENTER]);

        Prompt::validateUsing(function (Prompt $prompt) {
            $this->assertSame('What are your favorite colors?', $prompt->label);
            $this->assertSame('in:green', $prompt->validate);

            return $prompt->validate === 'in:green' && ! in_array('green', $prompt->value()) ? 'And green?' : null;
        });

        $result = multisearch(
            label: 'What are your favorite colors?',
            options: fn () => [
                'red' => 'Red',
                'green' => 'Green',
                'blue' => 'Blue',
            ],
            validate: 'in:green',
        );

        $this->assertSame(['red', 'green'], $result);

        Prompt::assertOutputContains('And green?');

        Prompt::validateUsing(fn () => null);
    }

    public function testSupportsSelectingAllOptions(): void
    {
        Prompt::fake([Key::DOWN, Key::CTRL_A, Key::ENTER]);

        $result = multisearch(
            label: 'What are your favorite colors?',
            options: fn () => [
                'red' => 'Red',
                'green' => 'Green',
                'blue' => 'Blue',
            ],
        );

        $this->assertSame(['red', 'green', 'blue'], $result);

        Prompt::fake([Key::DOWN, Key::CTRL_A, Key::CTRL_A, Key::ENTER]);

        $result = multisearch(
            label: 'What are your favorite colors?',
            options: fn () => [
                'red' => 'Red',
                'green' => 'Green',
                'blue' => 'Blue',
            ],
        );

        $this->assertSame([], $result);
    }

    #[TestWith([[5 => 'North', 42 => 'South'], [5, 42]])]
    #[TestWith([['0012', '12'], ['0012', '12']])]
    public function testSelectingAllOptionsKeepsNumericValues(array $options, array $expected): void
    {
        Prompt::fake([Key::DOWN, Key::CTRL_A, Key::ENTER]);
        $this->assertSame($expected, multisearch('Stores', fn (): array => $options));

        Prompt::fake([Key::DOWN, Key::CTRL_A, Key::CTRL_A, Key::ENTER]);
        $this->assertSame([], multisearch('Stores', fn (): array => $options));
    }

    public function testSelectedOptionsCanShareALabel(): void
    {
        $options = fn (string $value): array => $value === '' ? [3 => 'Smith'] : [7 => 'Smith'];

        // Select 7 from the search, then toggle everything the initial list shows.
        Prompt::fake(['x', Key::DOWN, Key::SPACE, Key::UP, Key::BACKSPACE, Key::DOWN, Key::DOWN, Key::SPACE, Key::ENTER]);

        $this->assertSame([7, 3], multisearch('People', $options));
        Prompt::assertStrippedOutputContains('2 selected');
    }

    public function testMarksOnlyTheSelectedNumericTextOption(): void
    {
        Prompt::fake([Key::DOWN, Key::SPACE, Key::ENTER]);

        $this->assertSame(['0012'], multisearch('Stores', fn (): array => ['0012' => 'North', '12' => 'South']));
        Prompt::assertStrippedOutputContains('› ◼ North');
        Prompt::assertStrippedOutputDoesntContain('› ◻ South');
        Prompt::assertStrippedOutputDoesntContain('◼ South');
    }
}

class MultiSearchPromptRendererWithoutMatches
{
    /**
     * Create a new renderer instance.
     */
    public function __construct(protected MultiSearchPrompt $prompt)
    {
    }

    /**
     * Render the prompt without reading its matches.
     */
    public function __invoke(): string
    {
        return '';
    }
}
