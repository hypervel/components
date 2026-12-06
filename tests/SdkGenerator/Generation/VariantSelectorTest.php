<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\OperationVariant;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\VariantSelector;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\PathItem;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\SdkGenerator\TestCase;

use function array_reverse;

class VariantSelectorTest extends TestCase
{
    public function testSourceSpecificVariantsReplaceOnlyTheSameName(): void
    {
        $package = $this->packageLayout();
        $watch = OperationVariant::make('Watch')->fixedParameter('watch', true)->freeze($package);
        $scopedWatch = OperationVariant::make('Watch')->fixedParameter('watch', 'true')->freeze($package);
        $export = OperationVariant::make('Export')->accept('text/csv')->freeze($package);
        $rules = [
            ['operation' => 'listItems', 'source' => null, 'value' => $watch],
            ['operation' => 'listItems', 'source' => 'one', 'value' => $scopedWatch],
            ['operation' => 'listItems', 'source' => null, 'value' => $export],
        ];

        foreach ([$rules, array_reverse($rules)] as $ordered) {
            $selector = new VariantSelector('/sdk.php', $ordered);

            $this->assertSame([$export, $scopedWatch], $selector->select($this->operation('listItems', 'one')));
            $selector->validate();
            $this->assertSame([$export, $watch], $selector->select($this->operation('listItems', 'two')));
            $this->assertSame([], $selector->select($this->operation('getItem')));
        }
    }

    public function testUnmatchedSourceQualifiedVariantsAreStale(): void
    {
        $watch = OperationVariant::make('Watch')->freeze($this->packageLayout());
        $selector = new VariantSelector('/sdk.php', [
            ['operation' => 'listItems', 'source' => 'one', 'value' => $watch],
        ]);
        $this->assertSame([], $selector->select($this->operation('listItems', 'two')));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Variant [Watch] for [listItems] for source [one]');
        $selector->validate();
    }

    /**
     * Describe a source-qualified operation without changing its model.
     */
    private function operation(string $identifier, string $source = 'service'): OperationMetadata
    {
        $location = new SourcePointer('/sdk.php', $source, '/api.json', '/paths/~1items/get');
        $target = new SourceTarget(SourceNode::from((object) [], $location), new SourceAddress('/api.json', $location->pointer));

        return new OperationMetadata($source, '/items', 'GET', $identifier, [], false, [], $target, $target, new PathItem($target, []));
    }
}
