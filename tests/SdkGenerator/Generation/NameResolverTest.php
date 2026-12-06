<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Definition\Naming;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\ResourcePath;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\NameResolver;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\PathItem;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_reverse;

class NameResolverTest extends TestCase
{
    #[DataProvider('defaultNames')]
    public function testNormalizesNamesWithoutChangingSourceKeys(string $name, NameKind $kind, string $expected): void
    {
        $source = $this->source();
        $resolver = $this->resolver(new Naming);

        $this->assertSame($expected, $resolver->resolve($name, $kind, $source));
        $this->assertSame('/components/schemas/Value', $source->location->pointer);
    }

    /**
     * Cover casing, literal separators, numeric names and PHP name restrictions.
     */
    public static function defaultNames(): iterable
    {
        yield ['getHTTPResponse', NameKind::Operation, 'GetHttpResponse'];
        yield ['listServerGPUs', NameKind::Operation, 'ListServerGpus'];
        yield ['listZoneVLANs', NameKind::Operation, 'ListZoneVlans'];
        yield ['GPUsAvailable', NameKind::Schema, 'GpusAvailable'];
        yield ['GPUs_by_zone', NameKind::Property, 'gpusByZone'];
        yield ['HTTPServer', NameKind::Schema, 'HttpServer'];
        yield ['MySQLDatabase', NameKind::Schema, 'MySqlDatabase'];
        yield ['API-key_ID', NameKind::Property, 'apiKeyId'];
        yield ['io.k8s.api.apps.v1.Deployment', NameKind::Schema, 'IoK8sApiAppsV1Deployment'];
        yield ['display.name/label', NameKind::Property, 'displayNameLabel'];
        yield ['200', NameKind::EnumCase, 'Value200'];
        yield ['-1', NameKind::EnumCase, 'Negative1'];
        yield ["won't_fix", NameKind::EnumCase, 'WontFix'];
        yield ["won\u{2019}t_fix", NameKind::EnumCase, 'WontFix'];
        yield ["'fixed' status", NameKind::Schema, 'FixedStatus'];
        yield ['1', NameKind::EnumCase, 'Value1'];
        yield ['', NameKind::Property, 'value'];
        yield ['{}', NameKind::Schema, 'Value'];
        yield ['class', NameKind::Schema, 'ClassValue'];
        yield ['class', NameKind::Property, 'class'];
        yield ['default', NameKind::Parameter, 'default'];
        yield ['this', NameKind::Parameter, 'thisValue'];
        yield ['__CLASS__', NameKind::EnumCase, 'ClassValue'];
        yield ['default', NameKind::EnumCase, 'Default'];
        yield ['null', NameKind::EnumCase, 'Null'];
        yield ['function', NameKind::EnumCase, 'Function'];
        yield ['getHTTPResponse', NameKind::Method, 'getHttpResponse'];
        yield ['list', NameKind::Method, 'list'];
        yield ['OAuth client', NameKind::ClassName, 'OAuthClient'];
        yield ['read:resources', NameKind::Constant, 'READ_RESOURCES'];
        yield ['class', NameKind::Constant, 'CLASS_VALUE'];
        yield ["caf\u{e9} name", NameKind::Property, "caf\u{e9}Name"];
    }

    public function testExactNamesSkipTheCallbackAndQualifiedRulesWinRegardlessOfOrder(): void
    {
        foreach ([false, true] as $reverse) {
            $calls = [];
            $naming = new Naming;
            $rules = [[null, 'SharedValue'], ['one', 'FirstValue']];

            foreach ($reverse ? array_reverse($rules) : $rules as [$source, $name]) {
                $naming->schema('Value', $name, $source);
            }

            $naming->resolveUsing(static function (string $name, NameKind $kind, SourceNode $source) use (&$calls): ?string {
                $calls[] = [$name, $kind, $source];

                return null;
            });
            $resolver = $this->resolver($naming);
            $first = $this->source('one');

            $this->assertSame('FirstValue', $resolver->schema('Value', $first));
            $resolver->validate();
            $this->assertSame('SharedValue', $resolver->schema('Value', $this->source('two')));
            $this->assertSame('Inline', $resolver->schema('Inline', $first));
            $this->assertSame([['Inline', NameKind::Schema, $first]], $calls);
        }
    }

    public function testResourcePathsAndPropertyNamesUseExactLiteralIdentity(): void
    {
        $resolver = $this->resolver((new Naming)
            ->resource('Apps/V1', 'LiteralResource')
            ->resource(ResourcePath::make('Apps', 'V1'), 'VersionResource')
            ->property('Value', 'display.name', 'label')
            ->property('Value', '', 'empty'));
        $source = $this->source();

        $this->assertSame('LiteralResource', $resolver->resource(ResourcePath::make('Apps/V1'), $source));
        $this->assertSame('VersionResource', $resolver->resource(ResourcePath::make('Apps', 'V1'), $source));
        $this->assertSame('PodsResource', $resolver->resource(ResourcePath::make('Apps', 'V1', 'Pods'), $source));
        $this->assertSame('label', $resolver->property('Value', 'display.name', $source));
        $this->assertSame('empty', $resolver->property('Value', '', $source));
        $this->assertSame('displayName', $resolver->property('Other', 'display.name', $source));
        $resolver->validate();
    }

    public function testOperationOverridesPreferNarrowerOccurrencesWithoutRegistrationOrder(): void
    {
        $rules = [
            [null, null, null, 'SharedRequest'],
            ['one', null, null, 'SourceRequest'],
            [null, '/items', 'GET', 'RouteRequest'],
            ['one', '/items', 'GET', 'ExactRequest'],
        ];

        foreach ([$rules, array_reverse($rules)] as $ordered) {
            $naming = new Naming;

            foreach ($ordered as [$source, $path, $method, $name]) {
                $naming->operation('getItems', $name, $source, $path, $method);
            }

            $resolver = $this->resolver($naming);
            $this->assertSame('ExactRequest', $resolver->operation($this->operation()));
            $resolver->validate();
            $this->assertSame('SourceRequest', $resolver->operation($this->operation(path: '/other')));
            $this->assertSame('RouteRequest', $resolver->operation($this->operation(source: 'two')));
            $this->assertSame('SharedRequest', $resolver->operation($this->operation(source: 'two', path: '/other')));
        }
    }

    public function testConflictingIncomparableNamingScopesNeedAnExplicitResolution(): void
    {
        $resolver = $this->resolver((new Naming)
            ->operation('getItems', 'SourceRequest', source: 'one')
            ->operation('getItems', 'RouteRequest', path: '/items'));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Conflicting operation naming rules');
        $resolver->operation($this->operation());
    }

    public function testEquivalentOverlappingNamesAreNotConflicts(): void
    {
        $resolver = $this->resolver((new Naming)
            ->operation('getItems', 'ItemsRequest', source: 'one')
            ->operation('getItems', 'ItemsRequest', path: '/items'));

        $this->assertSame('ItemsRequest', $resolver->operation($this->operation()));
        $resolver->validate();
    }

    #[DataProvider('staleRules')]
    public function testUnusedRulesReportTheirKindAndAvailableNames(Naming $naming, string $kind): void
    {
        $resolver = $this->resolver($naming);
        $source = $this->source();
        $resolver->schema('Value', $source);
        $resolver->operation($this->operation());
        $resolver->resource(ResourcePath::make('Items'), $source);
        $resolver->property('Value', 'name', $source);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage("{$kind} naming rule");
        $this->expectExceptionMessage('Available names:');
        $resolver->validate();
    }

    /**
     * Cover unused semantic names and source or occurrence qualifications.
     */
    public static function staleRules(): iterable
    {
        yield [(new Naming)->schema('Missing', 'Renamed'), 'schema'];
        yield [(new Naming)->schema('Value', 'Renamed', source: 'two'), 'schema'];
        yield [(new Naming)->operation('getItems', 'Renamed', method: 'POST'), 'operation'];
        yield [(new Naming)->resource(ResourcePath::make('Apps', 'Items'), 'Renamed'), 'resource'];
        yield [(new Naming)->property('Value', 'missing', 'renamed'), 'property'];
    }

    #[DataProvider('invalidCallbackNames')]
    public function testCallbackOutputIsValidatedInsteadOfRenormalized(string $name, NameKind $kind): void
    {
        $resolver = $this->resolver((new Naming)->resolveUsing(static fn (): string => $name));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('from the naming callback');
        $resolver->resolve('Value', $kind, $this->source());
    }

    /**
     * Reject identifiers that cannot be emitted in the requested PHP position.
     */
    public static function invalidCallbackNames(): iterable
    {
        yield ['', NameKind::Schema];
        yield ['A\B', NameKind::Schema];
        yield ['2xx', NameKind::EnumCase];
        yield ['class', NameKind::Operation];
        yield ['this', NameKind::Property];
    }

    /**
     * Freeze real naming policies with two available source keys.
     */
    private function resolver(Naming $naming): NameResolver
    {
        $this->writeDocument('api.json', (object) []);
        $definition = $this->tempDir . '/sdk.php';
        $sources = [];

        foreach (['one', 'two'] as $source) {
            $sources[$source] = OpenApiSource::file('api.json')->key($source)->freeze($definition);
        }

        return new NameResolver($naming->freeze($definition, $sources));
    }

    /**
     * Supply provenance independently of the PHP name being resolved.
     */
    private function source(string $source = 'one'): SourceNode
    {
        return SourceNode::from((object) [], new SourcePointer('/sdk.php', $source, '/api.json', '/components/schemas/Value'));
    }

    /**
     * Describe a reused operation identifier at one exposed route.
     */
    private function operation(string $source = 'one', string $path = '/items'): OperationMetadata
    {
        $node = $this->source($source);
        $target = new SourceTarget($node, (new SourceAddress('/api.json'))->child('paths')->child($path)->child('get'));

        return new OperationMetadata($source, $path, 'GET', 'getItems', [], false, [], $target, $target, new PathItem($target, []));
    }
}
