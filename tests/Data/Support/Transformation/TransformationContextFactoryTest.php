<?php

declare(strict_types=1);

namespace Hypervel\Tests\Data\Support\Transformation;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Data\Data;
use Hypervel\Data\DataServiceProvider;
use Hypervel\Data\Support\Partials\PartialDefinition;
use Hypervel\Data\Support\Transformation\TransformationContext;
use Hypervel\Data\Support\Transformation\TransformationContextFactory;
use Hypervel\Data\Support\Wrapping\WrapExecutionType;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Data\Fixtures\SimpleData;
use Hypervel\Tests\Data\Fixtures\Transformers\StringToUpperTransformer;
use stdClass;

use function array_map;

class TransformationContextFactoryTest extends TestCase
{
    /**
     * Get package providers for the transformation test application.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [DataServiceProvider::class];
    }

    public function testCanCreateATransformationContext(): void
    {
        $context = TransformationContextFactory::create()->get(
            SimpleData::from('Hello World')
        );

        $this->assertInstanceOf(TransformationContext::class, $context);
        $this->assertTrue($context->transformValues);
        $this->assertTrue($context->mapPropertyNames);
        $this->assertSame(WrapExecutionType::Disabled, $context->wrapExecutionType);
        $this->assertSame([], $context->transformers);
        $this->assertSame(0, $context->depth);
        $this->assertNull($context->maxDepth);
        $this->assertTrue($context->throwWhenMaxDepthReached);
    }

    public function testCanDisableValueTransformation(): void
    {
        $context = TransformationContextFactory::create()
            ->withoutValueTransformation()
            ->get(SimpleData::from('Hello World'));

        $this->assertFalse($context->transformValues);
    }

    public function testCanEnableValueTransformation(): void
    {
        $context = TransformationContextFactory::create()
            ->withValueTransformation()
            ->get(SimpleData::from('Hello World'));

        $this->assertTrue($context->transformValues);
    }

    public function testCanDisablePropertyNameMapping(): void
    {
        $context = TransformationContextFactory::create()
            ->withoutPropertyNameMapping()
            ->get(SimpleData::from('Hello World'));

        $this->assertFalse($context->mapPropertyNames);
    }

    public function testCanEnablePropertyNameMapping(): void
    {
        $context = TransformationContextFactory::create()
            ->withPropertyNameMapping()
            ->get(SimpleData::from('Hello World'));

        $this->assertTrue($context->mapPropertyNames);
    }

    public function testCanDisableWrapping(): void
    {
        $context = TransformationContextFactory::create()
            ->withoutWrapping()
            ->get(SimpleData::from('Hello World'));

        $this->assertSame(WrapExecutionType::Disabled, $context->wrapExecutionType);
    }

    public function testCanEnableWrapping(): void
    {
        $context = TransformationContextFactory::create()
            ->withWrapping()
            ->get(SimpleData::from('Hello World'));

        $this->assertSame(WrapExecutionType::Enabled, $context->wrapExecutionType);
    }

    public function testCanSetACustomWrapExecutionType(): void
    {
        $context = TransformationContextFactory::create()
            ->withWrapExecutionType(WrapExecutionType::Enabled)
            ->get(SimpleData::from('Hello World'));

        $this->assertSame(WrapExecutionType::Enabled, $context->wrapExecutionType);
    }

    public function testCanAddACustomTransformers(): void
    {
        $factory = TransformationContextFactory::create()
            ->withTransformer('string', StringToUpperTransformer::class);
        $context = $factory->get(SimpleData::from('Hello World'));

        // Transformers are keyed by the declared type they handle, so the string transformer is found for a string value.
        $this->assertSame(['string' => StringToUpperTransformer::class], $context->transformers);
        $this->assertSame(['string' => 'HELLO WORLD'], SimpleData::from('Hello World')->transform($factory));
    }

    public function testCanSetAMaxTransformationDepth(): void
    {
        $context = TransformationContextFactory::create()
            ->maxDepth(4)
            ->get(SimpleData::from('Hello World'));

        $this->assertSame(4, $context->maxDepth);
        $this->assertSame(0, $context->depth);
        $this->assertTrue($context->throwWhenMaxDepthReached);
    }

    /**
     * Test the fluent factory builds one immutable operation context.
     */
    public function testBuildsConfiguredTransformationContext(): void
    {
        $data = (object) ['enabled' => true];
        $context = TransformationContextFactory::create()
            ->withoutValueTransformation()
            ->withoutPropertyNameMapping()
            ->include('profile.avatar')
            ->includeWhen(
                'profile.permanent',
                static fn (object $owner): bool => $owner->enabled,
                permanent: true,
            )
            ->exclude('profile.secret')
            ->only('profile.{name,email}')
            ->except('profile.password')
            ->maxDepth(4)
            ->get($data);

        $this->assertFalse($context->transformValues);
        $this->assertFalse($context->mapPropertyNames);
        $this->assertSame(4, $context->maxDepth);
        $this->assertTrue($context->throwWhenMaxDepthReached);
        $this->assertTrue($context->hasPartials());
        $this->assertTrue($context->include?->child('profile')?->selects('avatar'));
        $this->assertTrue($context->exclude?->child('profile')?->selects('secret'));
        $this->assertTrue($context->only?->child('profile')?->selects('name'));
        $this->assertTrue($context->only?->child('profile')?->selects('email'));
        $this->assertTrue($context->except?->child('profile')?->selects('password'));

        $nested = $context->partialsForNestedProperty('profile');

        $this->assertSame(
            ['avatar', 'permanent'],
            array_map(
                static fn (PartialDefinition $definition): string => $definition->path,
                $nested['include'],
            ),
        );
        $this->assertFalse($nested['include'][0]->permanent);
        $this->assertTrue($nested['include'][1]->permanent);
        $this->assertNull($nested['include'][1]->condition);
    }

    public function testCanSetAMaxTransformationDepthWithoutFailing(): void
    {
        $context = TransformationContextFactory::create()
            ->maxDepth(4, throw: false)
            ->get(new stdClass);

        $this->assertSame(4, $context->maxDepth);
        $this->assertSame(0, $context->depth);
        $this->assertFalse($context->throwWhenMaxDepthReached);
    }

    /**
     * Test each static factory call resolves a fresh transient instance.
     */
    public function testCreateReturnsFreshFactories(): void
    {
        $first = TransformationContextFactory::create()->maxDepth(1);
        $second = TransformationContextFactory::create();
        $custom = CustomTransformationContextFactory::create();

        $this->assertNotSame($first, $second);
        $this->assertInstanceOf(CustomTransformationContextFactory::class, $custom);
        $this->assertSame(1, $first->get(new stdClass)->maxDepth);
        $this->assertNull($second->get(new stdClass)->maxDepth);
        $this->assertFalse($second->get(new stdClass)->hasPartials());
    }

    public function testPersistenceFactoryDerivesACompleteConstructableView(): void
    {
        $data = (new PersistenceContextData('Taylor', 'secret'))->only('name');

        $context = TransformationContextFactory::forPersistence()
            ->withoutValueTransformation()
            ->withPropertyNameMapping()
            ->withWrapping()
            ->only('name')
            ->maxDepth(5, throw: false)
            ->get($data);

        $this->assertTrue($context->transformValues);
        $this->assertFalse($context->mapPropertyNames);
        $this->assertTrue($context->constructable);
        $this->assertTrue($context->include?->all);
        $this->assertNull($context->exclude);
        $this->assertNull($context->only);
        $this->assertNull($context->except);
        $this->assertSame(WrapExecutionType::Disabled, $context->wrapExecutionType);
        $this->assertNull($context->maxDepth);
        $this->assertEquals(TransformationContextFactory::persistenceContext(null), $context);
        $this->assertFalse($data->getPartialsDefinition()->isEmpty());
        $this->assertSame(['name' => 'Taylor'], $data->toArray());
    }
}

class CustomTransformationContextFactory extends TransformationContextFactory
{
}

class PersistenceContextData extends Data
{
    public function __construct(
        public string $name,
        public string $secret,
    ) {
    }
}
