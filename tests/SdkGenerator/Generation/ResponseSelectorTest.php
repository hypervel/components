<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\ResponseMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\ResponseSelector;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\PathItem;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_keys;
use function array_reverse;

class ResponseSelectorTest extends TestCase
{
    public function testSourceOverridesReplaceSharedPoliciesRegardlessOfOrder(): void
    {
        $package = $this->packageLayout();
        $default = ResponseMapping::make()->noContent()->freeze($package);
        $shared = ResponseMapping::make()->stream()->freeze($package);
        $scoped = ResponseMapping::make()->media('application/json')->freeze($package);
        $rules = [
            ['operation' => 'getItem', 'source' => null, 'value' => $shared],
            ['operation' => 'getItem', 'source' => 'one', 'value' => $scoped],
        ];

        foreach ([$rules, array_reverse($rules)] as $ordered) {
            $selector = new ResponseSelector('/sdk.php', $default, $ordered);

            $this->assertSame($scoped, $selector->select($this->operation('getItem', 'one')));
            $selector->validate();
            $this->assertSame($shared, $selector->select($this->operation('getItem', 'two')));
            $this->assertSame($default, $selector->select($this->operation('listItems', 'one')));
        }
    }

    public function testNoPolicyRemainsDistinctFromAnExplicitAutomaticPolicy(): void
    {
        $operation = $this->operation('getItem');
        $mapping = ResponseMapping::make()->freeze($this->packageLayout());

        $this->assertNull((new ResponseSelector('/sdk.php', null, []))->select($operation));
        $this->assertSame($mapping, (new ResponseSelector('/sdk.php', $mapping, []))->select($operation));
    }

    #[DataProvider('defaultStatuses')]
    public function testDefaultSelectionRetainsOnlyDeclaredSuccessesAndDefault(array $statuses, array $expected): void
    {
        $operation = $this->operation('getItem');
        $declarations = $this->declarations($operation, $statuses);
        $selector = new ResponseSelector('/sdk.php', null, []);

        $selected = $selector->statuses($operation, $declarations, null);

        $this->assertSame($expected, array_keys($selected));

        foreach ($selected as $status => $source) {
            $this->assertSame($declarations[$status], $source);
        }
    }

    /**
     * Provide success, fallback and genuinely undescribed response selections.
     */
    public static function defaultStatuses(): iterable
    {
        yield 'all successes' => [[200, 201, 204, '2XX', 304, 404, 'default'], [200, 201, 204, '2XX', 'default']];
        yield 'absent responses' => [[], []];
        yield 'errors only' => [[400, '4XX', 500], []];
        yield 'default only' => [['default'], ['default']];
    }

    public function testExplicitStatusesCanSelectRealErrorsWithoutAddingSuccesses(): void
    {
        $operation = $this->operation('getItem');
        $declarations = $this->declarations($operation, [200, 404, '4XX', 'default']);
        $selector = new ResponseSelector('/sdk.php', null, []);
        $mapping = ResponseMapping::make()->statuses('4XX', 404)->freeze($this->packageLayout());

        $selected = $selector->statuses($operation, $declarations, $mapping);

        $this->assertSame([404, '4XX'], array_keys($selected));
        $this->assertSame($declarations[404], $selected[404]);
    }

    #[DataProvider('missingStatuses')]
    public function testExplicitStatusesNeverMatchInventedDeclarations(array $statuses, int|string $requested): void
    {
        $operation = $this->operation('getItem');
        $selector = new ResponseSelector('/sdk.php', null, []);
        $mapping = ResponseMapping::make()->statuses($requested)->freeze($this->packageLayout());

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage("Response status [{$requested}]");
        $selector->statuses($operation, $this->declarations($operation, $statuses), $mapping);
    }

    /**
     * Provide absent declarations and mismatched exact, range and default selectors.
     */
    public static function missingStatuses(): iterable
    {
        yield [[], 200];
        yield [[404], 200];
        yield [['2XX'], 200];
        yield [[200], '2XX'];
        yield [[200], 'default'];
    }

    public function testSourceMismatchesLeaveAnOverrideStale(): void
    {
        $mapping = ResponseMapping::make()->freeze($this->packageLayout());
        $selector = new ResponseSelector('/sdk.php', null, [
            ['operation' => 'getItem', 'source' => 'one', 'value' => $mapping],
        ]);
        $this->assertNull($selector->select($this->operation('getItem', 'two')));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('for source [one]');
        $selector->validate();
    }

    public function testInterimDeclarationsCannotBeSelectedForFinalResponseDecoding(): void
    {
        $operation = $this->operation('getItem');
        $declarations = $this->declarations($operation, [103, '1XX', 200]);
        $selector = new ResponseSelector('/sdk.php', null, []);
        $this->assertSame([200], array_keys($selector->statuses($operation, $declarations, null)));

        foreach (['103', '1XX'] as $status) {
            $mapping = ResponseMapping::make()->statuses($status)->freeze($this->packageLayout());

            try {
                $selector->statuses($operation, $declarations, $mapping);
                $this->fail('An interim response cannot be decoded as a final response.');
            } catch (InvalidDefinitionException $exception) {
                $this->assertStringContainsString('consumed by the transport', $exception->getMessage());
            }
        }
    }

    /**
     * Retain response locations without resolving their content or references.
     */
    private function declarations(OperationMetadata $operation, array $statuses): array
    {
        $declarations = [];

        foreach ($statuses as $status) {
            $location = $operation->rawSource->node->location->child('responses')->child($status);
            $declarations[$status] = new SourceTarget(
                SourceNode::from((object) ['$ref' => 'unloaded.json'], $location),
                new SourceAddress('/api.json', $location->pointer),
            );
        }

        return $declarations;
    }

    /**
     * Describe a selected operation independently of response policy.
     */
    private function operation(string $identifier, string $source = 'service'): OperationMetadata
    {
        $location = new SourcePointer('/sdk.php', $source, '/api.json', '/paths/~1items/get');
        $target = new SourceTarget(SourceNode::from((object) [], $location), new SourceAddress('/api.json', $location->pointer));

        return new OperationMetadata($source, '/items', 'GET', $identifier, [], false, [], $target, $target, new PathItem($target, []));
    }
}
