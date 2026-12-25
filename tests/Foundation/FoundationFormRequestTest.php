<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\FoundationFormRequestTest;

use Closure;
use Exception;
use Hypervel\Auth\Access\AuthorizationException;
use Hypervel\Auth\Access\Response;
use Hypervel\Container\Container;
use Hypervel\Contracts\Translation\Translator;
use Hypervel\Contracts\Validation\Factory as ValidationFactoryContract;
use Hypervel\Contracts\Validation\Validator;
use Hypervel\Data\Attributes\ErrorBag as DataErrorBag;
use Hypervel\Data\Attributes\RedirectTo as DataRedirectTo;
use Hypervel\Data\Attributes\RedirectToRoute as DataRedirectToRoute;
use Hypervel\Data\Attributes\StopOnFirstFailure as DataStopOnFirstFailure;
use Hypervel\Foundation\Http\Attributes\ErrorBag;
use Hypervel\Foundation\Http\Attributes\FailOnUnknownFields;
use Hypervel\Foundation\Http\Attributes\RedirectTo;
use Hypervel\Foundation\Http\Attributes\RedirectToRoute;
use Hypervel\Foundation\Http\Attributes\StopOnFirstFailure;
use Hypervel\Foundation\Http\FormRequest;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Routing\Redirector;
use Hypervel\Routing\Route;
use Hypervel\Routing\RouteCollection;
use Hypervel\Routing\UrlGenerator;
use Hypervel\Tests\TestCase;
use Hypervel\Translation\ArrayLoader;
use Hypervel\Translation\Translator as TranslatorConcrete;
use Hypervel\Validation\Factory as ValidationFactory;
use Hypervel\Validation\Rules\Numeric;
use Hypervel\Validation\ValidationException;
use Hypervel\Validation\Validator as ValidationValidator;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\InputBag;

use function array_fill;
use function is_a;
use function microtime;
use function property_exists;

class FoundationFormRequestTest extends TestCase
{
    use VerifiesDoubles;

    protected array $mocks = [];

    public function testValidatedMethodReturnsTheValidatedData(): void
    {
        $request = $this->createRequest(['name' => 'specified', 'with' => 'extras']);

        $request->validateResolved();

        $this->assertEquals(['name' => 'specified'], $request->validated());
    }

    public function testInjectedRuleConstraintsBelongToEachRequest(): void
    {
        $container = new Container;
        $container->instance(ValidationFactoryContract::class, $this->createValidationFactory($container));

        $prototype = new class extends FormRequest {
            /**
             * Build the constraints for this request.
             */
            public function rules(Numeric $numeric): array
            {
                return [
                    'minimum' => ['boolean'],
                    'amount' => [$this->boolean('minimum') ? $numeric->min(10) : $numeric->max(5)],
                ];
            }
        };

        foreach ([['minimum' => true, 'amount' => 12], ['minimum' => false, 'amount' => 3]] as $payload) {
            $request = $prototype::create('/', 'POST', $payload);
            $request->setContainer($container)->setRedirector($this->createMockRedirector($request));

            $request->validateResolved();

            $this->assertSame($payload, $request->validated());
        }
    }

    public function testValidatedMethodReturnsTheValidatedDataNestedRules(): void
    {
        $payload = ['nested' => ['foo' => 'bar', 'baz' => ''], 'array' => [1, 2]];

        $request = $this->createRequest($payload, FoundationTestFormRequestNestedStub::class);

        $request->validateResolved();

        $this->assertEquals(['nested' => ['foo' => 'bar'], 'array' => [1, 2]], $request->validated());
    }

    public function testValidatedMethodReturnsTheValidatedDataNestedChildRules(): void
    {
        $payload = ['nested' => ['foo' => 'bar', 'with' => 'extras']];

        $request = $this->createRequest($payload, FoundationTestFormRequestNestedChildStub::class);

        $request->validateResolved();

        $this->assertEquals(['nested' => ['foo' => 'bar']], $request->validated());
    }

    public function testValidatedMethodReturnsTheValidatedDataNestedArrayRules(): void
    {
        $payload = ['nested' => [['bar' => 'baz', 'with' => 'extras'], ['bar' => 'baz2', 'with' => 'extras']]];

        $request = $this->createRequest($payload, FoundationTestFormRequestNestedArrayStub::class);

        $request->validateResolved();

        $this->assertEquals(['nested' => [['bar' => 'baz'], ['bar' => 'baz2']]], $request->validated());
    }

    public function testValidatedMethodNotValidateTwice(): void
    {
        $payload = ['name' => 'specified', 'with' => 'extras'];

        $request = $this->createRequest($payload, FoundationTestFormRequestTwiceStub::class);

        $request->validateResolved();
        $request->validated();

        $this->assertEquals(1, FoundationTestFormRequestTwiceStub::$count);
    }

    public function testValidateThrowsWhenValidationFails(): void
    {
        $this->expectException(ValidationException::class);

        $request = $this->createRequest(['no' => 'name']);

        $request->validateResolved();
    }

    #[DataProvider('unsupportedRequestAttributes')]
    public function testUnsupportedAttributesPointToTheRequestProperty(Closure $create, string $property): void
    {
        $request = $create();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($property);

        $request->validateResolved();
    }

    /**
     * Provide request settings from both attribute namespaces.
     */
    public static function unsupportedRequestAttributes(): iterable
    {
        yield 'inherited error bag' => [fn () => new class extends RequestWithErrorBagAttribute {}, '$errorBag'];
        yield 'redirect' => [fn () => new #[RedirectTo('/login')] class extends FormRequest {}, '$redirect'];
        yield 'route' => [fn () => new #[RedirectToRoute('login')] class extends FormRequest {}, '$redirectRoute'];
        yield 'first failure' => [fn () => new #[StopOnFirstFailure] class extends FormRequest {}, '$stopOnFirstFailure'];
        yield 'data error bag' => [fn () => new #[DataErrorBag('login')] class extends FormRequest {}, '$errorBag'];
        yield 'data redirect' => [fn () => new #[DataRedirectTo('/login')] class extends FormRequest {}, '$redirect'];
        yield 'data route' => [fn () => new #[DataRedirectToRoute('login')] class extends FormRequest {}, '$redirectRoute'];
        yield 'data first failure' => [fn () => new #[DataStopOnFirstFailure] class extends FormRequest {}, '$stopOnFirstFailure'];
    }

    public function testValidateThrowsWhenValidationFailsWithConfiguredErrorBag(): void
    {
        $request = $this->createRequest(['no' => 'name'], FoundationTestFormRequestWithErrorBag::class);

        $exception = $this->catchException(ValidationException::class, function () use ($request) {
            $request->validateResolved();
        });

        $this->assertSame('login', $exception->errorBag);
    }

    public function testValidateThrowsTheExceptionInstanceSetOnTheValidator(): void
    {
        $request = $this->createRequest(['no' => 'name'], FoundationTestFormRequestWithExceptionInstance::class);

        $exception = $this->catchException(ValidationException::class, function () use ($request) {
            $request->validateResolved();
        });

        $this->assertSame($exception->validator->getException(), $exception);
    }

    public function testSettingsAreInheritedFromParentRequest(): void
    {
        $request = $this->createRequest(['unexpected' => 'value'], RequestInheritingValidationSettings::class, 'POST');
        $request->setRedirector($this->getRealRedirector());

        $exception = $this->catchException(ValidationException::class, function () use ($request): void {
            $request->validateResolved();
        });

        $this->assertSame('parent', $exception->errorBag);
        $this->assertSame('http://localhost/parent', $exception->redirectTo);
        $this->assertTrue($exception->validator->errors()->has('name'));
        $this->assertFalse($exception->validator->errors()->has('email'));
        $this->assertTrue($exception->validator->errors()->has('unexpected'));
    }

    public function testChildRequestOverridesInheritedSettings(): void
    {
        $request = $this->createRequest(['unexpected' => 'value'], RequestAllowingUnknownFields::class, 'POST');
        $request->setRedirector($this->getRealRedirector(['child.route' => '/child']));

        $exception = $this->catchException(ValidationException::class, function () use ($request): void {
            $request->validateResolved();
        });

        $this->assertSame('child', $exception->errorBag);
        $this->assertSame('http://localhost/child', $exception->redirectTo);
        $this->assertFalse($exception->validator->errors()->has('unexpected'));
    }

    public function testChildPropertiesOverrideParentProperties(): void
    {
        $request = $this->createRequest([], RequestWithCustomRedirect::class, 'POST');
        $request->setRedirector($this->getRealRedirector());

        $exception = $this->catchException(ValidationException::class, function () use ($request): void {
            $request->validateResolved();
        });

        $this->assertSame('child', $exception->errorBag);
        $this->assertSame('http://localhost/child', $exception->redirectTo);
        $this->assertTrue($exception->validator->errors()->has('name'));
        $this->assertTrue($exception->validator->errors()->has('email'));
    }

    public function testChildCanSwitchFromAnInheritedRedirectToARoute(): void
    {
        $request = $this->createRequest([], RequestWithRouteRedirect::class, 'POST');

        $this->mocks['generator']->expects('route')->with('grandchild.route')->returns('http://localhost/grandchild');

        $exception = $this->catchException(ValidationException::class, function () use ($request): void {
            $request->validateResolved();
        });

        $this->assertSame('http://localhost/grandchild', $exception->redirectTo);
    }

    public function testValidateMethodThrowsWhenAuthorizationFails(): void
    {
        $this->expectExceptionObject(new AuthorizationException('This action is unauthorized.'));

        $this->createRequest([], FoundationTestFormRequestForbiddenStub::class)->validateResolved();
    }

    public function testValidateThrowsExceptionFromAuthorizationResponse(): void
    {
        $this->expectExceptionObject(new AuthorizationException('foo'));

        $this->createRequest([], FoundationTestFormRequestForbiddenWithResponseStub::class)->validateResolved();
    }

    public function testValidateDoesntThrowExceptionFromResponseAllowed(): void
    {
        $request = $this->createRequest([], FoundationTestFormRequestPassesWithResponseStub::class);

        $request->validateResolved();

        $this->assertSame([], $request->validated());
    }

    public function testPrepareForValidationRunsBeforeValidation(): void
    {
        $request = $this->createRequest([], FoundationTestFormRequestHooks::class);

        $request->validateResolved();

        // 'name' is required; the only way validation can succeed against an
        // empty payload is if prepareForValidation() injected it beforehand.
        $this->assertSame(['name' => 'Taylor'], $request->validated());
    }

    public function testAfterValidationRunsAfterValidation(): void
    {
        $request = $this->createRequest([], FoundationTestFormRequestHooks::class);

        $request->validateResolved();

        $this->assertEquals(['name' => 'Adam'], $request->all());
    }

    public function testValidatedMethodReturnsOnlyRequestedValidatedData(): void
    {
        $request = $this->createRequest(['name' => 'specified', 'with' => 'extras']);

        $request->validateResolved();

        $this->assertSame('specified', $request->validated('name'));
    }

    public function testValidatedMethodReturnsOnlyRequestedNestedValidatedData(): void
    {
        $payload = ['nested' => ['foo' => 'bar', 'baz' => ''], 'array' => [1, 2]];

        $request = $this->createRequest($payload, FoundationTestFormRequestNestedStub::class);

        $request->validateResolved();

        $this->assertSame('bar', $request->validated('nested.foo'));
    }

    public function testAfterMethod(): void
    {
        $request = new class extends FormRequest {
            public string $value = 'value-from-request';

            public function rules()
            {
                return [];
            }

            protected function failedValidation(Validator $validator): void
            {
                throw new class($validator) extends Exception {
                    public function __construct(public Validator $validator)
                    {
                    }
                };
            }

            public function after(InjectedDependency $dep)
            {
                return [
                    new AfterValidationRule($dep->value),
                    new InvokableAfterValidationRule($this->value),
                    fn ($validator) => $validator->errors()->add('closure', 'true'),
                ];
            }
        };
        $request->setContainer($container = new Container);
        $container->instance(ValidationFactoryContract::class, (new ValidationFactory(
            new TranslatorConcrete(new ArrayLoader, 'en')
        ))->setContainer($container));
        $container->instance(InjectedDependency::class, new InjectedDependency('value-from-dependency'));

        $messages = [];

        try {
            $request->validateResolved();
            $this->fail();
        } catch (Exception $e) {
            if (property_exists($e, 'validator')) {
                $messages = $e->validator->messages()->messages();
            }
        }

        $this->assertSame([
            'after' => ['value-from-dependency'],
            'invokable' => ['value-from-request'],
            'closure' => ['true'],
        ], $messages);
    }

    public function testRequestCanPassWithoutRulesMethod(): void
    {
        $request = $this->createRequest([], FoundationTestFormRequestWithoutRulesMethod::class);

        $request->validateResolved();

        $this->assertSame([], $request->all());
    }

    public function testRequestWithGetRules(): void
    {
        FoundationTestFormRequestWithGetRules::$useRuleSet = 'a';
        $request = $this->createRequest(['a' => 1], FoundationTestFormRequestWithGetRules::class);

        $request->validateResolved();
        $this->assertEquals(['a' => 1], $request->all());

        $this->expectException(ValidationException::class);
        FoundationTestFormRequestWithGetRules::$useRuleSet = 'b';

        $request = $this->createRequest(['a' => 1], FoundationTestFormRequestWithGetRules::class);

        $request->validateResolved();
    }

    public function testFailOnUnknownFieldsRejectsExtraInputWhenEnabledOnRequest(): void
    {
        $request = $this->createRequest(
            ['name' => 'Taylor', 'unexpected' => 'value'],
            FoundationTestFormRequestFailOnUnknownFieldsStub::class,
            'POST'
        );

        $exception = $this->catchException(ValidationException::class, function () use ($request) {
            $request->validateResolved();
        });

        $this->assertTrue($exception->validator->errors()->has('unexpected'));
    }

    public function testFailOnUnknownFieldsAllowsExtraInputWhenExplicitlyDisabledOnRequest(): void
    {
        $request = $this->createRequest(
            ['name' => 'Taylor', 'with' => 'extras'],
            FoundationTestFormRequestSkipUnknownFieldsFailureStub::class,
            'POST'
        );

        $request->validateResolved();

        $this->assertEquals(['name' => 'Taylor'], $request->validated());
    }

    public function testFailOnUnknownFieldsEnabledViaFailOnUnknownFieldsStaticMethod(): void
    {
        FormRequest::failOnUnknownFields();

        $request = $this->createRequest(
            ['name' => 'Taylor', 'unexpected' => 'value'],
            FoundationTestFormRequestStub::class,
            'POST'
        );

        $exception = $this->catchException(ValidationException::class, function () use ($request) {
            $request->validateResolved();
        });

        $this->assertTrue($exception->validator->errors()->has('unexpected'));
    }

    public function testFailOnUnknownFieldsWorksWhenRequestDoesNotDefineRulesMethod(): void
    {
        FormRequest::failOnUnknownFields();

        $request = $this->createRequest(
            ['unexpected' => 'value'],
            FoundationTestFormRequestWithoutRulesMethod::class,
            'POST'
        );

        $exception = $this->catchException(ValidationException::class, function () use ($request) {
            $request->validateResolved();
        });

        $this->assertTrue($exception->validator->errors()->has('unexpected'));
    }

    public function testFailOnUnknownFieldsAttributeOverridesGlobalStatic(): void
    {
        FormRequest::failOnUnknownFields();

        $request = $this->createRequest(
            ['name' => 'Taylor', 'with' => 'extras'],
            FoundationTestFormRequestSkipUnknownFieldsFailureStub::class,
            'POST'
        );

        $request->validateResolved();

        $this->assertEquals(['name' => 'Taylor'], $request->validated());
    }

    public function testFailOnUnknownFieldsAllowsKeysMatchingWildcardRules(): void
    {
        $request = $this->createRequest(
            [
                'items' => [
                    ['id' => 1, 'name' => 'a'],
                    ['id' => 2, 'name' => 'b'],
                ],
            ],
            FoundationTestFormRequestFailOnUnknownFieldsWithWildcardStub::class,
            'POST'
        );

        $exception = $this->catchException(ValidationException::class, function () use ($request) {
            $request->validateResolved();
        });

        $this->assertTrue($exception->validator->errors()->has('items.0.name'));
    }

    public function testFailOnUnknownFieldsPassesForInputMatchingWildcardRulesOnly(): void
    {
        $request = $this->createRequest(
            [
                'items' => [
                    ['id' => 1],
                    ['id' => 2],
                ],
            ],
            FoundationTestFormRequestFailOnUnknownFieldsWithWildcardStub::class,
            'POST'
        );

        $request->validateResolved();

        $this->assertSame(
            [
                'items' => [
                    ['id' => 1],
                    ['id' => 2],
                ],
            ],
            $request->validated()
        );
    }

    // REMOVED: WildcardMatchesSingleSegmentOnly rejects valid contents of an opaque array rule.
    public function testFailOnUnknownFieldsAllowsContentsOfWildcardArrayRules(): void
    {
        $request = $this->createRequest(
            [
                'items' => [
                    ['name' => 'a'],
                ],
            ],
            FoundationTestFormRequestFailOnUnknownFieldsSingleSegmentWildcardStub::class,
            'POST'
        );

        $request->validateResolved();

        $this->assertSame([
            'items' => [
                ['name' => 'a'],
            ],
        ], $request->validated());
    }

    public function testFailOnUnknownFieldsRejectsLiteralDottedKeysOnlyMatchingNestedRules(): void
    {
        $request = $this->createRequest(
            ['profile.name' => 'not-an-integer'],
            FoundationTestFormRequestFailOnUnknownFieldsLiteralDotStub::class,
            'POST'
        );

        $exception = $this->catchException(ValidationException::class, function () use ($request): void {
            $request->validateResolved();
        });

        $this->assertTrue($exception->validator->errors()->has('profile.name'));
    }

    public function testFailOnUnknownFieldsRejectsLiteralDottedKeysOnlyMatchingWildcardRules(): void
    {
        $request = $this->createRequest(
            ['items.0.id' => 'not-an-integer'],
            FoundationTestFormRequestFailOnUnknownFieldsSometimesWildcardStub::class,
            'POST'
        );

        $exception = $this->catchException(ValidationException::class, function () use ($request): void {
            $request->validateResolved();
        });

        $this->assertTrue($exception->validator->errors()->has('items.0.id'));
    }

    public function testFailOnUnknownFieldsAllowsLiteralDottedKeysMatchingEscapedDotRules(): void
    {
        $request = $this->createRequest(
            ['profile.name' => 'Taylor'],
            FoundationTestFormRequestFailOnUnknownFieldsEscapedDotStub::class,
            'POST'
        );

        $request->validateResolved();

        $this->assertEquals(['profile.name' => 'Taylor'], $request->validated());
    }

    public function testFailOnUnknownFieldsAllowsNestedKeysContainingLiteralDotsMatchingWildcardRules(): void
    {
        $request = $this->createRequest(
            ['items' => ['a.b' => 5]],
            FoundationTestFormRequestFailOnUnknownFieldsSometimesSingleSegmentWildcardStub::class,
            'POST'
        );

        $request->validateResolved();

        $this->assertEquals(['items' => ['a.b' => 5]], $request->validated());
    }

    public function testFailOnUnknownFieldsAllowsContentsOfDeclaredArrays(): void
    {
        $request = $this->createRequest(
            [
                'meta' => ['source' => 'import'],
                'tags' => ['framework', 'php'],
            ],
            FoundationTestFormRequestFailOnUnknownFieldsWithOpaqueArraysStub::class,
            'POST'
        );

        $request->validateResolved();

        $this->assertSame([
            'meta' => ['source' => 'import'],
            'tags' => ['framework', 'php'],
        ], $request->validated());
    }

    public function testFailOnUnknownFieldsRejectsMultipleUnknownKeys(): void
    {
        $request = $this->createRequest(
            [
                'name' => 'Taylor',
                'role' => 'admin',
                'profile' => ['is_admin' => true],
            ],
            FoundationTestFormRequestFailOnUnknownFieldsStub::class,
            'POST'
        );

        $exception = $this->catchException(ValidationException::class, function () use ($request) {
            $request->validateResolved();
        });

        $this->assertTrue($exception->validator->errors()->has('role'));
        $this->assertTrue($exception->validator->errors()->has('profile.is_admin'));
    }

    public function testFailOnUnknownFieldsRejectsUnknownNestedSibling(): void
    {
        $request = $this->createRequest(
            ['user' => ['name' => 'Taylor', 'role' => 'admin']],
            FoundationTestFormRequestFailOnUnknownFieldsNestedStub::class,
            'POST'
        );

        $exception = $this->catchException(ValidationException::class, function () use ($request) {
            $request->validateResolved();
        });

        $this->assertTrue($exception->validator->errors()->has('user.role'));
    }

    public function testFailOnUnknownFieldsFlattensManyNestedArraysInLinearTime(): void
    {
        $request = $this->createRequest(
            ['name' => 'Taylor', 'items' => array_fill(0, 100000, [1])],
            FoundationTestFormRequestFailOnUnknownFieldsStub::class,
            'POST'
        );

        $start = microtime(true);

        $exception = $this->catchException(ValidationException::class, function () use ($request): void {
            $request->validateResolved();
        });

        $this->assertLessThan(5, microtime(true) - $start);
        $this->assertTrue($exception->validator->errors()->has('items.0.0'));
        $this->assertTrue($exception->validator->errors()->has('items.99999.0'));
    }

    public function testFailOnUnknownFieldsUsesPreparedInput(): void
    {
        $request = $this->createRequest(
            ['full_name' => 'Taylor'],
            FoundationTestFormRequestFailOnUnknownFieldsPrepareForValidationStub::class,
            'POST'
        );

        $request->validateResolved();

        $this->assertSame(['name' => 'Taylor'], $request->validated());
    }

    public function testFailOnUnknownFieldsChecksRequestPayloadWhenValidationDataIsOverridden(): void
    {
        $request = $this->createRequest(
            ['name' => 'Taylor', 'unexpected' => 'value'],
            FoundationTestFormRequestFailOnUnknownFieldsValidationDataOverrideStub::class,
            'POST'
        );

        $exception = $this->catchException(ValidationException::class, function () use ($request) {
            $request->validateResolved();
        });

        $this->assertTrue($exception->validator->errors()->has('unexpected'));
    }

    public function testFailOnUnknownFieldsRejectsWildcardPayloadKeysOutsideEffectiveValidationData(): void
    {
        $request = $this->createRequest(
            [
                'items' => [
                    ['id' => 1],
                    ['id' => 2],
                ],
            ],
            FoundationTestFormRequestFailOnUnknownFieldsWildcardValidationDataOverrideStub::class,
            'POST'
        );

        $exception = $this->catchException(ValidationException::class, function () use ($request) {
            $request->validateResolved();
        });

        $this->assertTrue($exception->validator->errors()->has('items.1.id'));
    }

    public function testFailOnUnknownFieldsStillRunsWithStopOnFirstFailure(): void
    {
        $request = $this->createRequest(
            ['unexpected' => 'value'],
            FoundationTestFormRequestFailOnUnknownFieldsStopOnFirstFailureStub::class,
            'POST'
        );

        $exception = $this->catchException(ValidationException::class, function () use ($request) {
            $request->validateResolved();
        });

        $this->assertTrue($exception->validator->errors()->has('unexpected'));
    }

    public function testFailOnUnknownFieldsIgnoresQueryParametersOnGetRequests(): void
    {
        FormRequest::failOnUnknownFields();

        $request = $this->createRequest(
            ['page' => 1, 'perPage' => 5, 'expires' => 1234567890, 'signature' => 'abc123'],
            FoundationTestFormRequestWithoutRulesMethod::class
        );

        $request->validateResolved();

        $this->assertSame([], $request->validated());
    }

    public function testFailOnUnknownFieldsRejectsExtraJsonInput(): void
    {
        FormRequest::failOnUnknownFields();

        $request = $this->createRequest(
            [],
            FoundationTestFormRequestStub::class,
            'POST'
        );
        $request->headers->set('Content-Type', 'application/json');
        $request->setJson(new InputBag(['name' => 'Taylor', 'unexpected' => 'value']));

        $exception = $this->catchException(ValidationException::class, function () use ($request) {
            $request->validateResolved();
        });

        $this->assertTrue($exception->validator->errors()->has('unexpected'));
    }

    public function testFailOnUnknownFieldsIgnoresCsrfTokenAndMethodFields(): void
    {
        FormRequest::failOnUnknownFields();

        $request = $this->createRequest(
            ['_token' => 'token', '_method' => 'PUT', 'name' => 'Taylor'],
            FoundationTestFormRequestStub::class,
            'POST'
        );

        $request->validateResolved();

        $this->assertEquals(['name' => 'Taylor'], $request->validated());
    }

    public function testFailOnUnknownFieldsStillRejectsUnknownFieldsAlongsideCsrfTokenAndMethodFields(): void
    {
        FormRequest::failOnUnknownFields();

        $request = $this->createRequest(
            ['_token' => 'token', '_method' => 'PUT', 'name' => 'Taylor', 'unexpected' => 'value'],
            FoundationTestFormRequestStub::class,
            'POST'
        );

        $exception = $this->catchException(ValidationException::class, function () use ($request): void {
            $request->validateResolved();
        });

        $this->assertSame(['unexpected'], $exception->validator->errors()->keys());
    }

    public function testFailOnUnknownFieldsAllowsConfirmationFieldsWhenBaseFieldIsConfirmed(): void
    {
        FormRequest::failOnUnknownFields();

        $request = $this->createRequest(
            ['password' => 'secret123', 'password_confirmation' => 'secret123'],
            FoundationTestFormRequestConfirmedFieldStub::class,
            'POST'
        );

        $request->validateResolved();

        $this->assertEquals(['password' => 'secret123'], $request->validated());
    }

    public function testFailOnUnknownFieldsAllowsCustomConfirmationFieldWhenBaseFieldIsConfirmed(): void
    {
        FormRequest::failOnUnknownFields();

        $request = $this->createRequest(
            ['password' => 'secret123', 'repeat_password' => 'secret123'],
            FoundationTestFormRequestCustomConfirmedFieldStub::class,
            'POST'
        );

        $request->validateResolved();

        $this->assertEquals(['password' => 'secret123'], $request->validated());
    }

    public function testFailOnUnknownFieldsRejectsConfirmationFieldsWithoutConfirmedRule(): void
    {
        FormRequest::failOnUnknownFields();

        $request = $this->createRequest(
            ['password' => 'secret123', 'password_confirmation' => 'secret123'],
            FoundationTestFormRequestUnconfirmedFieldStub::class,
            'POST'
        );

        $exception = $this->catchException(ValidationException::class, function () use ($request) {
            $request->validateResolved();
        });

        $this->assertTrue($exception->validator->errors()->has('password_confirmation'));
    }

    public function testFailOnUnknownFieldsUsesDynamicValidatorRules(): void
    {
        FormRequest::failOnUnknownFields();

        $request = $this->createRequest(
            ['name' => 'Taylor', 'nickname' => 'Tay'],
            FoundationTestFormRequestDynamicRulesStub::class,
            'POST'
        );

        $request->validateResolved();

        $this->assertEquals(['name' => 'Taylor', 'nickname' => 'Tay'], $request->validated());
    }

    public function testFailOnUnknownFieldsAllowsDeclaredFieldsFilteredOutByPrecognition(): void
    {
        FormRequest::failOnUnknownFields();

        $request = $this->createRequest(
            ['name' => [], 'email' => 'taylor@example.com'],
            FoundationTestFormRequestPrecognitiveStub::class,
            'POST'
        );

        $request->attributes->set('precognitive', true);
        $request->headers->set('Precognition-Validate-Only', 'name');

        $exception = $this->catchException(ValidationException::class, function () use ($request) {
            $request->validateResolved();
        });

        $this->assertTrue($exception->validator->errors()->has('name'));
        $this->assertFalse($exception->validator->errors()->has('email'));
    }

    public function testFlushStateClearsGlobalFailOnUnknownFields(): void
    {
        FormRequest::failOnUnknownFields();

        FormRequest::flushState();

        $request = $this->createRequest(
            ['unexpected' => 'value'],
            FoundationTestFormRequestWithoutRulesMethod::class,
            'POST'
        );

        $request->validateResolved();

        $this->assertSame([], $request->validated());
    }

    /**
     * Catch the given exception thrown from the executor, and return it.
     *
     * @throws Exception
     */
    protected function catchException(string $class, Closure $executor): Exception
    {
        try {
            $executor();
        } catch (Exception $e) {
            if (is_a($e, $class)) {
                return $e;
            }

            throw $e;
        }

        throw new Exception("No exception thrown. Expected exception {$class}.");
    }

    /**
     * Create a new request of the given type.
     *
     * @param class-string<FormRequest> $class
     */
    protected function createRequest(array $payload = [], string $class = FoundationTestFormRequestStub::class, string $method = 'GET'): FormRequest
    {
        $container = tap(new Container, function (Container $container): void {
            $container->instance(
                ValidationFactoryContract::class,
                $this->createValidationFactory($container)
            );
        });

        $request = $class::create('/', $method, $payload);

        return $request->setRedirector($this->createMockRedirector($request))
            ->setContainer($container);
    }

    /**
     * Create a new validation factory.
     */
    protected function createValidationFactory(Container $container): ValidationFactory
    {
        $translator = Double::for(Translator::class)->strict();
        $translator->allows('get')->returns('error');
        $translator->allows('string')->returns('error');
        $translator->allows('choice')->returns('error');

        return new ValidationFactory($translator, $container);
    }

    /**
     * Create a real redirector backed by a real URL generator, optionally
     * with named routes registered for tests that redirect by route name.
     *
     * @param array<string, string> $routes route name => URI
     */
    protected function getRealRedirector(array $routes = []): Redirector
    {
        $collection = new RouteCollection;

        foreach ($routes as $name => $uri) {
            $collection->add((new Route('GET', $uri, []))->name($name));
        }

        return new Redirector(new UrlGenerator($collection, Request::create('/')));
    }

    /**
     * Create a mock redirector.
     */
    protected function createMockRedirector(FormRequest $request): Redirector
    {
        $redirector = $this->mocks['redirector'] = Double::for(Redirector::class)->strict();

        $redirector->allows('getUrlGenerator')
            ->returns($generator = $this->createMockUrlGenerator());

        $redirector->allows('to')
            ->returns($this->createMockRedirectResponse());

        $generator->allows('previous')
            ->returns('previous');

        return $redirector;
    }

    /**
     * Create a mock URL generator.
     */
    protected function createMockUrlGenerator(): UrlGenerator
    {
        return $this->mocks['generator'] = Double::for(UrlGenerator::class)->strict();
    }

    /**
     * Create a mock redirect response.
     */
    protected function createMockRedirectResponse(): RedirectResponse
    {
        return $this->mocks['redirect'] = Double::for(RedirectResponse::class)->strict();
    }

    public function testUnknownFieldSettingIsCachedPerClass(): void
    {
        FormRequest::flushState();

        $request1 = $this->createRequest(['name' => 'Taylor']);
        $request1->validateResolved();

        $request2 = $this->createRequest(['name' => 'Taylor']);
        $request2->validateResolved();

        $reflection = new ReflectionProperty(FormRequest::class, 'failOnUnknownFieldsByClass');
        $cache = $reflection->getValue();

        $this->assertArrayHasKey(FoundationTestFormRequestStub::class, $cache);
        $this->assertCount(1, $cache);
    }

    public function testUnknownFieldSettingIsCachedIndependentlyPerSubclass(): void
    {
        FormRequest::flushState();

        $payload = ['name' => 'Taylor', 'email' => 'taylor@example.com'];
        $this->createRequest($payload, RequestInheritingValidationSettings::class)->validateResolved();
        $this->createRequest($payload, RequestAllowingUnknownFields::class)->validateResolved();

        $reflection = new ReflectionProperty(FormRequest::class, 'failOnUnknownFieldsByClass');
        $cache = $reflection->getValue();

        $this->assertTrue($cache[RequestInheritingValidationSettings::class]);
        $this->assertFalse($cache[RequestAllowingUnknownFields::class]);
        $this->assertCount(2, $cache);
    }

    public function testFlushStateClearsUnknownFieldSettings(): void
    {
        $request = $this->createRequest(['name' => 'Taylor']);
        $request->validateResolved();

        $reflection = new ReflectionProperty(FormRequest::class, 'failOnUnknownFieldsByClass');
        $this->assertNotEmpty($reflection->getValue());

        FormRequest::flushState();

        $this->assertEmpty($reflection->getValue());
    }
}

class FoundationTestFormRequestStub extends FormRequest
{
    public function rules(): array
    {
        return ['name' => 'required'];
    }

    public function authorize(): bool
    {
        return true;
    }
}

class FoundationTestFormRequestWithExceptionInstance extends FormRequest
{
    public function rules(): array
    {
        return ['name' => 'required'];
    }

    public function withValidator(ValidationValidator $validator): void
    {
        $validator->setException(new ValidationException($validator));
    }
}

class FoundationTestFormRequestNestedStub extends FormRequest
{
    public function rules(): array
    {
        return ['nested.foo' => 'required', 'array.*' => 'integer'];
    }

    public function authorize(): bool
    {
        return true;
    }
}

class FoundationTestFormRequestNestedChildStub extends FormRequest
{
    public function rules(): array
    {
        return ['nested.foo' => 'required'];
    }

    public function authorize(): bool
    {
        return true;
    }
}

class FoundationTestFormRequestNestedArrayStub extends FormRequest
{
    public function rules(): array
    {
        return ['nested.*.bar' => 'required'];
    }

    public function authorize(): bool
    {
        return true;
    }
}

class FoundationTestFormRequestTwiceStub extends FormRequest
{
    public static int $count = 0;

    public function rules(): array
    {
        return ['name' => 'required'];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator) {
            ++self::$count;
        });
    }

    public function authorize(): bool
    {
        return true;
    }
}

class FoundationTestFormRequestForbiddenStub extends FormRequest
{
    public function authorize(): bool
    {
        return false;
    }
}

class FoundationTestFormRequestHooks extends FormRequest
{
    public function rules(): array
    {
        return ['name' => 'required'];
    }

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->replace(['name' => 'Taylor']);
    }

    protected function passedValidation(): void
    {
        $this->replace(['name' => 'Adam']);
    }
}

class FoundationTestFormRequestForbiddenWithResponseStub extends FormRequest
{
    public function authorize(): Response
    {
        return Response::deny('foo');
    }
}

class FoundationTestFormRequestPassesWithResponseStub extends FormRequest
{
    public function rules(): array
    {
        return [];
    }

    public function authorize(): Response
    {
        return Response::allow('baz');
    }
}

#[ErrorBag('login')]
abstract class RequestWithErrorBagAttribute extends FormRequest
{
}

class FoundationTestFormRequestWithErrorBag extends FoundationTestFormRequestStub
{
    protected string $errorBag = 'login';
}

#[FailOnUnknownFields]
abstract class ParentFormRequest extends FormRequest
{
    protected string $errorBag = 'parent';

    protected ?string $redirect = '/parent';

    protected bool $stopOnFirstFailure = true;

    /**
     * Get the validation rules.
     */
    public function rules(): array
    {
        return ['name' => 'required', 'email' => 'required'];
    }

    /**
     * Determine whether the request is authorized.
     */
    public function authorize(): bool
    {
        return true;
    }
}

class RequestInheritingValidationSettings extends ParentFormRequest
{
}

#[FailOnUnknownFields(false)]
class RequestAllowingUnknownFields extends ParentFormRequest
{
    protected string $errorBag = 'child';

    protected ?string $redirect = null;

    protected ?string $redirectRoute = 'child.route';
}

class RequestWithCustomRedirect extends ParentFormRequest
{
    protected string $errorBag = 'child';

    protected ?string $redirect = '/child';

    protected bool $stopOnFirstFailure = false;
}

class RequestWithRouteRedirect extends RequestWithCustomRedirect
{
    protected ?string $redirect = null;

    protected ?string $redirectRoute = 'grandchild.route';
}

class InvokableAfterValidationRule
{
    public function __construct(private mixed $value)
    {
    }

    public function __invoke(Validator $validator): void
    {
        $validator->errors()->add('invokable', $this->value);
    }
}

class AfterValidationRule
{
    public function __construct(private mixed $value)
    {
    }

    public function after(Validator $validator): void
    {
        $validator->errors()->add('after', $this->value);
    }
}

class InjectedDependency
{
    public function __construct(public mixed $value)
    {
    }
}

class FoundationTestFormRequestWithoutRulesMethod extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }
}

class FoundationTestFormRequestWithGetRules extends FormRequest
{
    public static string $useRuleSet = 'a';

    protected function validationRules(): array
    {
        if (self::$useRuleSet === 'a') {
            return [
                'a' => ['required', 'int', 'min:1'],
            ];
        }
        return [
            'a' => ['required', 'int', 'min:2'],
        ];
    }
}

#[FailOnUnknownFields]
class FoundationTestFormRequestFailOnUnknownFieldsStub extends FormRequest
{
    public function rules(): array
    {
        return ['name' => 'required'];
    }

    public function authorize(): bool
    {
        return true;
    }
}

#[FailOnUnknownFields(false)]
class FoundationTestFormRequestSkipUnknownFieldsFailureStub extends FormRequest
{
    public function rules(): array
    {
        return ['name' => 'required'];
    }

    public function authorize(): bool
    {
        return true;
    }
}

#[FailOnUnknownFields]
class FoundationTestFormRequestFailOnUnknownFieldsWithWildcardStub extends FormRequest
{
    public function rules(): array
    {
        return ['items.*.id' => 'required'];
    }

    public function authorize(): bool
    {
        return true;
    }
}

#[FailOnUnknownFields]
class FoundationTestFormRequestFailOnUnknownFieldsSingleSegmentWildcardStub extends FormRequest
{
    public function rules(): array
    {
        return ['items.*' => 'array'];
    }

    public function authorize(): bool
    {
        return true;
    }
}

#[FailOnUnknownFields]
class FoundationTestFormRequestFailOnUnknownFieldsWithOpaqueArraysStub extends FormRequest
{
    public function rules(): array
    {
        return [
            'meta' => 'array',
            'tags' => 'array',
        ];
    }

    public function authorize(): bool
    {
        return true;
    }
}

#[FailOnUnknownFields]
class FoundationTestFormRequestFailOnUnknownFieldsLiteralDotStub extends FormRequest
{
    /**
     * Get the validation rules.
     */
    public function rules(): array
    {
        return ['profile.name' => 'sometimes|integer'];
    }

    /**
     * Determine whether the request is authorized.
     */
    public function authorize(): bool
    {
        return true;
    }
}

#[FailOnUnknownFields]
class FoundationTestFormRequestFailOnUnknownFieldsEscapedDotStub extends FormRequest
{
    /**
     * Get the validation rules.
     */
    public function rules(): array
    {
        return ['profile\.name' => 'sometimes|string'];
    }

    /**
     * Determine whether the request is authorized.
     */
    public function authorize(): bool
    {
        return true;
    }
}

#[FailOnUnknownFields]
class FoundationTestFormRequestFailOnUnknownFieldsSometimesWildcardStub extends FormRequest
{
    /**
     * Get the validation rules.
     */
    public function rules(): array
    {
        return ['items.*.id' => 'sometimes|integer'];
    }

    /**
     * Determine whether the request is authorized.
     */
    public function authorize(): bool
    {
        return true;
    }
}

#[FailOnUnknownFields]
class FoundationTestFormRequestFailOnUnknownFieldsSometimesSingleSegmentWildcardStub extends FormRequest
{
    /**
     * Get the validation rules.
     */
    public function rules(): array
    {
        return ['items.*' => 'sometimes|integer'];
    }

    /**
     * Determine whether the request is authorized.
     */
    public function authorize(): bool
    {
        return true;
    }
}

#[FailOnUnknownFields]
class FoundationTestFormRequestFailOnUnknownFieldsNestedStub extends FormRequest
{
    public function rules(): array
    {
        return ['user.name' => 'required'];
    }

    public function authorize(): bool
    {
        return true;
    }
}

#[FailOnUnknownFields]
class FoundationTestFormRequestFailOnUnknownFieldsPrepareForValidationStub extends FormRequest
{
    public function rules(): array
    {
        return ['name' => 'required'];
    }

    protected function prepareForValidation(): void
    {
        $this->replace(['name' => $this->input('full_name')]);
    }

    public function authorize(): bool
    {
        return true;
    }
}

#[FailOnUnknownFields]
class FoundationTestFormRequestFailOnUnknownFieldsValidationDataOverrideStub extends FormRequest
{
    public function rules(): array
    {
        return ['name' => 'required'];
    }

    public function validationData(): array
    {
        return ['name' => $this->input('name')];
    }

    public function authorize(): bool
    {
        return true;
    }
}

#[FailOnUnknownFields]
class FoundationTestFormRequestFailOnUnknownFieldsWildcardValidationDataOverrideStub extends FormRequest
{
    public function rules(): array
    {
        return ['items.*.id' => 'required'];
    }

    public function validationData(): array
    {
        return ['items' => [$this->input('items.0')]];
    }

    public function authorize(): bool
    {
        return true;
    }
}

#[FailOnUnknownFields]
class FoundationTestFormRequestFailOnUnknownFieldsStopOnFirstFailureStub extends FormRequest
{
    protected bool $stopOnFirstFailure = true;

    public function rules(): array
    {
        return ['name' => 'required'];
    }

    public function authorize(): bool
    {
        return true;
    }
}

class FoundationTestFormRequestConfirmedFieldStub extends FormRequest
{
    public function rules(): array
    {
        return ['password' => 'required|confirmed'];
    }

    public function authorize(): bool
    {
        return true;
    }
}

class FoundationTestFormRequestCustomConfirmedFieldStub extends FormRequest
{
    public function rules(): array
    {
        return ['password' => 'required|confirmed:repeat_password'];
    }

    public function authorize(): bool
    {
        return true;
    }
}

class FoundationTestFormRequestUnconfirmedFieldStub extends FormRequest
{
    public function rules(): array
    {
        return ['password' => 'required'];
    }

    public function authorize(): bool
    {
        return true;
    }
}

class FoundationTestFormRequestDynamicRulesStub extends FormRequest
{
    public function rules(): array
    {
        return ['name' => 'required'];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->sometimes('nickname', 'required', fn () => true);
    }

    public function authorize(): bool
    {
        return true;
    }
}

class FoundationTestFormRequestPrecognitiveStub extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required',
            'email' => 'required|email',
        ];
    }

    public function authorize(): bool
    {
        return true;
    }
}
