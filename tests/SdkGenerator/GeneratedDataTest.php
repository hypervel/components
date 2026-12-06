<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Data\DataServiceProvider;
use Hypervel\Data\Optional;
use Hypervel\Filesystem\Filesystem;
use Hypervel\SdkGenerator\Output\Manifest;
use Hypervel\SdkGenerator\Rendering\PhpRenderer;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\FirstInput;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\NodeData;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\NodeInput;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\PayloadData;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\PayloadInput;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Enums\ExpirationReset;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Enums\Priority;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Enums\State;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Identifier;
use Hypervel\Tests\SdkGenerator\Fixtures\BuildAnalysedSdk;
use PhpParser\Node;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Property;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use ReflectionClass;
use SensitiveParameter;
use stdClass;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function dirname;
use function get_object_vars;
use function hash;
use function property_exists;
use function sort;

class GeneratedDataTest extends TestCase
{
    /**
     * Boot Data only for its application-facing factory and transformation APIs.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [DataServiceProvider::class];
    }

    public function testCommittedModelsMatchFreshGeneration(): void
    {
        $files = new Filesystem;
        $root = dirname(__DIR__, 2) . '/types/SdkGenerator/AnalysedSdk/generated';
        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());
        $paths = [Manifest::FILE];
        $hashes = [];
        ['model' => $model, 'artifacts' => $artifacts] = (new BuildAnalysedSdk)->build();

        foreach ($artifacts as $artifact) {
            $paths[] = $artifact->path();
            $code = $renderer->render($artifact);
            $hashes[$artifact->path()] = hash('xxh128', $code);
            $this->assertSame($files->get($root . '/' . $artifact->path()), $code, $artifact->path());
        }

        $manifest = Manifest::fromModel($model, hash('xxh128', $files->get($model->definition->package->definition)), $hashes);
        $this->assertSame($files->get($root . '/' . Manifest::FILE), $manifest->json());
        $committed = array_map(static fn ($file): string => $file->getRelativePathname(), $files->allFiles($root, hidden: true));
        sort($paths, SORT_STRING);
        sort($committed, SORT_STRING);
        $this->assertSame($paths, $committed);
    }

    public function testGeneratedSignaturesUseImportedClassNames(): void
    {
        $files = new Filesystem;
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $qualified = [];

        foreach ($files->allFiles(dirname(__DIR__, 2) . '/types/SdkGenerator/AnalysedSdk/generated') as $file) {
            $members = $finder->find($parser->parse($file->getContents()), static fn (Node $node): bool => $node instanceof Param || $node instanceof ClassMethod || $node instanceof Property);

            foreach ($members as $member) {
                $type = $member instanceof ClassMethod ? $member->returnType : $member->type;

                foreach ($finder->findInstanceOf($type === null ? [] : [$type], FullyQualified::class) as $name) {
                    $qualified[] = $file->getRelativePathname() . ':' . $name->getStartLine() . ' ' . $name->toString();
                }
            }
        }

        $this->assertSame([], $qualified);
    }

    public function testWireSerializationIgnoresApplicationPresentationAndRetainsJsonKinds(): void
    {
        config(['data.date_format' => 'Y']);
        $input = new PayloadInput(
            byName: [0 => new NodeInput('mapped')],
            children: [new NodeInput('child'), null],
            choice: new FirstInput(kind: 'First', first: 'chosen'),
            createdAt: new CarbonImmutable('2026-09-20T10:11:12.123456+02:30'),
            id: new Identifier('provider-id'),
            extra: (object) [],
            note: null,
            priority: Priority::Value1,
            scalar: 0,
            state: State::Ready,
            additionalProperties: ['0' => false],
        );
        $this->assertInstanceOf(Optional::class, $input->secret);
        $this->assertSame(['id'], array_keys($input->only('id')->toArray()));
        $wire = $input->toWire();

        $this->assertSame('provider-id', $wire->id);
        $this->assertSame('2026-09-20T10:11:12.123456+02:30', $wire->created_at);
        $this->assertInstanceOf(stdClass::class, $wire->{'by.name'});
        $this->assertInstanceOf(stdClass::class, $wire->extra);
        $this->assertSame('mapped', $wire->{'by.name'}->{'0'}->name);
        $this->assertSame('child', $wire->children[0]->name);
        $this->assertNull($wire->children[1]);
        $this->assertNull($wire->note);
        $this->assertFalse($wire->{'0'});
        $this->assertSame(0, $wire->scalar);
        $this->assertSame(1, $wire->priority);
        $this->assertSame('ready', $wire->state);
        $this->assertFalse(property_exists($wire, 'secret'));

        $response = PayloadData::fromWire(get_object_vars($wire), '/payload');
        $this->assertSame('provider-id', $response->id->value);
        $this->assertInstanceOf(NodeData::class, $response->children[0]);
        $this->assertSame(State::Ready, $response->state);
        $this->assertSame(Priority::Value1, $response->priority);
        $this->assertSame('2026-09-20T10:11:12.123456+02:30', $response->createdAt->format('Y-m-d\TH:i:s.uP'));

        $wire->state = 'future-state';
        $this->assertSame('future-state', PayloadData::fromWire(get_object_vars($wire), '/payload')->state);
    }

    public function testScalarOrObjectValuesRetainTheirTypesInBothDirections(): void
    {
        $input = new PayloadInput(
            byName: [],
            children: [],
            choice: new FirstInput(kind: 'First', first: 'chosen'),
            createdAt: new CarbonImmutable('2026-09-22T00:00:00Z'),
            id: new Identifier('id'),
        );
        $this->assertInstanceOf(Optional::class, $input->template);
        $this->assertFalse(property_exists($input->toWire(), 'template'));

        foreach (['template-id', new NodeInput('inline')] as $template) {
            $input->template = $template;
            $input->nullableTemplate = $template;
            $wire = $input->toWire();
            $output = PayloadData::fromWire(get_object_vars($wire), '/payload');

            if ($template instanceof NodeInput) {
                $this->assertInstanceOf(stdClass::class, $wire->template);
                $this->assertSame('inline', $wire->template->name);
                $this->assertSame('inline', $wire->nullable_template->name);
                $this->assertInstanceOf(NodeData::class, $output->template);
                $this->assertSame('inline', $output->template->name);
                $this->assertSame('inline', $output->nullableTemplate->name);
            } else {
                $this->assertSame($template, $wire->template);
                $this->assertSame($template, $wire->nullable_template);
                $this->assertSame($template, $output->template);
                $this->assertSame($template, $output->nullableTemplate);
            }
        }

        $input->nullableTemplate = null;
        $wire = $input->toWire();
        $this->assertNull($wire->nullable_template);
        $this->assertNull(PayloadData::fromWire(get_object_vars($wire), '/payload')->nullableTemplate);
    }

    public function testNullableDateAndEnumUnionRetainsEachWireValue(): void
    {
        $input = new PayloadInput(
            byName: [],
            children: [],
            choice: new FirstInput(kind: 'First'),
            createdAt: new CarbonImmutable('2026-09-23T00:00:00Z'),
            id: new Identifier('id'),
        );
        $this->assertFalse(property_exists($input->toWire(), 'expires_at'));

        foreach ([[new CarbonImmutable('2026-10-01'), '2026-10-01'], [ExpirationReset::Value0, 0], [null, null]] as [$value, $expected]) {
            $input->expiresAt = $value;
            $wire = $input->toWire();
            $this->assertSame($expected, $wire->expires_at);
            $output = PayloadData::fromWire(get_object_vars($wire), '/payload');

            if ($value instanceof CarbonImmutable) {
                $this->assertInstanceOf(CarbonImmutable::class, $output->expiresAt);
                $this->assertSame($expected, $output->expiresAt->format('Y-m-d'));
            } else {
                $this->assertSame($value, $output->expiresAt);
            }
        }
    }

    public function testDataFactoryRequiresTheWirePointerBeforeSelectingFromWire(): void
    {
        $application = NodeData::from(['name' => 'root', 'next' => ['name' => 'application child']]);
        $this->assertInstanceOf(NodeData::class, $application->next);
        $this->assertSame('application child', $application->next->name);

        $wire = NodeData::from(['name' => 'root', 'next' => (object) ['name' => 'wire child']], '/node');
        $this->assertSame('wire child', $wire->next->name);
    }

    public function testPasswordParametersAreMarkedSensitiveAndResponsePropertiesAreReadonly(): void
    {
        $constructor = (new ReflectionClass(PayloadInput::class))->getConstructor();
        $parameters = array_filter($constructor->getParameters(), static fn ($parameter): bool => $parameter->getName() === 'secret');
        $this->assertCount(1, array_values($parameters)[0]->getAttributes(SensitiveParameter::class));
        $this->assertTrue((new ReflectionClass(PayloadData::class))->getProperty('id')->isReadOnly());
        $this->assertFalse((new ReflectionClass(PayloadInput::class))->getProperty('id')->isReadOnly());
    }
}
