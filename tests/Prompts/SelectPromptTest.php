<?php

declare(strict_types=1);

namespace Hypervel\Tests\Prompts;

use Hypervel\Prompts\Exceptions\NonInteractiveValidationException;
use Hypervel\Prompts\Key;
use Hypervel\Prompts\Prompt;
use Hypervel\Prompts\SelectPrompt;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function Hypervel\Prompts\select;
use function strtolower;

class SelectPromptTest extends TestCase
{
    public function testAcceptsArrayOfLabels(): void
    {
        Prompt::fake([Key::DOWN, Key::ENTER]);

        $result = select(
            label: 'What is your favorite color?',
            options: [
                'Red',
                'Green',
                'Blue',
            ]
        );

        $this->assertSame('Green', $result);
    }

    public function testAcceptsArrayOfKeysAndLabels(): void
    {
        Prompt::fake([Key::DOWN, Key::ENTER]);

        $result = select(
            label: 'What is your favorite color?',
            options: [
                'red' => 'Red',
                'green' => 'Green',
                'blue' => 'Blue',
            ]
        );

        $this->assertSame('green', $result);
    }

    public function testAcceptsAssociateArrayWithIntegerKeys(): void
    {
        Prompt::fake([Key::DOWN, Key::ENTER]);

        $result = select(
            label: 'What is your favorite color?',
            options: [
                1 => 'Red',
                2 => 'Green',
                3 => 'Blue',
            ]
        );

        $this->assertSame(2, $result);
    }

    public function testRendersInfoForTheHighlightedOption(): void
    {
        Prompt::fake([Key::DOWN, Key::ENTER]);

        select(
            label: 'What is your favorite color?',
            options: ['red' => 'Red', 'blue' => 'Blue'],
            info: fn (int|string|null $value): string => "Key: {$value}",
        );

        Prompt::assertStrippedOutputContains('Key: red');
        Prompt::assertStrippedOutputContains('Key: blue');

        Prompt::fake([Key::DOWN, Key::ENTER]);

        select(
            label: 'What is your favorite color?',
            options: ['Red', 'Blue'],
            info: fn (int|string|null $value): string => "Value: {$value}",
        );

        Prompt::assertStrippedOutputContains('Value: Blue');
    }

    public function testAcceptsCollection(): void
    {
        Prompt::fake([Key::DOWN, Key::ENTER]);

        $result = select(
            label: 'What is your favorite color?',
            options: collect([
                'Red',
                'Green',
                'Blue',
            ]),
        );

        $this->assertSame('Green', $result);
    }

    public function testAcceptsDefaultValuesWhenOptionsAreLabels(): void
    {
        Prompt::fake([Key::ENTER]);

        $result = select(
            label: 'What is your favorite color?',
            options: [
                'Red',
                'Green',
                'Blue',
            ],
            default: 'Green'
        );

        $this->assertSame('Green', $result);
    }

    public function testAcceptsDefaultValuesWhenOptionsAreKeysWithLabels(): void
    {
        Prompt::fake([Key::ENTER]);

        $result = select(
            label: 'What is your favorite color?',
            options: [
                'red' => 'Red',
                'green' => 'Green',
                'blue' => 'Blue',
            ],
            default: 'green'
        );

        $this->assertSame('green', $result);
    }

    #[TestWith([['0012', '12'], '12', '12'])]
    #[TestWith([['0012' => 'North', '12' => 'South'], '12', 12])]
    public function testDefaultMatchesOnlyTheSameNumericText(array $options, string $default, int|string $expected): void
    {
        Prompt::fake([Key::ENTER]);

        $this->assertSame($expected, select('Store', $options, default: $default));
    }

    public function testTransformsValues(): void
    {
        Prompt::fake([Key::DOWN, Key::ENTER]);

        $result = select(
            label: 'What is your favorite color?',
            options: [
                'Red',
                'Green',
                'Blue',
            ],
            transform: fn ($value) => strtolower($value),
        );

        $this->assertSame('green', $result);
    }

    public function testValidates(): void
    {
        Prompt::fake([Key::ENTER, Key::DOWN, Key::ENTER]);

        $result = select(
            label: 'What is your favorite color?',
            options: [
                'red' => 'Red',
                'green' => 'Green',
                'blue' => 'Blue',
            ],
            validate: fn ($value) => $value === 'red' ? 'You can\'t choose red.' : null
        );

        $this->assertSame('green', $result);

        Prompt::assertOutputContains('You can\'t choose red.');
    }

    public function testCanFallBack(): void
    {
        Prompt::fallbackWhen(true);

        SelectPrompt::fallbackUsing(function (SelectPrompt $prompt) {
            $this->assertSame('What is your favorite color?', $prompt->label);

            return 'Blue';
        });

        $result = select('What is your favorite color?', [
            'Red',
            'Green',
            'Blue',
        ]);

        $this->assertSame('Blue', $result);
    }

    public function testCentersDefaultValueWhenNotVisible(): void
    {
        Prompt::fake([Key::ENTER]);

        $result = select(
            label: 'What is your favorite color?',
            options: [
                'Red',
                'Green',
                'Blue',
                'Yellow',
                'Orange',
                'Purple',
                'Pink',
                'Brown',
                'Black',
            ],
            default: 'Purple',
            scroll: 3
        );

        $this->assertSame('Purple', $result);

        Prompt::assertOutputContains('Orange');
        Prompt::assertOutputContains('Purple');
        Prompt::assertOutputContains('Pink');
    }

    #[DataProvider('scrollOptionsProvider')]
    public function testScrollsToBottomWhenDefaultValueIsNearEnd(int $scroll, array $outputContains): void
    {
        Prompt::fake([Key::ENTER]);

        $result = select(
            label: 'What is your favorite color?',
            options: [
                'Red',
                'Green',
                'Blue',
                'Yellow',
                'Orange',
                'Purple',
                'Pink',
                'Brown',
                'Black',
            ],
            default: 'Brown',
            scroll: $scroll
        );

        $this->assertSame('Brown', $result);

        foreach ($outputContains as $output) {
            Prompt::assertOutputContains($output);
        }
    }

    public static function scrollOptionsProvider(): array
    {
        return [
            'odd' => [
                'scroll' => 5,
                'outputContains' => [
                    'Orange',
                    'Purple',
                    'Pink',
                    'Brown',
                    'Black',
                ],
            ],
            'even' => [
                'scroll' => 6,
                'outputContains' => [
                    'Yellow',
                    'Orange',
                    'Purple',
                    'Pink',
                    'Brown',
                    'Black',
                ],
            ],
        ];
    }

    public function testSupportsEmacsStyleKeyBinding(): void
    {
        Prompt::fake([Key::CTRL_N, Key::CTRL_P, Key::CTRL_N, Key::ENTER]);

        $result = select(
            label: 'What is your favorite color?',
            options: [
                'Red',
                'Green',
                'Blue',
            ]
        );

        $this->assertSame('Green', $result);
    }

    public function testSupportsHomeKey(): void
    {
        Prompt::fake([Key::HOME[0], Key::ENTER]);

        $result = select(
            label: 'What is your favorite color?',
            options: [
                'Red',
                'Green',
                'Blue',
            ],
            default: 'Blue'
        );

        $this->assertSame('Red', $result);
    }

    public function testSupportsEndKey(): void
    {
        Prompt::fake([Key::END[0], Key::ENTER]);

        $result = select(
            label: 'What is your favorite color?',
            options: [
                'Red',
                'Green',
                'Blue',
            ],
        );

        $this->assertSame('Blue', $result);
    }

    public function testAllowsEmptyStrings(): void
    {
        Prompt::fake([Key::ENTER]);

        $result = select(
            label: 'What is your favorite color?',
            options: [
                '' => 'Empty',
                'not-empty' => 'Not empty',
            ],
        );

        $this->assertSame('', $result);
    }

    public function testFailsWhenNoDefaultInNonInteractiveMode(): void
    {
        $this->expectException(NonInteractiveValidationException::class);
        $this->expectExceptionMessageIs('Required.');

        Prompt::interactive(false);

        select('What is your favorite color?', [
            'Red',
            'Green',
            'Blue',
        ]);
    }

    public function testReturnsDefaultValueWhenNonInteractive(): void
    {
        Prompt::interactive(false);

        $result = select('What is your favorite color?', [
            'Red',
            'Green',
            'Blue',
        ], default: 'Green');

        $this->assertSame('Green', $result);
    }

    public function testValidatesDefaultValueWhenNonInteractive(): void
    {
        $this->expectException(NonInteractiveValidationException::class);
        $this->expectExceptionMessageIs('Required.');

        Prompt::interactive(false);
        select(
            label: 'What is your favorite color?',
            options: [
                'None',
                'Red',
                'Green',
                'Blue',
            ],
            default: 'None',
            validate: fn ($value) => $value === 'None' ? 'Required.' : null,
        );
    }

    public function testSupportsCustomValidation(): void
    {
        Prompt::fake([Key::ENTER, Key::DOWN, Key::ENTER]);

        Prompt::validateUsing(function (Prompt $prompt) {
            $this->assertSame('What is your favorite color?', $prompt->label);
            $this->assertSame('in:green', $prompt->validate);
            return $prompt->validate === 'in:green' && $prompt->value() != 'green' ? 'Please choose green.' : null;
        });

        $result = select(
            label: 'What is your favorite color?',
            options: [
                'red' => 'Red',
                'green' => 'Green',
                'blue' => 'Blue',
            ],
            validate: 'in:green',
        );

        $this->assertSame('green', $result);
        Prompt::assertOutputContains('Please choose green.');

        Prompt::validateUsing(fn () => null);
    }

    public function testAllowsRequiredValidationMessageCustomizationWhenNonInteractive(): void
    {
        $this->expectException(NonInteractiveValidationException::class);
        $this->expectExceptionMessageIs('The color is required.');

        Prompt::interactive(false);

        select(
            label: 'What is your favorite color?',
            options: [
                'Red',
                'Green',
                'Blue',
            ],
            required: 'The color is required.',
        );
    }

    public function testHandlesFalsyDefault(): void
    {
        Prompt::fake([Key::ENTER]);

        $result = select(
            label: 'How many stars would you like to give?',
            options: [
                '3',
                '2',
                '1',
                '0',
            ],
            default: '0',
        );

        $this->assertSame('0', $result);
    }
}
