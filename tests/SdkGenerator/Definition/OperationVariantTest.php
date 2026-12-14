<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Definition\OperationVariant;
use Hypervel\SdkGenerator\Definition\ParameterMapping;
use Hypervel\SdkGenerator\Definition\ResponseMapping;
use Hypervel\SdkGenerator\Definition\ResponseMode;
use Hypervel\SdkGenerator\Definition\Transport;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;

class OperationVariantTest extends TestCase
{
    public function testWatchVariantRetainsFixedValuesAndMediaWithoutChangingTheResponseMapping(): void
    {
        $response = ResponseMapping::make()->path('object')->jsonLines();
        $builder = OperationVariant::make('WatchPods')->fixedParameter('watch', true)
            ->accept('application/json;stream=watch', 'APPLICATION/JSON;stream=watch')
            ->response($response)->withoutPagination()->streaming();
        $configuration = $builder->freeze($this->packageLayout('Example\Sdk'));
        $response->path('changed');
        $builder->accept('text/plain')->transport(Transport::Ordinary);

        $this->assertSame('WatchPods', $configuration->name);
        $this->assertSame('watch', $configuration->parameters->bindings[0]['name']);
        $this->assertNull($configuration->parameters->bindings[0]['in']);
        $this->assertTrue($configuration->parameters->bindings[0]['value']->value);
        $this->assertSame(['application/json;stream=watch'], array_column($configuration->accept, 'value'));
        $this->assertSame(['object'], $configuration->response->path);
        $this->assertSame([], $configuration->response->media);
        $this->assertSame(ResponseMode::JsonLines, $configuration->response->mode);
        $this->assertSame(Transport::StreamingResponse, $configuration->transport);
        $this->assertFalse($configuration->paginate);
    }

    public function testDefaultsInheritOperationPoliciesRatherThanResettingThem(): void
    {
        $configuration = OperationVariant::make('Alternative')->freeze($this->packageLayout('Example\Sdk'));

        $this->assertNull($configuration->parameters);
        $this->assertSame([], $configuration->requestMedia);
        $this->assertSame([], $configuration->accept);
        $this->assertNull($configuration->response);
        $this->assertNull($configuration->transport);
        $this->assertTrue($configuration->paginate);
    }

    public function testFixedParametersKeepLocationsAndDetachNestedConfigurationValues(): void
    {
        $value = (object) ['object' => (object) [], 'list' => [], 'enabled' => false];
        $builder = OperationVariant::make('Fixed')->fixedParameter('options', $value, in: 'query')
            ->fixedParameter('options', '', in: 'header')->fixedParameter('nullable', null)
            ->requestMedia('application/merge-patch+json', 'application/json', 'APPLICATION/JSON');
        $configuration = $builder->freeze($this->packageLayout('Example\Sdk'));
        $value->enabled = true;

        $this->assertSame(['query', 'header', null], array_column($configuration->parameters->bindings, 'in'));
        $frozen = $configuration->parameters->bindings[0]['value'];
        $this->assertSame(SourceKind::Object, $frozen->get('object')->kind);
        $this->assertSame(SourceKind::Array, $frozen->get('list')->kind);
        $this->assertFalse($frozen->get('enabled')->value);
        $this->assertSame('', $configuration->parameters->bindings[1]['value']->value);
        $this->assertSame(SourceKind::Null, $configuration->parameters->bindings[2]['value']->kind);
        $this->assertSame(['application/merge-patch+json', 'application/json'], array_column($configuration->requestMedia, 'value'));
    }

    public function testExplicitParameterPolicyReplacesEarlierBindingsAndFreezesIndependently(): void
    {
        $mapping = ParameterMapping::make()->exclude('limit')->required('manager');
        $variant = OperationVariant::make('Watch')->fixedParameter('watch', false)
            ->parameters($mapping)->fixedParameter('watch', true);
        $package = $this->packageLayout('Example\Sdk');
        $frozen = $variant->freeze($package);
        $mapping->exclude('continue');

        $this->assertSame(['exclude', 'required', 'fixed'], array_column($frozen->parameters->bindings, 'action'));
        $this->assertSame(['limit', 'manager', 'watch'], array_column($frozen->parameters->bindings, 'name'));
        $this->assertTrue($frozen->parameters->bindings[2]['value']->value);
        $this->assertSame([], $variant->parameters(ParameterMapping::make())->freeze($package)->parameters->bindings);
    }

    #[DataProvider('invalidVariants')]
    public function testInvalidVariantsFailBeforeSourceLoading(OperationVariant $variant, string $reason): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($reason);
        $this->expectExceptionMessage($this->tempDir . '/sdk.php');

        $variant->freeze($this->packageLayout('Example\Sdk'));
    }

    /**
     * Supply invalid names, ambiguous fixed values and contradictory policies.
     */
    public static function invalidVariants(): iterable
    {
        yield 'invalid name' => [OperationVariant::make('Watch/Pods'), 'Invalid variant name'];
        yield 'reserved name' => [OperationVariant::make('class'), 'Invalid variant name'];
        yield 'magic constant name' => [OperationVariant::make('__cLaSs__'), 'Invalid variant name'];
        yield 'invalid location' => [OperationVariant::make('Watch')->fixedParameter('watch', true, 'body'), 'Invalid parameter location'];
        yield 'duplicate fixed parameter' => [OperationVariant::make('Watch')->fixedParameter('watch', true)->fixedParameter('watch', false), 'Duplicate parameter binding'];
        yield 'case insensitive header' => [OperationVariant::make('Watch')->fixedParameter('X-Mode', 'a', 'header')->fixedParameter('x-mode', 'b', 'header'), 'Duplicate parameter binding'];
        yield 'conflicting parameter actions' => [OperationVariant::make('Watch')->parameters(ParameterMapping::make()->exclude('watch')->required('watch')), 'Duplicate parameter binding'];
        yield 'invalid request media' => [OperationVariant::make('Watch')->requestMedia('*/json'), 'Variant media'];
        yield 'invalid response media' => [OperationVariant::make('Watch')->accept('application/json;stream="watch'), 'Variant media'];
        yield 'ordinary stream' => [OperationVariant::make('Watch')->response(ResponseMapping::make()->stream())->transport(Transport::Ordinary), 'ordinary transport'];
        yield 'ordinary json lines' => [OperationVariant::make('Watch')->response(ResponseMapping::make()->jsonLines())->transport(Transport::Ordinary), 'ordinary transport'];
    }
}
