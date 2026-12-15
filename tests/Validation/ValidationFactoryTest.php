<?php

declare(strict_types=1);

namespace Hypervel\Tests\Validation;

use Hypervel\Container\Container;
use Hypervel\Contracts\Translation\Translator as TranslatorInterface;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Tests\TestCase;
use Hypervel\Translation\ArrayLoader;
use Hypervel\Translation\Translator;
use Hypervel\Validation\DatabaseCondition;
use Hypervel\Validation\DatabaseConditionOperator;
use Hypervel\Validation\DatabaseConditions;
use Hypervel\Validation\DatabasePresenceVerifier;
use Hypervel\Validation\Factory;
use Hypervel\Validation\PresenceQuery;
use Hypervel\Validation\PresenceVerifierInterface;
use Hypervel\Validation\Rule;
use Hypervel\Validation\Validator;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use ReflectionProperty;

use function count;

class ValidationFactoryTest extends TestCase
{
    use VerifiesDoubles;

    public function testMakeMethodCreatesValidValidator(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $factory = new Factory($translator);
        $validator = $factory->make(['foo' => 'bar'], ['baz' => 'boom']);
        $this->assertEquals($translator, $validator->getTranslator());
        $this->assertEquals(['foo' => 'bar'], $validator->getData());
        $this->assertEquals(['baz' => ['boom']], $validator->getRules());

        $presence = new FakePresenceVerifier;
        $noop1 = function (): void {
        };
        $noop2 = function (): void {
        };
        $noop3 = function (): void {
        };
        $factory->extend('foo', $noop1);
        $factory->extendImplicit('implicit', $noop2);
        $factory->extendDependent('dependent', $noop3);
        $factory->replacer('replacer', $noop3);
        $factory->setPresenceVerifier($presence);
        $validator = $factory->make([], []);
        $this->assertEquals(['foo' => $noop1, 'implicit' => $noop2, 'dependent' => $noop3], $validator->extensions);
        $this->assertEquals(['replacer' => $noop3], $validator->replacers);
        $this->assertEquals($presence, $validator->getPresenceVerifier());

        $presence = new FakePresenceVerifier;
        $factory->extend('foo', $noop1, 'foo!');
        $factory->extendImplicit('implicit', $noop2, 'implicit!');
        $factory->extendImplicit('dependent', $noop3, 'dependent!');
        $factory->setPresenceVerifier($presence);
        $validator = $factory->make([], []);
        $this->assertEquals(['foo' => $noop1, 'implicit' => $noop2, 'dependent' => $noop3], $validator->extensions);
        $this->assertEquals(['foo' => 'foo!', 'implicit' => 'implicit!', 'dependent' => 'dependent!'], $validator->fallbackMessages);
        $this->assertEquals($presence, $validator->getPresenceVerifier());
    }

    public function testValidateCallsValidateOnTheValidator(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $factory = new Factory($translator);

        $validated = $factory->validate(
            ['foo' => 'bar', 'baz' => 'boom'],
            ['foo' => 'required']
        );

        $this->assertEquals(['foo' => 'bar'], $validated);
    }

    public function testCustomResolverIsCalled(): void
    {
        unset($_SERVER['__validator.factory']);
        $translator = new Translator(new ArrayLoader, 'en');
        $factory = new Factory($translator);
        $factory->resolver(function (TranslatorInterface $translator, array $data, array $rules): Validator {
            $_SERVER['__validator.factory'] = true;

            return new Validator($translator, $data, $rules);
        });
        $validator = $factory->make(['foo' => 'bar'], ['baz' => 'boom']);

        $this->assertTrue($_SERVER['__validator.factory']);
        $this->assertEquals($translator, $validator->getTranslator());
        $this->assertEquals(['foo' => 'bar'], $validator->getData());
        $this->assertEquals(['baz' => ['boom']], $validator->getRules());
        unset($_SERVER['__validator.factory']);
    }

    public function testValidateMethodCanBeCalledPublicly(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $factory = new Factory($translator);
        $factory->extend('foo', function (string $attribute, mixed $value, array $parameters, Validator $validator): bool {
            return $validator->validateArray($attribute, $value);
        });

        $validator = $factory->make(['bar' => ['baz']], ['bar' => 'foo']);
        $this->assertTrue($validator->passes());
    }

    public function testExcludeAndIncludeUnvalidatedArrayKeys(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');

        $factory = new Factory($translator);
        // check the default behaviour.
        $validator1 = $factory->make(['key' => ['val']], ['key' => 'required']);
        $this->assertTrue($validator1->excludeUnvalidatedArrayKeys);

        $factory->excludeUnvalidatedArrayKeys();
        $validator2 = $factory->make(['key' => ['val']], ['key' => 'required']);
        $this->assertTrue($validator2->excludeUnvalidatedArrayKeys);

        $factory->includeUnvalidatedArrayKeys();
        $validator3 = $factory->make(['key' => ['val']], ['key' => 'required']);
        $this->assertFalse($validator3->excludeUnvalidatedArrayKeys);

        // checks it does not switch behaviour automatically.
        $validator4 = $factory->make(['key' => ['val']], ['key' => 'required']);
        $this->assertFalse($validator4->excludeUnvalidatedArrayKeys);

        // checks it can switch.
        $factory->excludeUnvalidatedArrayKeys();
        $validator5 = $factory->make(['key' => ['val']], ['key' => 'required']);
        $this->assertTrue($validator5->excludeUnvalidatedArrayKeys);

        // checks switching does not affect previously created validator objects.
        $this->assertTrue($validator1->excludeUnvalidatedArrayKeys);
        $this->assertTrue($validator2->excludeUnvalidatedArrayKeys);
        $this->assertFalse($validator3->excludeUnvalidatedArrayKeys);
        $this->assertFalse($validator4->excludeUnvalidatedArrayKeys);
    }

    public function testSetContainer(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $container = new Container;
        $factory = new Factory($translator);

        $this->assertNull($factory->getContainer());

        $this->assertSame($container, $factory->setContainer($container)->getContainer());
    }

    public function testPresenceVerifierIsNullableWhenFactoryIsConstructedDirectly(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));

        $this->assertNull($factory->getPresenceVerifier());
    }

    public function testFakeDnsLookupsDelegatesToTheValidator(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $property = new ReflectionProperty(Validator::class, 'fakeDnsLookups');

        $factory->fakeDnsLookups();
        $this->assertTrue($property->getValue());

        $factory->fakeDnsLookups(false);
        $this->assertFalse($property->getValue());
    }

    public function testResolvePresenceConditionsUsingAppliesToDatabaseVerifiersAndPreservesFailureParameters(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $verifier = new RecordingDatabasePresenceVerifier(
            Double::for(ConnectionResolverInterface::class)->strict(),
        );
        $factory->setPresenceVerifier($verifier);
        $seenByLastResolver = [];
        $factory->resolvePresenceConditionsUsing(
            static fn (PresenceQuery $query): DatabaseConditions => new DatabaseConditions(
                new DatabaseCondition('tenant_id', DatabaseConditionOperator::Equals, 'tenant-a'),
            ),
        );
        $factory->resolvePresenceConditionsUsing(
            static fn (PresenceQuery $query): ?DatabaseConditions => null,
        );
        $factory->resolvePresenceConditionsUsing(
            static function (PresenceQuery $query) use (&$seenByLastResolver): DatabaseConditions {
                $seenByLastResolver[] = $query->conditions->toArray();

                return new DatabaseConditions(
                    new DatabaseCondition('region', DatabaseConditionOperator::Equals, 'eu'),
                );
            },
        );

        $validator = $factory->make(
            ['slug' => 'taken', 'tags' => ['a', 'b']],
            [
                'slug' => [Rule::unique('projects', 'slug')->where('status', 'active')],
                'tags' => ['array', 'exists:tags,name'],
            ],
        );

        $this->assertTrue($validator->fails());
        $this->assertSame([[['status', '=', 'active']], []], $seenByLastResolver);
        $this->assertCount(2, $verifier->queries);
        $this->assertSame(
            [['tenant_id', '=', 'tenant-a'], ['region', '=', 'eu'], ['status', '=', 'active']],
            $verifier->queries[0]->conditions->toArray(),
        );
        $this->assertSame(
            [['tenant_id', '=', 'tenant-a'], ['region', '=', 'eu']],
            $verifier->queries[1]->conditions->toArray(),
        );
        // Failure parameters keep only the rule's own constraints, not injected conditions.
        $this->assertSame(
            ['projects', 'slug', 'NULL', 'id', 'status', 'active'],
            $validator->failed()['slug']['Unique'],
        );
    }

    public function testResolvePresenceConditionsUsingSkipsIndependentPresenceVerifiers(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $factory->setPresenceVerifier(new FakePresenceVerifier);
        $called = false;
        $factory->resolvePresenceConditionsUsing(
            static function () use (&$called): ?DatabaseConditions {
                $called = true;

                return null;
            },
        );

        $validator = $factory->make(
            ['slug' => 'alpha'],
            ['slug' => 'unique:projects,slug'],
        );

        $this->assertTrue($validator->passes());
        $this->assertFalse($called);
    }

    public function testResolvePresenceConditionsUsingAppliesToCustomValidatorSubclasses(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $verifier = new RecordingDatabasePresenceVerifier(
            Double::for(ConnectionResolverInterface::class)->strict(),
        );
        $factory->setPresenceVerifier($verifier);
        $factory->resolver(
            static fn (
                TranslatorInterface $translator,
                array $data,
                array $rules,
                array $messages,
                array $attributes,
            ): Validator => new CustomFactoryValidator($translator, $data, $rules, $messages, $attributes),
        );
        $factory->resolvePresenceConditionsUsing(
            static fn (PresenceQuery $query): DatabaseConditions => new DatabaseConditions(
                new DatabaseCondition('tenant_id', DatabaseConditionOperator::Equals, 'tenant-sub'),
            ),
        );

        $validator = $factory->make(
            ['slug' => 'alpha', 'project_id' => 1],
            [
                'slug' => 'unique:projects,slug',
                'project_id' => 'exists:projects,id',
            ],
        );

        $validator->passes();

        $this->assertCount(2, $verifier->queries);
        $this->assertSame(
            [['tenant_id', '=', 'tenant-sub']],
            $verifier->queries[0]->conditions->toArray(),
        );
        $this->assertSame(
            [['tenant_id', '=', 'tenant-sub']],
            $verifier->queries[1]->conditions->toArray(),
        );
    }

    public function testPrefetchSkipsResolverForEmptyArrayExistsRules(): void
    {
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $factory->setPresenceVerifier(new DatabasePresenceVerifier(
            Double::for(ConnectionResolverInterface::class)->strict(),
        ));
        $called = false;
        $factory->resolvePresenceConditionsUsing(
            static function () use (&$called): ?DatabaseConditions {
                $called = true;

                return null;
            },
        );

        $validator = $factory->make(
            ['tags' => [], 'categories' => []],
            [
                'tags' => ['array', 'exists:tenant_tags,id'],
                'categories' => ['array', 'exists:tenant_categories,id'],
            ],
        );

        $this->assertTrue($validator->passes());
        $this->assertFalse($called);
    }
}

class CustomFactoryValidator extends Validator
{
}

class RecordingDatabasePresenceVerifier extends DatabasePresenceVerifier
{
    /** @var list<PresenceQuery> */
    public array $queries = [];

    public function getCount(PresenceQuery $query, mixed $value): int
    {
        $this->queries[] = $query;

        return 1;
    }

    public function getMultiCount(PresenceQuery $query, array $values): int
    {
        $this->queries[] = $query;

        return count($values);
    }
}

class FakePresenceVerifier implements PresenceVerifierInterface
{
    /**
     * Count the number of objects in a collection having the given value.
     */
    public function getCount(PresenceQuery $query, mixed $value): int
    {
        return 0;
    }

    /**
     * Count the number of objects in a collection with the given values.
     */
    public function getMultiCount(PresenceQuery $query, array $values): int
    {
        return 0;
    }
}
