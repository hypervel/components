<?php

declare(strict_types=1);

namespace Hypervel\Tests\Validation;

use Hypervel\Tests\TestCase;
use Hypervel\Validation\ValidationData;
use ReflectionProperty;

use function array_map;

class ValidationDataTest extends TestCase
{
    /**
     * Test attribute and data-key placeholders round trip.
     */
    public function testPlaceholderEncodingRoundTrips(): void
    {
        $attribute = 'settings\.theme.items.\*.value';
        $encodedAttribute = ValidationData::encodeAttribute($attribute);

        $this->assertSame($attribute, ValidationData::decodeAttribute($encodedAttribute));
        $this->assertSame('settings.theme.items.*.value', ValidationData::replacePlaceholderInString($encodedAttribute));

        $data = [
            'settings.theme' => [
                'literal*' => [
                    'child.name' => 'value',
                ],
            ],
        ];

        $this->assertSame($data, ValidationData::decodeKeys(ValidationData::encodeKeys($data)));
    }

    public function testDecodeKeysPreservesCustomDecodingForPlainAndNumericKeys(): void
    {
        $decoder = new class extends ValidationData {
            /**
             * Mark every decoded key.
             */
            public static function replacePlaceholderInString(string $value): string
            {
                return "decoded-{$value}";
            }
        };

        $this->assertSame(['decoded-4' => ['decoded-name' => 'A']], $decoder::decodeKeys([4 => ['name' => 'A']]));
    }

    /**
     * Test placeholder state initializes lazily and can be flushed.
     */
    public function testPlaceholderHashLifecycle(): void
    {
        $placeholderHash = new ReflectionProperty(ValidationData::class, 'placeholderHash');

        ValidationData::flushState();

        $this->assertNull($placeholderHash->getValue());

        ValidationData::encodeAttribute('profile\.name');

        $this->assertIsString($placeholderHash->getValue());
        $this->assertNotSame('', $placeholderHash->getValue());

        ValidationData::flushState();

        $this->assertNull($placeholderHash->getValue());
    }

    /**
     * Test direct, nested, top-level, and partial wildcards.
     */
    public function testExpandsWildcardKeys(): void
    {
        $data = [
            'orders' => [
                ['items' => [['sku' => 'A'], ['sku' => 'B']]],
                'priority' => ['items' => [['sku' => 'C']]],
            ],
        ];

        $this->assertSame([
            'orders.0.items.0.sku',
            'orders.0.items.1.sku',
            'orders.priority.items.0.sku',
        ], ValidationData::expandWildcardKeys('orders.*.items.*.sku', $data));

        $this->assertSame(
            ['orders.priority.items.0.sku'],
            ValidationData::expandWildcardKeys('orders.pr*.items.*.sku', $data),
        );

        $this->assertSame(
            ['alpha.value'],
            ValidationData::expandWildcardKeys('a*.value', ['alpha' => ['value' => 1], 'beta' => ['value' => 2]]),
        );
    }

    public function testExpandsTerminalEmptyKeys(): void
    {
        $this->assertSame(['items.'], ValidationData::expandWildcardKeys('items.*', [
            'items' => ['' => 'value'],
        ]));

        $this->assertSame(['items..'], ValidationData::expandWildcardKeys('items.*.*', [
            'items' => ['' => ['' => 'value']],
        ]));
    }

    public function testGathersWildcardValuesWithEmptyKeys(): void
    {
        $this->assertSame([
            'items..name' => 'Taylor',
            'items.' => ['name' => 'Taylor'],
        ], ValidationData::initializeAndGatherData('items.*', [
            'items' => ['' => ['name' => 'Taylor']],
        ]));
    }

    public function testGathersRepeatedWildcardMatchesInInputOrderAndKeepsNullValues(): void
    {
        $items = [
            'z' => ['name' => 'Taylor', 'age' => 30],
            'a' => null,
            'b' => ['name' => 'Alex'],
        ];

        $this->assertSame([
            'items.z.name' => 'Taylor',
            'items.z.age' => 30,
            'items.a' => null,
            'items.b.name' => 'Alex',
            'items.z' => $items['z'],
            'items.b' => $items['b'],
        ], ValidationData::initializeAndGatherData('items.*', ['items' => $items]));
    }

    public function testInitializeAndGatherDataPreservesRootNumericKeys(): void
    {
        $this->assertSame([
            2 => 'a',
            5 => 'b',
        ], ValidationData::initializeAndGatherData('*', [
            2 => 'a',
            5 => 'b',
        ]));
    }

    /**
     * Test matched wildcards emit missing fixed leaves for required rules.
     */
    public function testExpandsMissingFixedLeavesBelowWildcards(): void
    {
        $this->assertSame([
            'items.0.value',
            'items.1.value',
        ], ValidationData::expandWildcardKeys('items.*.value', [
            'items' => [[], ['value' => 1]],
        ]));

        $this->assertSame([], ValidationData::expandWildcardKeys('items.*.value', []));
    }

    /**
     * Test wildcard expansion preserves escaped literal path segments.
     */
    public function testExpandsEncodedLiteralDotAndAsteriskKeys(): void
    {
        $data = ValidationData::encodeKeys([
            'groups' => [
                'theme.dark' => [
                    'literal*' => ['value' => 1],
                ],
            ],
        ]);
        $attribute = ValidationData::encodeAttribute('groups.*.literal\*.value');
        $keys = ValidationData::expandWildcardKeys($attribute, $data);

        $this->assertSame(
            ['groups.theme\.dark.literal\*.value'],
            array_map(ValidationData::decodeAttribute(...), $keys),
        );
    }
}
