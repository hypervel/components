<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition\ResponseMappingTest;

use DateTimeImmutable;
use Hypervel\Saloon\Http\Response;
use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;
use Hypervel\SdkGenerator\Definition\PackageLayout;
use Hypervel\SdkGenerator\Definition\ResponseMapping;
use Hypervel\SdkGenerator\Definition\ResponseMode;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\Tests\SdkGenerator\Fixtures\ExternalSdk\CustomResponse;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function array_column;

class ResponseMappingTest extends TestCase
{
    public function testFreezeRetainsSelectionOrderAndDetachesLiteralPathReferences(): void
    {
        $member = 'data.items';
        $path = ['payload', &$member, 0];
        $builder = ResponseMapping::make()->statuses('default', 201, '2XX', 200, '200')
            ->media('application/json;stream=watch', 'application/json', 'APPLICATION/JSON')
            ->servedAs('application/json;charset=utf-8', 'text/plain', 'APPLICATION/JSON;CHARSET=UTF-8')
            ->path($path)->type('string|int')->jsonLines();
        $configuration = $builder->freeze($this->packageLayout('Example\Sdk'));
        $member = 'changed';
        $builder->media('text/plain')->servedAs('text/plain')->type('string')->noContent();

        $this->assertSame(['200', '201', '2XX', 'default'], $configuration->statuses);
        $this->assertSame(['application/json;stream=watch', 'application/json'], array_column($configuration->media, 'value'));
        $this->assertSame(['payload', 'data.items', 0], $configuration->path);
        $this->assertSame('int|string', $configuration->type);
        $this->assertSame(ResponseMode::JsonLines, $configuration->mode);
        $this->assertNull($configuration->responseClass);
        $this->assertSame(['application/json;charset=utf-8', 'text/plain'], array_column($configuration->servedAs, 'value'));
        $this->assertSame($configuration->servedAs, $configuration->withMedia([])->servedAs);
        $this->assertSame($configuration->servedAs, $configuration->withMode(ResponseMode::Stream)->servedAs);
    }

    public function testDefaultsAndDotNotationKeepTheRootDistinctFromAnEmptyMember(): void
    {
        $package = $this->packageLayout('Example\Sdk');
        $default = ResponseMapping::make()->freeze($package);
        $dots = ResponseMapping::make()->path('data.items')->freeze($package);
        $empty = ResponseMapping::make()->path('')->freeze($package);

        $this->assertSame([], $default->statuses);
        $this->assertSame([], $default->media);
        $this->assertSame([], $default->servedAs);
        $this->assertSame([], ResponseMapping::make()->servedAs('text/plain')->servedAs()->freeze($package)->servedAs);
        $this->assertSame([], $default->path);
        $this->assertSame(ResponseMode::Automatic, $default->mode);
        $this->assertSame(['data', 'items'], $dots->path);
        $this->assertSame([''], $empty->path);
    }

    public function testResponseTypesUseTheExistingExternalMappingContract(): void
    {
        $configuration = ResponseMapping::make()->type(ExternalType::make(DateTimeImmutable::class)
            ->hydrateUsing(DateTimeImmutable::class, 'createFromTimestamp')->serializeUsing('getTimestamp'))
            ->freeze($this->packageLayout('Example\Sdk'));

        $this->assertInstanceOf(ExternalTypeMapping::class, $configuration->type);
        $this->assertSame(DateTimeImmutable::class, $configuration->type->class);
    }

    public function testCustomResponsesUseTheExistingSaloonSubclassHook(): void
    {
        $package = PackageLayout::fromDefinition(
            __DIR__ . '/../Fixtures/ExternalSdk/sdk.php',
            'Hypervel\Tests\SdkGenerator\Fixtures\ExternalSdk',
            'generated',
            $this->files,
        );
        $configuration = ResponseMapping::make()->response(CustomResponse::class)->stream()
            ->freeze($package);

        $this->assertSame(CustomResponse::class, $configuration->responseClass);
        $this->assertSame(ResponseMode::Stream, $configuration->mode);
        $this->assertSame([], $configuration->path);
    }

    #[DataProvider('invalidPolicies')]
    public function testInvalidResponsePoliciesFailDuringFreezing(ResponseMapping $mapping, string $reason): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($reason);
        $this->expectExceptionMessage($this->tempDir . '/sdk.php');

        $mapping->freeze($this->packageLayout('Example\Sdk'));
    }

    /**
     * Supply contradictory policies and invalid public response contracts.
     */
    public static function invalidPolicies(): iterable
    {
        yield 'invalid status' => [ResponseMapping::make()->statuses(600), 'Invalid response status'];
        yield 'invalid range' => [ResponseMapping::make()->statuses('2xx'), 'Invalid response status'];
        yield 'invalid media' => [ResponseMapping::make()->media('application/json;stream="watch'), 'Response media'];
        yield 'invalid served type' => [ResponseMapping::make()->servedAs('application'), 'Response Content-Type'];
        yield 'served range' => [ResponseMapping::make()->servedAs('text/plain', 'application/*'), 'requires a concrete Content-Type'];
        yield 'associative path' => [ResponseMapping::make()->path(['name' => 'items']), 'list of literal segments'];
        yield 'invalid path segment' => [ResponseMapping::make()->path([false]), 'integers or strings'];
        yield 'stream path' => [ResponseMapping::make()->stream()->path('items'), 'cannot have a decoded path or type'];
        yield 'stream type' => [ResponseMapping::make()->stream()->type('string'), 'cannot have a decoded path or type'];
        yield 'no content type' => [ResponseMapping::make()->noContent()->type('null'), 'cannot have a decoded path or type'];
        yield 'one-way type' => [ResponseMapping::make()->type(DateTimeImmutable::class), 'bidirectional ExternalType'];
        yield 'missing response' => [ResponseMapping::make()->response('MissingResponse'), 'Cannot resolve response class'];
        yield 'unrelated response' => [ResponseMapping::make()->response(stdClass::class), 'concrete Saloon Response subclass'];
        yield 'abstract response' => [ResponseMapping::make()->response(AbstractResponse::class), 'concrete Saloon Response subclass'];
        yield 'external response' => [ResponseMapping::make()->response(CustomResponse::class), 'handwritten src directory'];
    }
}

/** @extends Response<mixed> */
abstract class AbstractResponse extends Response
{
}
