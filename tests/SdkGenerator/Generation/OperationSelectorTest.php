<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\Saloon\Enums\Method;
use Hypervel\SdkGenerator\Definition\OperationSelection;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\OperationSelector;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\PathItem;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;
use function strtolower;

class OperationSelectorTest extends TestCase
{
    #[DataProvider('filters')]
    public function testSelectionCombinesRulesWithoutChangingInputOrder(OperationSelection $selection, array $expected): void
    {
        $operations = $this->operations();
        $result = (new OperationSelector)->select($operations, $selection->freeze('/sdk/sdk.php'));

        $this->assertSame($expected, array_map(static fn (OperationMetadata $operation): string => $operation->id(), $result));
        $this->assertSame(['listPods', 'createPod', 'getNode', 'GET /health'], array_map(static fn (OperationMetadata $operation): string => $operation->id(), $operations));
    }

    /**
     * Cover rule combinations and exact, path and extension matching.
     */
    public static function filters(): iterable
    {
        yield 'default' => [new OperationSelection, ['listPods', 'createPod', 'getNode', 'GET /health']];
        yield 'IDs' => [(new OperationSelection)->includeOperations('createPod', 'listPods')->excludeOperations('createPod'), ['listPods']];
        yield 'ID glob' => [(new OperationSelection)->includeOperations('*Pod*')->excludeOperations('create*'), ['listPods']];
        yield 'fallback identity' => [(new OperationSelection)->includeOperations('GET /health'), ['GET /health']];
        yield 'secondary tag' => [(new OperationSelection)->includeTags('Shared'), ['listPods', 'getNode']];
        yield 'include categories intersect' => [(new OperationSelection)->includeTags('Pods')->includeMethods(Method::GET), ['listPods']];
        yield 'exclude any tag' => [(new OperationSelection)->excludeTags('Shared'), ['createPod', 'GET /health']];
        yield 'exclude method' => [(new OperationSelection)->excludeMethods(Method::POST), ['listPods', 'getNode', 'GET /health']];
        yield 'path glob' => [(new OperationSelection)->includePaths('/api/*')->excludePaths('/api/nodes/*'), ['listPods', 'createPod']];
        yield 'source' => [(new OperationSelection)->includeSources('core')->excludeSources('status'), ['listPods', 'createPod', 'getNode']];
        yield 'deprecated' => [(new OperationSelection)->excludeDeprecated(), ['listPods', 'createPod', 'GET /health']];
        yield 'extension types' => [(new OperationSelection)->includeExtension('x-level', 1), ['listPods']];
        yield 'extension alternatives' => [(new OperationSelection)->includeExtension('x-level', 1)->includeExtension('x-level', '1'), ['listPods', 'createPod']];
        yield 'explicit null extension' => [(new OperationSelection)->includeExtension('x-level', null), ['getNode']];
        yield 'extension exclusion' => [(new OperationSelection)->excludeExtension('x-level', '1'), ['listPods', 'getNode', 'GET /health']];
        yield 'predicate needs no match' => [(new OperationSelection)->where(static fn (OperationMetadata $operation): bool => false), []];
        yield 'empty include call' => [(new OperationSelection)->includeTags(), ['listPods', 'createPod', 'getNode', 'GET /health']];
    }

    #[DataProvider('staleFilters')]
    public function testEverySelectorMustMatchBeforeOtherFiltersAreApplied(OperationSelection $selection, string $name): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($name);

        (new OperationSelector)->select($this->operations(), $selection->freeze('/sdk/sdk.php'));
    }

    /**
     * Supply stale include and exclude rules, including partially valid lists.
     */
    public static function staleFilters(): iterable
    {
        yield 'one typo among valid names' => [(new OperationSelection)->includeOperations('listPods', 'listPdos'), 'listPdos'];
        yield 'tag' => [(new OperationSelection)->excludeTags('Missing'), 'Missing'];
        yield 'method' => [(new OperationSelection)->includeMethods(Method::DELETE), 'DELETE'];
        yield 'case-sensitive method' => [(new OperationSelection)->includeMethods('get'), 'get'];
        yield 'path glob' => [(new OperationSelection)->excludePaths('/missing/*'), '/missing/*'];
        yield 'source' => [(new OperationSelection)->includeSources('missing'), 'missing'];
        yield 'extension name' => [(new OperationSelection)->includeExtension('x-missing', true), 'x-missing'];
        yield 'extension value' => [(new OperationSelection)->excludeExtension('x-level', false), 'x-level = false'];
        yield 'all excluded by another rule' => [(new OperationSelection)->where(static fn (OperationMetadata $operation): bool => false)->excludeTags('Missing'), 'Missing'];
    }

    public function testStaleSelectorNamesTheDefinitionAndClosestAvailableTarget(): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('operation selector [listPdos] in [/sdk/sdk.php] matches no operation. Available names: listPods');

        (new OperationSelector)->select($this->operations(), (new OperationSelection)->includeOperations('listPdos')->freeze('/sdk/sdk.php'));
    }

    public function testPredicatesOnlyRunForOperationsPassingTheDeclarativeRules(): void
    {
        $visited = [];
        $selection = (new OperationSelection)->includeTags('Pods')->includeMethods(Method::GET)->where(function (OperationMetadata $operation) use (&$visited): bool {
            $visited[] = $operation->id();

            return true;
        });

        (new OperationSelector)->select($this->operations(), $selection->freeze('/sdk/sdk.php'));

        $this->assertSame(['listPods'], $visited);
    }

    public function testSelectorInstancesRetainNoPriorRunConfiguration(): void
    {
        $selector = new OperationSelector;
        $operations = $this->operations();

        $this->assertSame([], $selector->select([], (new OperationSelection)->freeze('/sdk/sdk.php')));
        $this->assertCount(1, $selector->select($operations, (new OperationSelection)->includeOperations('listPods')->freeze('/sdk/sdk.php')));
        $this->assertSame($operations, $selector->select($operations, (new OperationSelection)->freeze('/sdk/sdk.php')));
    }

    /**
     * Build a small operation catalog with distinct metadata and extension kinds.
     *
     * @return list<OperationMetadata>
     */
    private function operations(): array
    {
        $operations = [];

        foreach ([
            ['core', '/api/pods', Method::GET, 'listPods', ['Pods', 'Shared'], false, ['x-level' => 1]],
            ['core', '/api/pods', Method::POST, 'createPod', ['Pods'], false, ['x-level' => '1']],
            ['core', '/api/nodes/{id}', Method::GET, 'getNode', ['Nodes', 'Shared'], true, ['x-level' => null]],
            ['status', '/health', Method::GET, null, [], false, []],
        ] as [$source, $path, $method, $id, $tags, $deprecated, $extensions]) {
            $location = (new SourcePointer('/sdk/sdk.php', $source, '/sdk/api.json'))->child('paths')->child($path)->child(strtolower($method->value));
            $node = SourceNode::from((object) $extensions, $location);
            $target = new SourceTarget($node, new SourceAddress($location->file, $location->pointer));
            $operations[] = new OperationMetadata(
                $source,
                $path,
                $method->value,
                $id,
                $tags,
                $deprecated,
                $node->value,
                $target,
                $target,
                new PathItem($target, []),
            );
        }

        return $operations;
    }
}
