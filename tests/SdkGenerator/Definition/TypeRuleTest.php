<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Definition\TypeRule;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;

use function array_map;
use function usort;

class TypeRuleTest extends TestCase
{
    public function testPointerRulesUseCurrentAddressesAndIndependentSourceAndFileScopes(): void
    {
        $location = new SourcePointer('/sdk/sdk.php', 'legacy', '/sdk/common.json', '/properties/before');
        $schema = new SourceTarget(SourceNode::from((object) [], $location), new SourceAddress('/sdk/common.json', '/properties/after'));
        $entryRule = new TypeRule('pointer', '/properties/after', 'string');
        $fileRule = new TypeRule('pointer', '/properties/after', 'string', file: '/sdk/common.json');
        $scopedRule = new TypeRule('pointer', '/properties/after', 'string', source: 'legacy', file: '/sdk/common.json');

        $this->assertFalse($entryRule->matches($schema, null, '/sdk/api.json'));
        $this->assertTrue($entryRule->matches($schema, null, '/sdk/common.json'));
        $this->assertTrue($fileRule->matches($schema, null, '/sdk/api.json'));
        $this->assertTrue($scopedRule->matches($schema, null, '/sdk/api.json'));
        $this->assertFalse((new TypeRule('pointer', '/properties/before', 'string', file: '/sdk/common.json'))->matches($schema, null, '/sdk/api.json'));
        $this->assertFalse((new TypeRule('pointer', '/properties/after', 'string', source: 'current', file: '/sdk/common.json'))->matches($schema, null, '/sdk/api.json'));
        $this->assertSame('pointer [/properties/after] in file [/sdk/common.json] for source [legacy]', $scopedRule->describe());
    }

    public function testSchemaAndFormatNamesAreExactAndExtensionRulesCompareValues(): void
    {
        $location = new SourcePointer('/sdk/sdk.php', 'legacy', '/sdk/api.json', '/components/schemas/Value');
        $schema = new SourceTarget(SourceNode::from((object) [
            'format' => 'uuid',
            'x-int-or-string' => false,
            'x-null' => null,
            'x-options' => (object) ['number' => 1, 'string' => true],
        ], $location), new SourceAddress($location->file, $location->pointer));

        $this->assertTrue((new TypeRule('schema', 'Value', 'string', source: 'legacy'))->matches($schema, 'Value', $location->file));
        $this->assertFalse((new TypeRule('schema', 'Value', 'string', source: 'current'))->matches($schema, 'Value', $location->file));
        $this->assertFalse((new TypeRule('schema', 'Val*', 'string'))->matches($schema, 'Value', $location->file));
        $this->assertTrue((new TypeRule('format', 'uuid', 'string'))->matches($schema, null, $location->file));
        $this->assertFalse((new TypeRule('format', 'UUID', 'string'))->matches($schema, null, $location->file));
        $this->assertFalse((new TypeRule('extension', 'x-int-or-string', 'int|string', value: SourceNode::from(true, $location)))->matches($schema, null, $location->file));
        $this->assertTrue((new TypeRule('extension', 'x-null', 'mixed', value: SourceNode::from(null, $location)))->matches($schema, null, $location->file));
        $this->assertFalse((new TypeRule('extension', 'x-missing', 'mixed', value: SourceNode::from(null, $location)))->matches($schema, null, $location->file));
        $rule = new TypeRule('extension', 'x-options', 'int|string', value: SourceNode::from((object) ['string' => true, 'number' => 1], $location));
        $this->assertTrue($rule->matches($schema, null, $location->file));
        $this->assertSame('extension [x-options] = {"string":true,"number":1}', $rule->describe());
    }

    public function testSpecificityDoesNotDependOnRegistrationOrder(): void
    {
        $rules = [
            new TypeRule('pointer', '', 'mixed', 'legacy', '/sdk/common.json'),
            new TypeRule('format', 'uuid', 'string'),
            new TypeRule('schema', 'Value', 'string', 'legacy'),
            new TypeRule('pointer', '', 'mixed'),
            new TypeRule('extension', 'x-value', 'string'),
            new TypeRule('pointer', '', 'mixed', file: '/sdk/common.json'),
            new TypeRule('schema', 'Value', 'string'),
            new TypeRule('pointer', '', 'mixed', 'legacy'),
        ];
        usort($rules, static fn (TypeRule $left, TypeRule $right): int => $right->priority() <=> $left->priority());

        $this->assertSame([
            ['pointer', 'legacy', '/sdk/common.json'],
            ['pointer', null, '/sdk/common.json'],
            ['pointer', 'legacy', null],
            ['pointer', null, null],
            ['schema', 'legacy', null],
            ['schema', null, null],
            ['extension', null, null],
            ['format', null, null],
        ], array_map(static fn (TypeRule $rule): array => [$rule->kind, $rule->source, $rule->file], $rules));
    }
}
