<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation\Artifacts;

use GuzzleHttp\Psr7\Utils;
use Hypervel\Data\Data;
use Hypervel\Data\Optional;
use Hypervel\Saloon\Data\MultipartValue;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\Artifacts\DataGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\EnumGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\FormGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\ParameterGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\WireGenerator;
use Hypervel\SdkGenerator\Generation\ExtensionMerger;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\Generation\ModelCompiler;
use Hypervel\SdkGenerator\Generation\NameResolver;
use Hypervel\SdkGenerator\Generation\PhpTypeResolver;
use Hypervel\SdkGenerator\Generation\ScalarConversionResolver;
use Hypervel\SdkGenerator\Generation\SchemaClassRegistry;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\SdkGenerator\Rendering\PhpRenderer;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Tests\SdkGenerator\TestCase;
use InvalidArgumentException;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

use function array_column;
use function array_map;
use function array_push;
use function dirname;
use function hash;
use function preg_match_all;
use function strrpos;
use function substr;

class FormGeneratorTest extends TestCase
{
    #[DataProvider('arrayNaming')]
    public function testUrlEncodedFormsPreserveRepeatedFieldsJsonAndExplicitNull(bool $bracketedArrays): void
    {
        $class = $this->generate($this->document([
            'type' => 'object', 'properties' => [
                'count' => ['type' => 'integer'],
                'label' => ['type' => ['string', 'null']],
                'metadata' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
            ], 'required' => ['count'], 'additionalProperties' => false,
        ], 'application/x-www-form-urlencoded'), $bracketedArrays);
        $form = new $class(count: 0, label: null, metadata: ['200' => 'a b'], tags: ['a b', 'x&y']);

        $this->assertInstanceOf(Data::class, $form);
        $name = $bracketedArrays ? 'tags%5B%5D' : 'tags';
        $this->assertSame("count=0&label=&metadata=%7B%22200%22%3A%22a+b%22%7D&{$name}=a+b&{$name}=x%26y", $form->toQuery());
        $this->assertSame('count=0', (new $class(count: 0))->toQuery());
        $this->assertInstanceOf(Optional::class, (new $class(count: 0))->tags);
    }

    #[DataProvider('arrayNaming')]
    public function testMultipartUploadsRetainBytesAndCallerOwnedTransferHeaders(bool $bracketedArrays): void
    {
        $class = $this->generate($this->document([
            'type' => 'object', 'properties' => [
                'encoded' => ['type' => 'string', 'contentEncoding' => 'base64'],
                'files' => ['type' => 'array', 'items' => ['$ref' => 'unused.json']],
                'metadata' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]],
            ], 'additionalProperties' => false,
        ], 'multipart/form-data', [
            'files' => ['contentType' => 'image/png', 'headers' => ['X-Checksum' => ['required' => true, 'schema' => ['type' => 'string']]]],
        ]), $bracketedArrays);
        $stream = Utils::streamFor('image bytes');
        $filesName = $bracketedArrays ? 'files[]' : 'files';
        $metadataName = $bracketedArrays ? 'metadata[]' : 'metadata';
        $carrier = new MultipartValue($filesName, $stream, 'image.png', ['x-checksum' => 'carrier', 'Content-Type' => 'image/jpeg']);
        $form = new $class(encoded: 'aGVsbG8=', files: [$carrier, 'second'], filesHeaders: ['X-Checksum' => 'field'], metadata: [['id' => 0], ['id' => 1]]);
        $parts = $form->toParts();

        $this->assertSame(['encoded', $filesName, $filesName, $metadataName, $metadataName], array_column($parts, 'name'));
        $this->assertSame('aGVsbG8=', $parts[0]->value);
        $this->assertSame(['content-type' => 'application/octet-stream'], $parts[0]->headers);
        $this->assertSame($stream, $parts[1]->value);
        $this->assertSame(0, $stream->tell());
        $this->assertSame('image.png', $parts[1]->filename);
        $this->assertSame(['content-type' => 'image/jpeg', 'x-checksum' => 'carrier'], $parts[1]->headers);
        $this->assertSame(['content-type' => 'image/png', 'x-checksum' => 'field'], $parts[2]->headers);
        $this->assertSame('{"id":0}', $parts[3]->value);
        $this->assertSame('{"id":1}', $parts[4]->value);

        $form->encoded = new MultipartValue('encoded', 'aGVsbG8=', headers: ['Content-Transfer-Encoding' => 'base64']);
        $this->assertSame('base64', $form->toParts()[0]->headers['content-transfer-encoding']);
        $this->assertSame([], (new $class(files: []))->toParts());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing required multipart header [X-Checksum] at [/files/0]');
        (new $class(files: ['bytes']))->toParts();
    }

    /**
     * Exercise standard and opt-in repeated field names through the same carriers.
     */
    public static function arrayNaming(): iterable
    {
        yield 'standard' => [false];
        yield 'bracketed' => [true];
    }

    public function testMultipartDocumentationFollowsRequiredFieldsBeforeOptionalHeaders(): void
    {
        $class = $this->generate($this->document([
            'type' => 'object', 'properties' => [
                'attachment' => ['type' => 'string', 'format' => 'binary', 'description' => 'The original file bytes.'],
                'label' => ['type' => 'string', 'description' => 'The upload label.'],
            ], 'required' => ['label'], 'additionalProperties' => false,
        ], 'multipart/form-data', [
            'attachment' => ['headers' => ['X-Checksum' => ['description' => "The file digest.\nKeep its original spelling.", 'schema' => ['type' => 'string']]]],
        ]));
        $constructor = new ReflectionMethod($class, '__construct');
        $this->assertSame(['label', 'attachment', 'attachmentHeaders'], array_map(static fn ($parameter) => $parameter->getName(), $constructor->getParameters()));
        preg_match_all('/@param[^\n]*\$(\w+)/', $constructor->getDocComment(), $documented);
        $this->assertSame(['label', 'attachment', 'attachmentHeaders'], $documented[1]);
        $this->assertStringContainsString("The file digest.\n     * Keep its original spelling.", $constructor->getDocComment());
        $this->assertSame(['label'], array_column((new $class('Evidence'))->toParts(), 'name'));
    }

    public function testStyleFormsKeepMultipartValuesUnescaped(): void
    {
        $class = $this->generate($this->document([
            'type' => 'object', 'properties' => [
                'colors' => ['type' => 'array', 'items' => ['type' => 'string']],
                'filter' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            ], 'additionalProperties' => false,
        ], 'multipart/form-data', ['colors' => ['explode' => true], 'filter' => ['style' => 'deepObject', 'explode' => true]]));
        $parts = (new $class(colors: ['a&b', 'c=d'], filter: ['a/b' => '# &']))->toParts();

        $this->assertSame(['colors', 'colors', 'filter[a/b]'], array_column($parts, 'name'));
        $this->assertSame(['a&b', 'c=d', '# &'], array_column($parts, 'value'));
        $this->assertSame([[], [], []], array_column($parts, 'headers'));
    }

    public function testRackFormsLeadRowsWithRequiredScalarsAndPreserveExplicitEncodings(): void
    {
        $document = $this->document([
            'type' => 'object', 'properties' => [
                'avatar' => ['type' => 'string', 'format' => 'binary'],
                'json' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]],
                'rows' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Row']],
                'topics' => ['type' => 'array', 'items' => ['type' => 'string']],
            ], 'additionalProperties' => true,
        ], 'multipart/form-data', ['avatar' => ['contentType' => 'image/png'], 'json' => ['contentType' => 'application/json']]);
        $document['openapi'] = '3.0.3';
        $document['components']['schemas'] = [
            'Row' => ['type' => 'object', 'properties' => [
                'a' => ['type' => 'string'],
                'children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Child']],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'zz_key' => ['type' => 'string', 'nullable' => true],
            ], 'required' => ['zz_key']],
            'Child' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'integer'], 'label' => ['type' => 'string'],
            ], 'required' => ['id']],
        ];
        $class = $this->generate($document, rackForms: true);
        $namespace = substr($class, 0, strrpos($class, '\\'));
        $row = $namespace . '\RowInput';
        $child = $namespace . '\ChildInput';
        $stream = Utils::streamFor('image bytes');
        $form = new $class(avatar: new MultipartValue('avatar', $stream, 'photo.png'), json: [['id' => 1]], rows: [
            new $row(zzKey: null, a: 'first', tags: [], children: [new $child(id: 1, label: 'one'), new $child(id: 2)]),
            new $row(zzKey: 'second', tags: ['x', 'y'], additionalProperties: ['extra' => (object) ['enabled' => false]]),
        ], topics: [], additionalFields: ['settings' => (object) ['active' => true]]);
        $parts = $form->toParts();

        $this->assertSame([
            'avatar', 'json', 'rows[][zz_key]', 'rows[][a]',
            'rows[][children][][id]', 'rows[][children][][label]', 'rows[][children][][id]',
            'rows[][tags]', 'rows[][zz_key]', 'rows[][tags][]', 'rows[][tags][]', 'rows[][extra][enabled]', 'topics', 'settings[active]',
        ], array_column($parts, 'name'));
        $this->assertSame([$stream, '{"id":1}', '', 'first', '1', 'one', '2', '', 'second', 'x', 'y', 'false', '', 'true'], array_column($parts, 'value'));
        $this->assertSame('photo.png', $parts[0]->filename);
        $this->assertSame(0, $stream->tell());
        $this->assertSame(['content-type' => 'application/json'], $parts[1]->headers);
    }

    public function testRackUrlEncodedFormsEscapeBracketedNamesAndValuesOnce(): void
    {
        $class = $this->generate($this->document([
            'type' => 'object', 'properties' => [
                'filter' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                'topics' => ['type' => 'array', 'items' => ['type' => 'string']],
            ], 'additionalProperties' => false,
        ], 'application/x-www-form-urlencoded'), rackForms: true);

        $this->assertSame('filter%5Bname%5D=a%26b+%25&topics=', (new $class(filter: ['name' => 'a&b %'], topics: []))->toQuery());
    }

    #[DataProvider('unsupportedRackSchemas')]
    public function testRackFormsRejectStaticallyUnrepresentableShapes(array $schema): void
    {
        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('/properties/value');

        $this->generate($this->document([
            'type' => 'object', 'properties' => ['value' => $schema], 'additionalProperties' => false,
        ], 'multipart/form-data'), rackForms: true);
    }

    /**
     * Cover shapes without a lossless Rack field representation.
     */
    public static function unsupportedRackSchemas(): iterable
    {
        yield 'row without required scalar' => [['type' => 'array', 'items' => [
            'type' => 'object', 'properties' => ['tags' => ['type' => 'array', 'items' => ['type' => 'string']]], 'required' => ['tags'],
        ]]];
        yield 'nested lists' => [['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'string']]]];
        yield 'nested file' => [['type' => 'object', 'properties' => ['file' => ['type' => 'string', 'format' => 'binary']]]];
        yield 'rows without a common lead' => [['type' => 'array', 'prefixItems' => [
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a']],
            ['type' => 'object', 'properties' => ['b' => ['type' => 'string']], 'required' => ['b']],
        ], 'items' => ['type' => 'string']]];
    }

    public function testAdditionalFieldsKeepPresenceAndDoNotReplaceExcludedNames(): void
    {
        $class = $this->generate($this->document([
            'type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'readOnly' => true]],
            'required' => ['id', 'count'], 'additionalProperties' => ['type' => 'integer'],
        ], 'application/x-www-form-urlencoded'));

        $this->assertSame('count=0', (new $class(additionalFields: ['count' => 0]))->toQuery());

        try {
            (new $class)->toQuery('/body');
            $this->fail('Missing required additional fields must fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('[/body/count]', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('excluded name at [/id]');
        (new $class(additionalFields: ['count' => 0, 'id' => 1]))->toQuery();
    }

    public function testRawRepeatedValuesFailAtTheirItemPointer(): void
    {
        $class = $this->generate($this->document([
            'type' => 'object', 'properties' => ['files' => ['type' => 'array', 'items' => (object) []]],
            'additionalProperties' => false,
        ], 'multipart/form-data'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[/body/files/1]');
        (new $class(files: ['valid', new Optional]))->toParts('/body');
    }

    #[DataProvider('rawFormMedia')]
    public function testAdditionalRawListsValidateTheirContainerAndKeepDynamicNames(string $media, string $method, bool $bracketedArrays): void
    {
        $class = $this->generate($this->document([
            'type' => 'object',
            'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string', 'contentEncoding' => 'base64']],
        ], $media), $bracketedArrays);
        $result = (new $class(additionalFields: ['images' => ['one', 'two']]))->{$method}();

        if ($method === 'toParts') {
            $name = $bracketedArrays ? 'images[]' : 'images';
            $this->assertSame([$name, $name], array_column($result, 'name'));
            $this->assertSame(['one', 'two'], array_column($result, 'value'));
        } else {
            $name = $bracketedArrays ? 'images%5B%5D' : 'images';
            $this->assertSame("{$name}=one&{$name}=two", $result);
        }

        try {
            (new $class(additionalFields: ['images' => ['valid', new Optional]]))->{$method}('/body');
            $this->fail('Invalid repeated raw values must fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Expected an encoded form value at [/body/images/1].', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected a list of form values at [/images]');
        (new $class(additionalFields: ['images' => 'not a list']))->{$method}();
    }

    /**
     * Cover both raw form carriers through their public encoding methods.
     */
    public static function rawFormMedia(): iterable
    {
        yield 'multipart' => ['multipart/form-data', 'toParts', false];
        yield 'urlencoded' => ['application/x-www-form-urlencoded', 'toQuery', false];
        yield 'bracketed multipart' => ['multipart/form-data', 'toParts', true];
        yield 'bracketed urlencoded' => ['application/x-www-form-urlencoded', 'toQuery', true];
    }

    public function testSwaggerFormsUseTheirInlineCollectionFormatsAndRawStrings(): void
    {
        $class = $this->generate([
            'swagger' => '2.0', 'info' => ['title' => 'Forms', 'version' => '1'],
            'paths' => ['/upload' => ['post' => ['operationId' => 'upload',
                'consumes' => ['application/x-www-form-urlencoded'],
                'parameters' => [
                    ['name' => 'file', 'in' => 'formData', 'type' => 'file', 'required' => true],
                    ['name' => 'ids', 'in' => 'formData', 'type' => 'array', 'items' => ['type' => 'integer'], 'collectionFormat' => 'multi'],
                    ['name' => 'tags', 'in' => 'formData', 'type' => 'array', 'items' => ['type' => 'string'], 'collectionFormat' => 'tsv'],
                ], 'responses' => ['204' => ['description' => 'Uploaded']],
            ]]],
        ]);

        $this->assertSame('file=a%2Bb&ids=0&ids=1&tags=a+b%09c', (new $class(file: 'a+b', ids: [0, 1], tags: ['a b', 'c']))->toQuery());
    }

    /**
     * Describe one form while leaving field encoding explicit in each test.
     */
    private function document(array $schema, string $media, array $encoding = []): array
    {
        return [
            'openapi' => '3.1.2', 'info' => ['title' => 'Forms', 'version' => '1'],
            'paths' => ['/upload' => ['post' => ['operationId' => 'upload',
                'requestBody' => ['content' => [$media => ['schema' => $schema, 'encoding' => (object) $encoding]]],
                'responses' => ['204' => ['description' => 'Uploaded']],
            ]]],
        ];
    }

    /**
     * Execute generated form and conversion artifacts without an application container.
     *
     * @return class-string<Data>
     */
    private function generate(array $document, bool $bracketedArrays = false, bool $rackForms = false): string
    {
        $namespace = __NAMESPACE__ . '\Generated' . hash('xxh128', $this->nameWithDataSet());
        $layout = $this->packageLayout($namespace);
        $this->writeDocument('api.json', $document);
        $definition = SdkDefinition::make('api.json', $namespace)->bracketedArrays($bracketedArrays)->rackForms($rackForms)->freeze($layout->definition, $this->files);
        $policies = new TypeSelector($definition->types);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($definition, $policies);
        $policies->validate();
        $names = new NameResolver($definition->naming);
        $scalars = new ScalarConversionResolver;
        $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);
        $context = new GenerationContext($model, $names, $classes, new PhpTypeResolver($model, $classes, $scalars));
        $data = new DataGenerator($context);
        $forms = new FormGenerator($context);
        $enums = new EnumGenerator($names);
        $artifacts = [];

        foreach ($classes->all() as $class) {
            $artifacts[] = $class->kind === ArtifactKind::Enum
                ? $enums->generate($class->className, $class->path, $class->node->enum, $class->primary, $class->documentation->description, $class->documentation->deprecated)
                : $data->generate($class);
        }

        foreach ($classes->forms() as $form) {
            $artifacts[] = $forms->generate($form);
        }

        $source = $model->sources['default']->entry->node;
        $parameters = (new ParameterGenerator($definition->bracketedArrays))->generate($namespace, $source, ...$forms->parameterHelpers());

        if ($parameters !== null) {
            $artifacts[] = $parameters;
        }

        array_push($artifacts, ...(new WireGenerator)->generate($namespace, $source, ...$data->helpers(), ...$forms->helpers()));
        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());

        foreach ($artifacts as $artifact) {
            $path = $this->tempDir . '/' . $artifact->path();
            $this->files->ensureDirectoryExists(dirname($path));
            $this->files->put($path, $renderer->render($artifact));
            require $path;
        }

        return $classes->forms()[0]->className;
    }
}
