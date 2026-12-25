<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition;

use Hypervel\Saloon\Enums\Method;
use Hypervel\SdkGenerator\Definition\OperationSelection;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class OperationSelectionTest extends TestCase
{
    public function testFreezeCopiesFiltersAndExtensionValuesWithoutRetainingTheBuilder(): void
    {
        $extension = (object) ['group' => 'apps', 'versions' => ['v1']];
        $predicate = static fn (OperationMetadata $operation): bool => $operation->method !== Method::DELETE->value;
        $builder = (new OperationSelection)
            ->includeOperations('listPods', 'getPod')->includeOperations('watchPods')
            ->excludeOperations('deletePod')
            ->includeTags('Pods', 'Nodes')->excludeTags('Internal')
            ->includeMethods(Method::GET, Method::QUERY, 'COPY', 'custom')->excludeMethods(Method::DELETE)
            ->includePaths('/api/*')->excludePaths('/api/internal/*')
            ->includeSources('core')->excludeSources('experimental')
            ->includeExtension('x-api', $extension)->excludeExtension('x-action', 'connect')
            ->excludeDeprecated()->where($predicate);
        $configuration = $builder->freeze('/sdk/sdk.php');
        $builder->includeTags('Later')->excludeDeprecated(false);
        $extension->versions[] = 'v2';

        $this->assertSame(['listPods', 'getPod', 'watchPods'], $configuration->includes['operation']);
        $this->assertSame(['Pods', 'Nodes'], $configuration->includes['tag']);
        $this->assertSame(['GET', 'QUERY', 'COPY', 'custom'], $configuration->includes['method']);
        $this->assertSame(['/api/*'], $configuration->includes['path']);
        $this->assertSame(['core'], $configuration->includes['source']);
        $this->assertSame([
            'operation' => ['deletePod'], 'tag' => ['Internal'], 'method' => ['DELETE'],
            'path' => ['/api/internal/*'], 'source' => ['experimental'],
        ], $configuration->excludes);
        $this->assertEquals((object) ['group' => 'apps', 'versions' => ['v1']], $configuration->includedExtensions['x-api'][0]->toNative());
        $this->assertSame('connect', $configuration->excludedExtensions['x-action'][0]->value);
        $this->assertSame([$predicate], $configuration->predicates);
        $this->assertTrue($configuration->excludeDeprecated);
        $this->assertFalse($builder->freeze('/sdk/sdk.php')->excludeDeprecated);
    }

    public function testSelectorsSpreadFromNamedArraysAreAllKept(): void
    {
        $configuration = (new OperationSelection)
            ->includeOperations(...['first' => 'listPods'])->includeOperations(...['first' => 'getPod'])
            ->excludeMethods(...['first' => Method::DELETE])->excludeMethods(...['first' => 'PATCH'])
            ->freeze('/sdk/sdk.php');

        $this->assertSame(['listPods', 'getPod'], $configuration->includes['operation']);
        $this->assertSame(['DELETE', 'PATCH'], $configuration->excludes['method']);
    }

    #[DataProvider('invalidFilters')]
    public function testInvalidSelectorsFailBeforeReadingSources(OperationSelection $selection, string $message): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($message);

        $selection->freeze('/sdk/sdk.php');
    }

    /**
     * Supply invalid names at the trusted definition boundary.
     */
    public static function invalidFilters(): iterable
    {
        yield 'empty operation' => [(new OperationSelection)->includeOperations(' '), 'operation selector'];
        yield 'empty tag' => [(new OperationSelection)->excludeTags(''), 'tag selector'];
        yield 'empty path' => [(new OperationSelection)->includePaths(''), 'path selector'];
        yield 'empty source' => [(new OperationSelection)->excludeSources(''), 'source selector'];
        yield 'invalid method token' => [(new OperationSelection)->includeMethods('COPY FILE'), 'HTTP token'];
        yield 'method delimiters' => [(new OperationSelection)->excludeMethods('GET/POST'), 'HTTP token'];
        yield 'extension prefix' => [(new OperationSelection)->includeExtension('version', 'v1'), 'x- extension'];
        yield 'extension name' => [(new OperationSelection)->excludeExtension('x-', true), 'x- extension'];
    }
}
