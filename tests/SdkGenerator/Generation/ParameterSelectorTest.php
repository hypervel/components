<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\ParameterMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\ParameterSelector;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\Parameter;
use Hypervel\SdkGenerator\OpenApi\Model\PathItem;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_keys;
use function array_map;
use function array_reverse;

class ParameterSelectorTest extends TestCase
{
    public function testSourceSpecificPoliciesReplaceOrdinaryRules(): void
    {
        $ordinary = ParameterMapping::make()->exclude('watch')->freeze('/sdk.php');
        $scoped = ParameterMapping::make()->fixed('watch', false)->freeze('/sdk.php');
        $rules = [
            ['operation' => 'listItems', 'source' => null, 'value' => $ordinary],
            ['operation' => 'listItems', 'source' => 'one', 'value' => $scoped],
        ];

        foreach ([$rules, array_reverse($rules)] as $ordered) {
            $selector = new ParameterSelector('/sdk.php', $ordered);

            $this->assertSame($scoped, $selector->select($this->operation('listItems', 'one')));
            $selector->validate();
            $this->assertSame($ordinary, $selector->select($this->operation('listItems', 'two')));
            $this->assertNull($selector->select($this->operation('getItem')));
        }
    }

    public function testUnmatchedSourceQualifiedPoliciesAreStale(): void
    {
        $watch = ParameterMapping::make()->exclude('watch')->freeze('/sdk.php');
        $selector = new ParameterSelector('/sdk.php', [
            ['operation' => 'listItems', 'source' => 'one', 'value' => $watch],
        ]);
        $this->assertNull($selector->select($this->operation('listItems', 'two')));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Parameter rule [listItems] for source [one]');
        $selector->validate();
    }

    public function testFixedBindingsRetainParameterOrderAndFalsyValues(): void
    {
        $operation = $this->operation('listItems');
        $parameters = [
            $this->parameter('id', 'path'),
            $this->parameter('watch', 'query'),
            $this->parameter('X-Mode', 'header'),
            $this->parameter('session', 'cookie'),
        ];
        $mapping = ParameterMapping::make()
            ->fixed('session', null)
            ->fixed('x-mode', '', 'header')
            ->fixed('watch', false)
            ->fixed('id', 0)
            ->freeze('/sdk.php');
        [$selected, $fixed] = (new ParameterSelector('/sdk.php', []))->apply($operation, $mapping, $parameters);

        $this->assertSame($parameters, $selected);
        $this->assertSame([0, false, '', null], array_map(static fn (SourceNode $value): mixed => $value->toNative(), $fixed));
        $this->assertSame('X-Mode', $parameters[2]->name);
    }

    public function testExplicitLocationsDistinguishTheSameNameAcrossParameters(): void
    {
        $query = $this->parameter('token', 'query');
        $header = $this->parameter('Token', 'header');
        $mapping = ParameterMapping::make()
            ->fixed('token', 'query-value', 'query')
            ->fixed('TOKEN', 'header-value', 'header')
            ->freeze('/sdk.php');
        [$selected, $fixed] = (new ParameterSelector('/sdk.php', []))->apply($this->operation('getItem'), $mapping, [$query, $header]);

        $this->assertSame([$query, $header], $selected);
        $this->assertSame(['query-value', 'header-value'], array_map(static fn (SourceNode $value): mixed => $value->toNative(), $fixed));
    }

    public function testOmissionReindexesFixedValuesAndRequiredInputsKeepTheirSource(): void
    {
        $watch = $this->parameter('watch', 'query');
        $manager = $this->parameter('manager', 'query');
        $force = $this->parameter('force', 'query');
        $mapping = ParameterMapping::make()->exclude('watch')->required('manager')->fixed('force', false)->freeze('/sdk.php');
        [$selected, $fixed] = (new ParameterSelector('/sdk.php', []))->apply($this->operation('applyItem'), $mapping, [$watch, $manager, $force]);

        $this->assertSame(['manager', 'force'], array_column($selected, 'name'));
        $this->assertTrue($selected[0]->required);
        $this->assertFalse($manager->required);
        $this->assertSame($manager->rawSource, $selected[0]->rawSource);
        $this->assertSame($force, $selected[1]);
        $this->assertSame([1], array_keys($fixed));
        $this->assertFalse($fixed[1]->value);
    }

    public function testPathParametersCannotBeExcluded(): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('cannot exclude a path parameter');
        (new ParameterSelector('/sdk.php', []))->apply(
            $this->operation('getItem'),
            ParameterMapping::make()->exclude('id')->freeze('/sdk.php'),
            [$this->parameter('id', 'path')],
        );
    }

    #[DataProvider('invalidBindings')]
    public function testInvalidBindingsFailBeforeSchemaConversion(array $parameters, array $bindings, string $message): void
    {
        $mapping = ParameterMapping::make();

        foreach ($bindings as [$name, $location]) {
            $mapping->fixed($name, true, $location);
        }

        $configuration = $mapping->freeze('/sdk.php');
        $parameters = array_map(fn (array $parameter): Parameter => $this->parameter(...$parameter), $parameters);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($message);
        (new ParameterSelector('/sdk.php', []))->apply($this->operation('listItems'), $configuration, $parameters);
    }

    /**
     * Provide realistic missing, ambiguous and duplicate wire bindings.
     */
    public static function invalidBindings(): iterable
    {
        yield 'missing' => [[], [['watch', null]], 'matches no declared'];
        yield 'query case is significant' => [[['watch', 'query']], [['Watch', null]], 'matches no declared'];
        yield 'wrong location' => [[['watch', 'query']], [['watch', 'header']], 'matches no declared'];
        yield 'ambiguous locations' => [[['token', 'query'], ['Token', 'header']], [['token', null]], 'is ambiguous'];
        yield 'qualified and unqualified overlap' => [[['watch', 'query']], [['watch', null], ['watch', 'query']], 'more than once'];
        yield 'case-folded header overlap' => [[['X-Mode', 'header']], [['x-mode', null], ['X-MODE', 'header']], 'more than once'];
        yield 'form field is not a parameter overlay' => [[['watch', 'formData']], [['watch', null]], 'matches no declared'];
        yield 'body is not a parameter overlay' => [[['watch', 'body']], [['watch', null]], 'matches no declared'];
    }

    /**
     * Describe parameter identity independently of later schema checks.
     */
    private function parameter(string $name, string $location): Parameter
    {
        $source = $this->operation('listItems')->rawSource;

        return new Parameter($name, $location, false, null, null, null, false, null, false, false, null, false, $source, $source);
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
