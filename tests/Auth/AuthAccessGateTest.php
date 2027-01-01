<?php

declare(strict_types=1);

namespace Hypervel\Tests\Auth;

use Closure;
use Hypervel\Auth\Access\AuthorizationException;
use Hypervel\Auth\Access\Events\GateEvaluated;
use Hypervel\Auth\Access\Gate;
use Hypervel\Auth\Access\HandlesAuthorization;
use Hypervel\Auth\Access\Response;
use Hypervel\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Events\Dispatcher as EventDispatcher;
use Hypervel\Support\Testing\Fakes\EventFake;
use Hypervel\Tests\Auth\Fixtures\AbilitiesEnum;
use Hypervel\Tests\Auth\Fixtures\ChildOfDummyWithUsePolicy;
use Hypervel\Tests\Auth\Fixtures\DummyWithoutUsePolicy;
use Hypervel\Tests\Auth\Fixtures\DummyWithUsePolicy;
use Hypervel\Tests\Auth\Fixtures\DummyWithUsePolicyPolicy;
use Hypervel\Tests\Auth\Fixtures\SubDummyWithUsePolicy;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClassConstant;
use ReflectionParameter;
use ReflectionProperty;
use stdClass;
use TypeError;

use function class_alias;
use function count;
use function gc_collect_cycles;

class AuthAccessGateTest extends TestCase
{
    use VerifiesDoubles;

    public function testBasicClosuresCanBeDefined(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('foo', function ($user) {
            return true;
        });
        $gate->define('bar', function ($user) {
            return false;
        });

        $this->assertTrue($gate->check('foo'));
        $this->assertFalse($gate->check('bar'));
    }

    public function testBeforeCanTakeAnArrayCallbackAsObject(): void
    {
        $gate = new Gate(new Container, function () {
        });

        $gate->before([new AccessGateTestBeforeCallback, 'allowEverything']);

        $this->assertTrue($gate->check('anything'));
    }

    public function testBeforeCanTakeAnArrayCallbackAsObjectStatic(): void
    {
        $gate = new Gate(new Container, function () {
        });

        $gate->before([new AccessGateTestBeforeCallback, 'allowEverythingStatically']);

        $this->assertTrue($gate->check('anything'));
    }

    public function testBeforeCanTakeAnArrayCallbackWithStaticMethod(): void
    {
        foreach ([
            [AccessGateTestBeforeCallback::class, 'allowEverythingStatically'],
            AccessGateTestBeforeCallback::allowEverythingStatically(...),
        ] as $callback) {
            $gate = new Gate(new Container, function () {
            });

            $gate->before($callback);

            $this->assertTrue($gate->check('anything'));
        }
    }

    public function testBeforeCanAllowGuests(): void
    {
        $gate = new Gate(new Container, function () {
        });

        $gate->before(function (?stdClass $user): Response {
            return Response::allow();
        });

        $this->assertTrue($gate->check('anything'));
    }

    public function testAfterCanAllowGuests(): void
    {
        $gate = new Gate(new Container, function () {
        });

        $gate->after(function (?stdClass $user): Response {
            return Response::allow();
        });

        $this->assertTrue($gate->check('anything'));
    }

    public function testClosuresCanAllowGuestUsers(): void
    {
        $gate = new Gate(new Container, function () {
        });

        $gate->define('foo', function (?stdClass $user) {
            return true;
        });

        $gate->define('bar', function (stdClass $user) {
            return false;
        });

        $this->assertTrue($gate->check('foo'));
        $this->assertFalse($gate->check('bar'));
    }

    public function testInvokableObjectsCanAllowGuestsAcrossCallbackPaths(): void
    {
        $callback = new AccessGateTestGuestCallback;

        $abilityGate = new Gate(new Container, fn () => null);
        $abilityGate->define('guest', $callback);

        $beforeGate = new Gate(new Container, fn () => null);
        $beforeGate->before($callback);

        $afterGate = new Gate(new Container, fn () => null);
        $afterGate->define('denied', fn () => false);
        $afterGate->after($callback);

        $this->assertTrue($abilityGate->check('guest'));
        $this->assertTrue($beforeGate->check('undefined'));
        $this->assertTrue($afterGate->check('denied'));
    }

    public function testStaticStringCallbacksCanAllowGuests(): void
    {
        $gate = new Gate(new Container, fn () => null);
        $gate->define('guest', AccessGateTestStaticGuestCallback::class . '::allow');

        $this->assertTrue($gate->check('guest'));
    }

    public function testRedefiningAnAbilityReplacesItsGuestEligibility(): void
    {
        $gate = new Gate(new Container, fn () => null);
        $gate->define('view', AccessGateTestGuestCallback::class . '@__invoke');
        $gate->define('view', fn (stdClass $user) => true);

        $this->assertFalse($gate->forUser(null)->allows('view'));
        $this->assertTrue($gate->forUser(new stdClass)->allows('view'));
    }

    public function testDeniedClassMethodsAreNotRecheckedAsClosures(): void
    {
        $gate = new class(new Container, fn () => null) extends Gate {
            /**
             * Allow guests to run callbacks regardless of their signature.
             */
            protected function callbackAllowsGuests(callable $callback): bool
            {
                return true;
            }
        };
        $gate->define('edit', AccessGateTestResource::class . '@create');

        $this->assertFalse($gate->allows('edit'));
    }

    public function testCustomGuestChecksAreIsolatedForMethodsAndObjectCallbacks(): void
    {
        $gate = new Gate(new Container, fn () => null);
        $custom = new class(new Container, fn () => null) extends Gate {
            public bool $allowGuests = false;

            /**
             * Use the current gate's guest setting.
             */
            protected function parameterAllowsGuests(ReflectionParameter $parameter): bool
            {
                return $this->allowGuests;
            }
        };

        foreach ([AccessGateTestGuestCallback::class . '@__invoke', new AccessGateTestGuestCallback] as $callback) {
            $gate->define('view', $callback);
            $custom->define('view', $callback);

            $custom->allowGuests = false;
            $this->assertFalse($custom->allows('view'));
            $this->assertTrue($gate->allows('view'));
            $this->assertFalse($custom->allows('view'));
            $custom->allowGuests = true;
            $this->assertTrue($custom->allows('view'));
        }
    }

    public function testGuestChecksCanResolveAnAliasDefinedAfterTheFirstCheck(): void
    {
        $alias = __NAMESPACE__ . '\LateGuestCallback';
        $gate = new Gate(new Container, fn () => null);
        $gate->define('view', $alias . '@__invoke');

        $this->assertFalse($gate->allows('view'));
        class_alias(AccessGateTestGuestCallback::class, $alias);
        $this->assertTrue($gate->allows('view'));
        $this->assertSame([], (new ReflectionProperty(Gate::class, 'guestMethodCache'))->getValue());
    }

    public function testDynamicPolicyChecksRetainOnlyDeclaredGuestMethodsAndBoundedDashedNames(): void
    {
        $gate = new Gate(new Container, fn () => null);
        $policy = new class {
            /**
             * Allow guests to view history.
             */
            public function viewHistory(?stdClass $user): bool
            {
                return true;
            }

            /**
             * Handle dynamic abilities for signed-in users.
             */
            public function __call(string $method, array $arguments): bool
            {
                return true;
            }
        };
        $document = new stdClass;
        $gate->policy(stdClass::class, $policy::class);
        $limit = (new ReflectionClassConstant(Gate::class, 'MAX_ABILITY_METHODS'))->getValue();
        $names = new ReflectionProperty(Gate::class, 'abilityMethodCache');
        $methods = new ReflectionProperty(Gate::class, 'guestMethodCache');

        $this->assertTrue($gate->allows('view-history', $document));
        $this->assertTrue($gate->allows('viewHISTORY', $document));
        $this->assertSame(['view-history' => 'viewHistory'], $names->getValue());

        for ($i = 0; $i < $limit; ++$i) {
            $gate->allows("report-{$i}", $document);
        }

        $this->assertLessThanOrEqual($limit, count($names->getValue()));
        $this->assertArrayNotHasKey('view-history', $names->getValue());
        $this->assertTrue($gate->allows('view-history', $document));
        $this->assertSame([$policy::class . '::viewHistory' => true], $methods->getValue());
    }

    public function testObjectCallableGuestResultIsWeaklyCachedByIdentity(): void
    {
        $callback = new AccessGateTestGuestCallback;
        $gate = new AccessGateTestInspectableGate(new Container, fn () => null);
        $gate->define('guest', $callback);

        $this->assertTrue($gate->check('guest'));
        $this->assertTrue($gate->check('guest'));
        $this->assertSame(1, AccessGateTestInspectableGate::guestCallbackCacheCount());

        unset($callback, $gate);
        gc_collect_cycles();

        $this->assertSame(0, AccessGateTestInspectableGate::guestCallbackCacheCount());
    }

    public function testPoliciesCanAllowGuests(): void
    {
        unset($_SERVER['__laravel.testBefore']);

        $gate = new Gate(new Container, function () {
        });

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyThatAllowsGuests::class);

        $this->assertTrue($gate->check('edit', new AccessGateTestDummy));
        $this->assertFalse($gate->check('update', new AccessGateTestDummy));
        $this->assertTrue($_SERVER['__laravel.testBefore']);

        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyThatAllowsGuests::class);

        $this->assertTrue($gate->check('edit', new AccessGateTestDummy));
        $this->assertTrue($gate->check('update', new AccessGateTestDummy));

        unset($_SERVER['__laravel.testBefore']);
    }

    public function testPolicyBeforeNotCalledWithGuestsIfItDoesntAllowThem(): void
    {
        $_SERVER['__laravel.testBefore'] = false;

        $gate = new Gate(new Container, function () {
        });

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithNonGuestBefore::class);

        $this->assertTrue($gate->check('edit', new AccessGateTestDummy));
        $this->assertFalse($gate->check('update', new AccessGateTestDummy));
        $this->assertFalse($_SERVER['__laravel.testBefore']);

        unset($_SERVER['__laravel.testBefore']);
    }

    public function testBeforeAndAfterCallbacksCanAllowGuests(): void
    {
        $_SERVER['__laravel.gateBefore'] = false;
        $_SERVER['__laravel.gateBefore2'] = false;
        $_SERVER['__laravel.gateAfter'] = false;
        $_SERVER['__laravel.gateAfter2'] = false;

        $gate = new Gate(new Container, function () {
        });

        $gate->before(function (?stdClass $user) {
            $_SERVER['__laravel.gateBefore'] = true;
        });

        $gate->after(function (?stdClass $user) {
            $_SERVER['__laravel.gateAfter'] = true;
        });

        $gate->before(function (stdClass $user) {
            $_SERVER['__laravel.gateBefore2'] = true;
        });

        $gate->after(function (stdClass $user) {
            $_SERVER['__laravel.gateAfter2'] = true;
        });

        $gate->define('foo', function ($user = null) {
            return true;
        });

        $this->assertTrue($gate->check('foo'));

        $this->assertTrue($_SERVER['__laravel.gateBefore']);
        $this->assertFalse($_SERVER['__laravel.gateBefore2']);
        $this->assertTrue($_SERVER['__laravel.gateAfter']);
        $this->assertFalse($_SERVER['__laravel.gateAfter2']);

        unset(
            $_SERVER['__laravel.gateBefore'],
            $_SERVER['__laravel.gateBefore2'],
            $_SERVER['__laravel.gateAfter'],
            $_SERVER['__laravel.gateAfter2']
        );
    }

    public function testResourceGatesCanBeDefined(): void
    {
        $gate = $this->getBasicGate();

        $gate->resource('test', AccessGateTestResource::class);

        $dummy = new AccessGateTestDummy;

        $this->assertTrue($gate->check('test.view'));
        $this->assertTrue($gate->check('test.create'));
        $this->assertTrue($gate->check('test.update', $dummy));
        $this->assertTrue($gate->check('test.delete', $dummy));
    }

    public function testCustomResourceGatesCanBeDefined(): void
    {
        $gate = $this->getBasicGate();

        $abilities = [
            'ability1' => 'foo',
            'ability2' => 'bar',
        ];

        $gate->resource('test', AccessGateTestCustomResource::class, $abilities);

        $this->assertTrue($gate->check('test.ability1'));
        $this->assertTrue($gate->check('test.ability2'));
    }

    public function testBeforeCallbacksCanOverrideResultIfNecessary(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('foo', function ($user) {
            return true;
        });
        $gate->before(function ($user, $ability) {
            $this->assertSame('foo', $ability);

            return Response::deny();
        });

        $this->assertFalse($gate->check('foo'));
    }

    public function testBeforeCannotGrantAccessWithABoolean(): void
    {
        $gate = $this->getBasicGate();
        $gate->before(fn () => true);

        $this->expectException(TypeError::class);
        $gate->check('missing');
    }

    public function testAfterRejectsABooleanEvenWhenTheAbilityAlreadyDecided(): void
    {
        $gate = $this->getBasicGate();
        $gate->define('edit', fn () => false);
        $gate->after(fn () => true);

        $this->expectException(TypeError::class);
        $gate->check('edit');
    }

    public function testBeforeCallbacksDontInterruptGateCheckIfNoValueIsReturned(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('foo', function ($user) {
            return true;
        });
        $gate->before(function () {
        });

        $this->assertTrue($gate->check('foo'));
    }

    public function testAfterCallbacksAreCalledWithResult(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('foo', function ($user) {
            return true;
        });

        $gate->define('bar', function ($user) {
            return false;
        });

        $gate->after(function ($user, $ability, $result) {
            if ($ability === 'foo') {
                $this->assertTrue($result, 'After callback on `foo` should receive true as result');
            } elseif ($ability === 'bar') {
                $this->assertFalse($result, 'After callback on `bar` should receive false as result');
            } else {
                $this->assertNull($result, 'After callback on `missing` should receive null as result');
            }
        });

        $this->assertTrue($gate->check('foo'));
        $this->assertFalse($gate->check('bar'));
        $this->assertFalse($gate->check('missing'));
    }

    public function testAfterCallbacksCanAllowIfNull(): void
    {
        $gate = $this->getBasicGate();

        $gate->after(fn (): Response => Response::allow());

        $this->assertTrue($gate->allows('null'));
    }

    public function testAfterCallbacksDoNotOverridePreviousResult(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('deny', function ($user) {
            return false;
        });

        $gate->define('allow', function ($user) {
            return true;
        });

        $gate->after(function ($user, $ability, $result) {
            return $result ? Response::deny() : Response::allow();
        });

        $this->assertTrue($gate->allows('allow'));
        $this->assertTrue($gate->denies('deny'));
    }

    public function testAfterCallbacksDoNotOverrideEachOther(): void
    {
        $gate = $this->getBasicGate();

        $gate->after(function ($user, $ability, $result) {
            return $ability === 'allow' ? Response::allow() : Response::deny();
        });

        $gate->after(function ($user, $ability, $result) {
            return $result->allowed() ? Response::deny() : Response::allow();
        });

        $this->assertTrue($gate->allows('allow'));
        $this->assertTrue($gate->denies('deny'));
    }

    public function testCanDefineGatesUsingBackedEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(AbilitiesEnum::ViewDashboard, function ($user) {
            return true;
        });

        $this->assertTrue($gate->allows('view-dashboard'));
    }

    public function testBackedEnumInAllows(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(AbilitiesEnum::ViewDashboard, function ($user) {
            return true;
        });

        $this->assertTrue($gate->allows(AbilitiesEnum::ViewDashboard));
    }

    public function testBackedEnumInDenies(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(AbilitiesEnum::ViewDashboard, function ($user) {
            return false;
        });

        $this->assertTrue($gate->denies(AbilitiesEnum::ViewDashboard));
    }

    public function testArrayAbilitiesInAllows(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('allow_1', function ($user) {
            return true;
        });
        $gate->define('allow_2', function ($user) {
            return true;
        });
        $gate->define(AbilitiesEnum::ViewDashboard, function ($user) {
            return true;
        });
        $gate->define('deny', function ($user) {
            return false;
        });

        $this->assertTrue($gate->allows(['allow_1']));
        $this->assertTrue($gate->allows(['allow_1', 'allow_2', AbilitiesEnum::ViewDashboard]));
        $this->assertFalse($gate->allows(['allow_1', 'allow_2', 'deny']));
        $this->assertFalse($gate->allows(['deny', 'allow_1', 'allow_2']));
    }

    public function testArrayAbilitiesInDenies(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('deny_1', function ($user) {
            return false;
        });
        $gate->define('deny_2', function ($user) {
            return false;
        });
        $gate->define(AbilitiesEnum::ViewDashboard, function ($user) {
            return false;
        });
        $gate->define('allow', function ($user) {
            return true;
        });

        $this->assertTrue($gate->denies(['deny_1']));
        $this->assertTrue($gate->denies(['deny_1', 'deny_2', AbilitiesEnum::ViewDashboard]));
        $this->assertTrue($gate->denies(['deny_1', 'allow']));
        $this->assertTrue($gate->denies(['allow', 'deny_1']));
        $this->assertFalse($gate->denies(['allow']));
    }

    public function testCurrentUserThatIsOnGateAlwaysInjectedIntoClosureCallbacks(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('foo', function ($user) {
            $this->assertSame(1, $user->id);

            return true;
        });

        $this->assertTrue($gate->check('foo'));
    }

    public function testASingleArgumentCanBePassedWhenCheckingAbilities(): void
    {
        $gate = $this->getBasicGate();

        $dummy = new AccessGateTestDummy;

        $gate->before(function ($user, $ability, array $arguments) use ($dummy) {
            $this->assertCount(1, $arguments);
            $this->assertSame($dummy, $arguments[0]);
        });

        $gate->define('foo', function ($user, $x) use ($dummy) {
            $this->assertSame($dummy, $x);

            return true;
        });

        $gate->after(function ($user, $ability, $result, array $arguments) use ($dummy) {
            $this->assertCount(1, $arguments);
            $this->assertSame($dummy, $arguments[0]);
        });

        $this->assertTrue($gate->check('foo', $dummy));
    }

    #[TestWith([0])]
    #[TestWith([false])]
    #[TestWith([['tenant' => 7]])]
    public function testGateCallbacksAcceptNonModelArguments(mixed $value): void
    {
        $gate = $this->getBasicGate();
        $gate->define('check-data', function ($user, mixed $argument) use ($value): bool {
            $this->assertSame($value, $argument);

            return true;
        });

        $this->assertTrue($gate->allows('check-data', [$value]));
    }

    public function testMultipleArgumentsCanBePassedWhenCheckingAbilities(): void
    {
        $gate = $this->getBasicGate();

        $dummy1 = new AccessGateTestDummy;
        $dummy2 = new AccessGateTestDummy;

        $gate->before(function ($user, $ability, array $arguments) use ($dummy1, $dummy2) {
            $this->assertCount(2, $arguments);
            $this->assertSame([$dummy1, $dummy2], $arguments);
        });

        $gate->define('foo', function ($user, $x, $y) use ($dummy1, $dummy2) {
            $this->assertSame($dummy1, $x);
            $this->assertSame($dummy2, $y);

            return true;
        });

        $gate->after(function ($user, $ability, $result, array $arguments) use ($dummy1, $dummy2) {
            $this->assertCount(2, $arguments);
            $this->assertSame([$dummy1, $dummy2], $arguments);
        });

        $this->assertTrue($gate->check('foo', [$dummy1, $dummy2]));
    }

    public function testClassesCanBeDefinedAsCallbacksUsingAtNotation(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('foo', AccessGateTestClass::class . '@foo');

        $this->assertTrue($gate->check('foo'));
    }

    public function testInvokableClassesCanBeDefined(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('foo', AccessGateTestInvokableClass::class);

        $this->assertTrue($gate->check('foo'));
    }

    public function testGatesCanBeDefinedUsingAnArrayCallback(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('foo', [new AccessGateTestStaticClass, 'foo']);

        $this->assertTrue($gate->check('foo'));
    }

    public function testGatesCanBeDefinedUsingAnArrayCallbackWithStaticMethod(): void
    {
        foreach ([
            [AccessGateTestStaticClass::class, 'foo'],
            AccessGateTestStaticClass::foo(...),
        ] as $callback) {
            $gate = $this->getBasicGate();

            $gate->define('foo', $callback);

            $this->assertTrue($gate->check('foo'));
        }
    }

    public function testPolicyClassesCanBeDefinedToHandleChecksForGivenType(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicy::class);

        $this->assertTrue($gate->check('update', new AccessGateTestDummy));
    }

    public function testPolicyClassesHandleChecksForAllSubtypes(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicy::class);

        $this->assertTrue($gate->check('update', new AccessGateTestSubDummy));
    }

    public function testPolicyClassesHandleChecksForInterfaces(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummyInterface::class, AccessGateTestPolicy::class);

        $this->assertTrue($gate->check('update', new AccessGateTestSubDummy));
    }

    public function testPolicyConvertsDashToCamel(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicy::class);

        $this->assertTrue($gate->check('update-dash', new AccessGateTestDummy));
    }

    public function testPolicyDefaultToFalseIfMethodDoesNotExistAndGateDoesNotExist(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicy::class);

        $this->assertFalse($gate->check('nonexistent_method', new AccessGateTestDummy));
    }

    public function testPolicyClassesCanBeDefinedToHandleChecksForGivenClassName(): void
    {
        $gate = $this->getBasicGate(true);

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicy::class);

        $this->assertTrue($gate->check('create', [AccessGateTestDummy::class, true]));
    }

    public function testPoliciesMayHaveBeforeMethodsToOverrideChecks(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithBefore::class);

        $this->assertTrue($gate->check('update', new AccessGateTestDummy));
    }

    public function testPoliciesAlwaysOverrideClosuresWithSameName(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('update', function () {
            $this->fail();
        });

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicy::class);

        $this->assertTrue($gate->check('update', new AccessGateTestDummy));
    }

    public function testPoliciesDeferToGatesIfMethodDoesNotExist(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('nonexistent_method', function ($user) {
            return true;
        });

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicy::class);

        $this->assertTrue($gate->check('nonexistent_method', new AccessGateTestDummy));
    }

    public function testForUserMethodAttachesANewUserToANewGateInstance(): void
    {
        $gate = $this->getBasicGate();

        // Assert that the callback receives the new user with ID of 2 instead of ID of 1...
        $gate->define('foo', function ($user) {
            $this->assertSame(2, $user->id);

            return true;
        });

        $this->assertTrue($gate->forUser((object) ['id' => 2])->check('foo'));
    }

    public function testForUserMethodAttachesANewUserToANewGateInstanceWithGuessCallback(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('foo', function () {
            return true;
        });

        $counter = 0;
        $guesserCallback = function () use (&$counter) {
            ++$counter;
        };
        $gate->guessPolicyNamesUsing($guesserCallback);
        $gate->getPolicyFor('fooClass');
        $this->assertSame(1, $counter);

        // now the guesser callback should be present on the new gate as well
        $newGate = $gate->forUser((object) ['id' => 1]);

        $newGate->getPolicyFor('fooClass');
        $this->assertSame(2, $counter);

        $newGate->getPolicyFor('fooClass');
        $this->assertSame(3, $counter);
    }

    public function testForUserMethodPreservesGuestStringCallbacks(): void
    {
        $gate = new Gate(new Container, fn (): null => null);
        $gate->define('guest', AccessGateTestGuestCallback::class . '@__invoke');

        $this->assertTrue($gate->allows('guest'));
        $this->assertTrue($gate->forUser(null)->allows('guest'));
    }

    public function testForUserMethodPreservesDefaultDenialResponse(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('view-secret', fn (): bool => false);
        $gate->defaultDenialResponse(Response::denyAsNotFound('Not found'));

        $response = $gate->forUser((object) ['id' => 2])->inspect('view-secret');

        $this->assertTrue($response->denied());
        $this->assertSame('Not found', $response->message());
        $this->assertSame(404, $response->status());
    }

    #[DataProvider('notCallableDataProvider')]
    public function testDefineSecondParameterShouldBeStringOrCallable($callback): void
    {
        $this->expectException(InvalidArgumentException::class);

        $gate = $this->getBasicGate();

        $gate->define('foo', $callback);
    }

    /**
     * @return array
     */
    public static function notCallableDataProvider()
    {
        // int, stdClass, and float are rejected by PHP's type system before
        // reaching the InvalidArgumentException check. Only empty array
        // passes the array|callable|string union and hits the runtime check.
        return [
            [[]],
        ];
    }

    public function testAuthorizeThrowsUnauthorizedException(): void
    {
        $this->expectExceptionObject(new AuthorizationException('You are not an admin.', 0));

        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicy::class);

        $gate->authorize('create', new AccessGateTestDummy);
    }

    public function testAuthorizeThrowsUnauthorizedExceptionWithCustomStatusCode(): void
    {
        $this->expectExceptionObject(new AuthorizationException('Not allowed to view as it is not published.', 'unpublished'));

        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithCode::class);

        $gate->authorize('view', new AccessGateTestDummy);
    }

    public function testAuthorizeWithPolicyThatReturnsDeniedResponseObjectThrowsException(): void
    {
        $this->expectExceptionObject(new AuthorizationException('Not allowed.', 'some_code'));

        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithDeniedResponseObject::class);

        $gate->authorize('create', new AccessGateTestDummy);
    }

    public function testPolicyThatThrowsAuthorizationExceptionIsCaughtInInspect(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyThrowingAuthorizationException::class);

        $response = $gate->inspect('create', new AccessGateTestDummy);

        $this->assertTrue($response->denied());
        $this->assertFalse($response->allowed());
        $this->assertSame('Not allowed.', $response->message());
        $this->assertSame('some_code', $response->code());
    }

    public function testAuthorizeReturnsAllowedResponse(): void
    {
        $gate = $this->getBasicGate(true);

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicy::class);

        $check = $gate->check('create', new AccessGateTestDummy);
        $response = $gate->authorize('create', new AccessGateTestDummy);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertNull($response->message());
        $this->assertTrue($check);
    }

    public function testResponseReturnsResponseWhenAbilityGranted(): void
    {
        $gate = $this->getBasicGate(true);

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithCode::class);

        $response = $gate->inspect('view', new AccessGateTestDummy);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertNull($response->message());
        $this->assertTrue($response->allowed());
        $this->assertFalse($response->denied());
        $this->assertNull($response->code());
    }

    public function testResponseReturnsResponseWhenAbilityDenied(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithCode::class);

        $response = $gate->inspect('view', new AccessGateTestDummy);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame('Not allowed to view as it is not published.', $response->message());
        $this->assertFalse($response->allowed());
        $this->assertTrue($response->denied());
        $this->assertSame('unpublished', $response->code());
    }

    public function testAuthorizeReturnsAnAllowedResponseForATruthyReturn(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicy::class);

        $response = $gate->authorize('update', new AccessGateTestDummy);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertNull($response->message());
    }

    public function testAllowIfAuthorizesTrue(): void
    {
        $response = $this->getBasicGate()->allowIf(true);

        $this->assertTrue($response->allowed());
    }

    public function testAllowIfAuthorizesTruthy(): void
    {
        $response = $this->getBasicGate()->allowIf('truthy');

        $this->assertTrue($response->allowed());
    }

    public function testAllowIfAuthorizesIfGuest(): void
    {
        $response = $this->getBasicGate()->forUser(null)->allowIf(true);

        $this->assertTrue($response->allowed());
    }

    public function testAllowIfAuthorizesCallbackTrue(): void
    {
        $response = $this->getBasicGate()->allowIf(function ($user) {
            $this->assertSame(1, $user->id);

            return true;
        }, 'foo', 'bar');

        $this->assertTrue($response->allowed());
        $this->assertSame('foo', $response->message());
        $this->assertSame('bar', $response->code());
    }

    public function testAllowIfAuthorizesResponseAllowed(): void
    {
        $response = $this->getBasicGate()->allowIf(Response::allow('foo', 'bar'));

        $this->assertTrue($response->allowed());
        $this->assertSame('foo', $response->message());
        $this->assertSame('bar', $response->code());
    }

    public function testAllowIfAuthorizesCallbackResponseAllowed(): void
    {
        $response = $this->getBasicGate()->allowIf(function () {
            return Response::allow('quz', 'qux');
        }, 'foo', 'bar');

        $this->assertTrue($response->allowed());
        $this->assertSame('quz', $response->message());
        $this->assertSame('qux', $response->code());
    }

    public function testAllowsIfCallbackAcceptsGuestsWhenAuthenticated(): void
    {
        $response = $this->getBasicGate()->allowIf(function (?stdClass $user = null) {
            return $user !== null;
        });

        $this->assertTrue($response->allowed());
    }

    public function testAllowIfCallbackAcceptsGuestsWhenUnauthenticated(): void
    {
        $gate = $this->getBasicGate()->forUser(null);

        $response = $gate->allowIf(function (?stdClass $user = null) {
            return $user === null;
        });

        $this->assertTrue($response->allowed());
    }

    public function testAllowIfThrowsExceptionWhenFalse(): void
    {
        $this->expectException(AuthorizationException::class);

        $this->getBasicGate()->allowIf(false);
    }

    public function testAllowIfThrowsExceptionWithIntegerCode(): void
    {
        try {
            $this->getBasicGate()->allowIf(false, 'foo', 403);
            $this->fail();
        } catch (AuthorizationException $e) {
            $this->assertSame('foo', $e->getMessage());
            $this->assertSame(403, $e->getCode());
            $this->assertSame(403, $e->response()->code());
        }
    }

    public function testAllowIfThrowsExceptionWhenCallbackFalse(): void
    {
        $this->expectExceptionObject(new AuthorizationException('foo', 'bar'));

        $this->getBasicGate()->allowIf(function (): bool {
            return false;
        }, 'foo', 'bar');
    }

    public function testAllowIfThrowsExceptionWhenResponseDenied(): void
    {
        $this->expectExceptionObject(new AuthorizationException('foo', 'bar'));

        $this->getBasicGate()->allowIf(Response::deny('foo', 'bar'));
    }

    public function testAllowIfThrowsExceptionWhenCallbackResponseDenied(): void
    {
        $this->expectExceptionObject(new AuthorizationException('quz', 'qux'));

        $this->getBasicGate()->allowIf(function (): Response {
            return Response::deny('quz', 'qux');
        }, 'foo', 'bar');
    }

    public function testAllowIfThrowsExceptionIfUnauthenticated(): void
    {
        $this->expectExceptionObject(new AuthorizationException('foo', 'bar'));

        $gate = $this->getBasicGate()->forUser(null);

        $gate->allowIf(function (): bool {
            return true;
        }, 'foo', 'bar');
    }

    public function testAllowIfThrowsExceptionIfAuthUserExpectedWhenGuest(): void
    {
        $this->expectExceptionObject(new AuthorizationException('foo', 'bar'));

        $gate = $this->getBasicGate()->forUser(null);

        $gate->allowIf(function (stdClass $user): bool {
            return true;
        }, 'foo', 'bar');
    }

    public function testDenyIfAuthorizesFalse(): void
    {
        $response = $this->getBasicGate()->denyIf(false);

        $this->assertTrue($response->allowed());
    }

    public function testDenyIfAuthorizesFalsy(): void
    {
        $response = $this->getBasicGate()->denyIf(0);

        $this->assertTrue($response->allowed());
    }

    public function testDenyIfAuthorizesIfGuest(): void
    {
        $response = $this->getBasicGate()->forUser(null)->denyIf(false);

        $this->assertTrue($response->allowed());
    }

    public function testDenyIfAuthorizesCallbackFalse(): void
    {
        $response = $this->getBasicGate()->denyIf(function ($user) {
            $this->assertSame(1, $user->id);

            return false;
        }, 'foo', 'bar');

        $this->assertTrue($response->allowed());
        $this->assertSame('foo', $response->message());
        $this->assertSame('bar', $response->code());
    }

    public function testDenyIfAuthorizesResponseAllowed(): void
    {
        $response = $this->getBasicGate()->denyIf(Response::allow('foo', 'bar'));

        $this->assertTrue($response->allowed());
        $this->assertSame('foo', $response->message());
        $this->assertSame('bar', $response->code());
    }

    public function testDenyIfAuthorizesCallbackResponseAllowed(): void
    {
        $response = $this->getBasicGate()->denyIf(function () {
            return Response::allow('quz', 'qux');
        }, 'foo', 'bar');

        $this->assertTrue($response->allowed());
        $this->assertSame('quz', $response->message());
        $this->assertSame('qux', $response->code());
    }

    public function testDenyIfCallbackAcceptsGuestsWhenAuthenticated(): void
    {
        $response = $this->getBasicGate()->denyIf(function (?stdClass $user = null) {
            return $user === null;
        });

        $this->assertTrue($response->allowed());
    }

    public function testDenyIfCallbackAcceptsGuestsWhenUnauthenticated(): void
    {
        $gate = $this->getBasicGate()->forUser(null);

        $response = $gate->denyIf(function (?stdClass $user = null) {
            return $user !== null;
        });

        $this->assertTrue($response->allowed());
    }

    public function testDenyIfThrowsExceptionWhenTrue(): void
    {
        $this->expectException(AuthorizationException::class);

        $this->getBasicGate()->denyIf(true);
    }

    public function testDenyIfThrowsExceptionWithIntegerCode(): void
    {
        try {
            $this->getBasicGate()->denyIf(true, 'foo', 403);
            $this->fail();
        } catch (AuthorizationException $e) {
            $this->assertSame('foo', $e->getMessage());
            $this->assertSame(403, $e->getCode());
            $this->assertSame(403, $e->response()->code());
        }
    }

    public function testDenyIfThrowsExceptionWhenCallbackTrue(): void
    {
        $this->expectExceptionObject(new AuthorizationException('foo', 'bar'));

        $this->getBasicGate()->denyIf(function (): bool {
            return true;
        }, 'foo', 'bar');
    }

    public function testDenyIfThrowsExceptionWhenResponseDenied(): void
    {
        $this->expectExceptionObject(new AuthorizationException('foo', 'bar'));

        $this->getBasicGate()->denyIf(Response::deny('foo', 'bar'));
    }

    public function testDenyIfThrowsExceptionWhenCallbackResponseDenied(): void
    {
        $this->expectExceptionObject(new AuthorizationException('quz', 'qux'));

        $this->getBasicGate()->denyIf(function (): Response {
            return Response::deny('quz', 'qux');
        }, 'foo', 'bar');
    }

    public function testDenyIfThrowsExceptionIfUnauthenticated(): void
    {
        $this->expectExceptionObject(new AuthorizationException('foo', 'bar'));

        $gate = $this->getBasicGate()->forUser(null);

        $gate->denyIf(function (): bool {
            return false;
        }, 'foo', 'bar');
    }

    public function testDenyIfThrowsExceptionIfAuthUserExpectedWhenGuest(): void
    {
        $this->expectExceptionObject(new AuthorizationException('foo', 'bar'));

        $gate = $this->getBasicGate()->forUser(null);

        $gate->denyIf(function (stdClass $user): bool {
            return false;
        }, 'foo', 'bar');
    }

    protected function getBasicGate($isAdmin = false)
    {
        return new Gate(new Container, function () use ($isAdmin) {
            return (object) ['id' => 1, 'isAdmin' => $isAdmin];
        });
    }

    public function testAnyAbilityCheckPassesIfAllPass(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithAllPermissions::class);

        $this->assertTrue($gate->any(['edit', 'update'], new AccessGateTestDummy));
    }

    public function testAnyAbilityCheckPassesIfAtLeastOnePasses(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithMixedPermissions::class);

        $this->assertTrue($gate->any(['edit', 'update'], new AccessGateTestDummy));
    }

    public function testAnyAbilityCheckFailsIfNonePass(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithNoPermissions::class);

        $this->assertFalse($gate->any(['edit', 'update'], new AccessGateTestDummy));
    }

    public function testNoneAbilityCheckPassesIfAllFail(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithNoPermissions::class);

        $this->assertTrue($gate->none(['edit', 'update'], new AccessGateTestDummy));
    }

    public function testEveryAbilityCheckPassesIfAllPass(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithAllPermissions::class);

        $this->assertTrue($gate->check(['edit', 'update'], new AccessGateTestDummy));
    }

    public function testEveryAbilityCheckFailsIfAtLeastOneFails(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithMixedPermissions::class);

        $this->assertFalse($gate->check(['edit', 'update'], new AccessGateTestDummy));
    }

    public function testEveryAbilityCheckFailsIfNonePass(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithNoPermissions::class);

        $this->assertFalse($gate->check(['edit', 'update'], new AccessGateTestDummy));
    }

    public function testAnyAbilitiesCheckUsingBackedEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithAllPermissions::class);

        $this->assertTrue($gate->any(['edit', AbilitiesEnum::Update], new AccessGateTestDummy));
    }

    public function testNoneAbilitiesCheckUsingBackedEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithNoPermissions::class);

        $this->assertTrue($gate->none(['edit', AbilitiesEnum::Update], new AccessGateTestDummy));
    }

    public function testAbilitiesCheckUsingBackedEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyWithAllPermissions::class);

        $this->assertTrue($gate->check(['edit', AbilitiesEnum::Update], new AccessGateTestDummy));
    }

    public function testDefineWithUnitEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(GateTestUnitEnum::ManageUsers, fn ($user) => true);

        // UnitEnum uses ->name, so key is 'ManageUsers'
        $this->assertTrue($gate->allows('ManageUsers'));
    }

    public function testAllowsWithUnitEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(GateTestUnitEnum::ManageUsers, fn ($user) => true);

        $this->assertTrue($gate->allows(GateTestUnitEnum::ManageUsers));
    }

    public function testDeniesWithUnitEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(GateTestUnitEnum::ManageUsers, fn ($user) => false);

        $this->assertTrue($gate->denies(GateTestUnitEnum::ManageUsers));
    }

    public function testCheckWithArrayContainingUnitEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('allow_1', fn ($user) => true);
        $gate->define(GateTestUnitEnum::ManageUsers, fn ($user) => true);

        $this->assertTrue($gate->check(['allow_1', GateTestUnitEnum::ManageUsers]));
    }

    public function testAnyWithUnitEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('deny', fn ($user) => false);
        $gate->define(GateTestUnitEnum::ManageUsers, fn ($user) => true);

        $this->assertTrue($gate->any(['deny', GateTestUnitEnum::ManageUsers]));
    }

    public function testNoneWithUnitEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->define('deny_1', fn ($user) => false);
        $gate->define(GateTestUnitEnum::ManageUsers, fn ($user) => false);

        $this->assertTrue($gate->none(['deny_1', GateTestUnitEnum::ManageUsers]));
    }

    public function testHasWithBackedEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(AbilitiesEnum::ViewDashboard, fn ($user) => true);

        $this->assertTrue($gate->has(AbilitiesEnum::ViewDashboard));
        $this->assertFalse($gate->has(AbilitiesEnum::Update));
    }

    public function testHasWithUnitEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(GateTestUnitEnum::ManageUsers, fn ($user) => true);

        $this->assertTrue($gate->has(GateTestUnitEnum::ManageUsers));
        $this->assertFalse($gate->has(GateTestUnitEnum::ViewReports));
    }

    public function testHasWithArrayContainingEnums(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(AbilitiesEnum::ViewDashboard, fn ($user) => true);
        $gate->define(GateTestUnitEnum::ManageUsers, fn ($user) => true);

        $this->assertTrue($gate->has([AbilitiesEnum::ViewDashboard, GateTestUnitEnum::ManageUsers]));
        $this->assertFalse($gate->has([AbilitiesEnum::ViewDashboard, AbilitiesEnum::Update]));
    }

    public function testAuthorizeWithBackedEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(AbilitiesEnum::ViewDashboard, fn ($user) => true);

        $response = $gate->authorize(AbilitiesEnum::ViewDashboard);

        $this->assertTrue($response->allowed());
    }

    public function testAuthorizeWithUnitEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(GateTestUnitEnum::ManageUsers, fn ($user) => true);

        $response = $gate->authorize(GateTestUnitEnum::ManageUsers);

        $this->assertTrue($response->allowed());
    }

    public function testInspectWithBackedEnum(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(AbilitiesEnum::ViewDashboard, fn ($user) => true);

        $response = $gate->inspect(AbilitiesEnum::ViewDashboard);

        $this->assertTrue($response->allowed());
    }

    public function testInspectWithUnitEnumDenied(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(GateTestUnitEnum::ManageUsers, fn ($user) => false);

        $response = $gate->inspect(GateTestUnitEnum::ManageUsers);

        $this->assertFalse($response->allowed());
    }

    public function testBackedEnumAndStringInteroperability(): void
    {
        $gate = $this->getBasicGate();

        // Define with enum, check with string
        $gate->define(AbilitiesEnum::ViewDashboard, fn ($user) => true);
        $this->assertTrue($gate->allows('view-dashboard'));

        // Define with string, check with enum
        $gate->define('update', fn ($user) => true);
        $this->assertTrue($gate->allows(AbilitiesEnum::Update));
    }

    public function testUnitEnumAndStringInteroperability(): void
    {
        $gate = $this->getBasicGate();

        // Define with enum, check with string (uses enum name)
        $gate->define(GateTestUnitEnum::ManageUsers, fn ($user) => true);
        $this->assertTrue($gate->allows('ManageUsers'));

        // Define with string, check with enum
        $gate->define('ViewReports', fn ($user) => true);
        $this->assertTrue($gate->allows(GateTestUnitEnum::ViewReports));
    }

    public function testDefineWithIntBackedEnumNormalizesToStringKey(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(GateTestIntBackedEnum::CreatePost, fn ($user) => true);

        // Int-backed enum value is cast to string '1' internally
        $this->assertTrue($gate->has('1'));
        $this->assertTrue($gate->allows('1'));
    }

    public function testAllowsWithIntBackedEnumWorksEndToEnd(): void
    {
        $gate = $this->getBasicGate();

        $gate->define(GateTestIntBackedEnum::CreatePost, fn ($user) => true);

        // Int-backed enums are normalized to string throughout the flow
        $this->assertTrue($gate->allows(GateTestIntBackedEnum::CreatePost));
        $this->assertTrue($gate->has(GateTestIntBackedEnum::CreatePost));
        $this->assertTrue($gate->inspect(GateTestIntBackedEnum::CreatePost)->allowed());
        $gate->authorize(GateTestIntBackedEnum::CreatePost);
    }

    /**
     * @param array $abilitiesToSet
     * @param array|string $abilitiesToCheck
     * @param bool $expectedHasValue
     */
    #[DataProvider('hasAbilitiesTestDataProvider')]
    public function testHasAbilities($abilitiesToSet, $abilitiesToCheck, $expectedHasValue): void
    {
        $gate = $this->getBasicGate();

        $gate->resource('test', AccessGateTestResource::class, $abilitiesToSet);

        $this->assertEquals($expectedHasValue, $gate->has($abilitiesToCheck));
    }

    public static function hasAbilitiesTestDataProvider()
    {
        $abilities = ['foo' => 'foo', 'bar' => 'bar'];
        $noAbilities = [];

        return [
            [$abilities, ['test.foo', 'test.bar'], true],
            [$abilities, ['test.bar', 'test.foo'], true],
            [$abilities, ['test.bar', 'test.foo', 'test.baz'], false],
            [$abilities, ['test.bar'], true],
            [$abilities, ['baz'], false],
            [$abilities, [''], false],
            [$abilities, [], true],
            [$abilities, 'test.bar', true],
            [$abilities, 'test.foo', true],
            [$abilities, '', false],
            [$noAbilities, '', false],
            [$noAbilities, [], true],
        ];
    }

    public function testClassesCanBeDefinedAsCallbacksUsingAtNotationForGuests(): void
    {
        $gate = new Gate(new Container, function () {
        });

        $gate->define('foo', AccessGateTestClassForGuest::class . '@foo');
        $gate->define('obj_foo', [new AccessGateTestClassForGuest, 'foo']);
        $gate->define('static_foo', [AccessGateTestClassForGuest::class, 'staticFoo']);
        $gate->define('static_callable_foo', AccessGateTestClassForGuest::staticFoo(...));
        $gate->define('static_@foo', AccessGateTestClassForGuest::class . '@staticFoo');
        $gate->define('bar', AccessGateTestClassForGuest::class . '@bar');
        $gate->define('invokable', AccessGateTestGuestInvokableClass::class);
        $gate->define('nullable_invokable', AccessGateTestGuestNullableInvokable::class);
        $gate->define('absent_invokable', 'someAbsentClass');

        AccessGateTestClassForGuest::$calledMethod = '';

        $this->assertTrue($gate->check('foo'));
        $this->assertSame('foo was called', AccessGateTestClassForGuest::$calledMethod);

        $this->assertTrue($gate->check('static_foo'));
        $this->assertSame('static foo was invoked', AccessGateTestClassForGuest::$calledMethod);

        AccessGateTestClassForGuest::$calledMethod = '';

        $this->assertTrue($gate->check('static_callable_foo'));
        $this->assertSame('static foo was invoked', AccessGateTestClassForGuest::$calledMethod);

        $this->assertTrue($gate->check('bar'));
        $this->assertSame('bar got invoked', AccessGateTestClassForGuest::$calledMethod);

        $this->assertTrue($gate->check('static_@foo'));
        $this->assertSame('static foo was invoked', AccessGateTestClassForGuest::$calledMethod);

        $this->assertTrue($gate->check('invokable'));
        $this->assertSame('__invoke was called', AccessGateTestGuestInvokableClass::$calledMethod);

        $this->assertTrue($gate->check('nullable_invokable'));
        $this->assertSame('Nullable __invoke was called', AccessGateTestGuestNullableInvokable::$calledMethod);

        $this->assertFalse($gate->check('absent_invokable'));
    }

    public function testPolicyCanBeResolvedFromUsePolicyAttribute(): void
    {
        $gate = $this->getBasicGate();

        $this->assertInstanceOf(
            DummyWithUsePolicyPolicy::class,
            $gate->getPolicyFor(DummyWithUsePolicy::class)
        );
    }

    public function testPolicyFromUsePolicyAttributeWorksWithObjectInstance(): void
    {
        $gate = $this->getBasicGate();

        $this->assertInstanceOf(
            DummyWithUsePolicyPolicy::class,
            $gate->getPolicyFor(new DummyWithUsePolicy)
        );
    }

    public function testExplicitPolicyTakesPrecedenceOverUsePolicyAttribute(): void
    {
        $gate = $this->getBasicGate();

        // Register an explicit policy that should take precedence
        $gate->policy(DummyWithUsePolicy::class, AccessGateTestPolicy::class);

        $this->assertInstanceOf(
            AccessGateTestPolicy::class,
            $gate->getPolicyFor(DummyWithUsePolicy::class)
        );
    }

    public function testUsePolicyAttributeTakesPrecedenceOverSubclassFallback(): void
    {
        $gate = $this->getBasicGate();

        // Register a policy for the parent class
        $gate->policy(DummyWithUsePolicy::class, AccessGateTestPolicy::class);

        // SubDummyWithUsePolicy extends DummyWithUsePolicy but has its own #[UsePolicy] attribute
        // The attribute should take precedence over the subclass fallback
        $this->assertInstanceOf(
            DummyWithUsePolicyPolicy::class,
            $gate->getPolicyFor(SubDummyWithUsePolicy::class)
        );
    }

    public function testGetPolicyForReturnsNullForClassWithoutUsePolicyAttribute(): void
    {
        $gate = $this->getBasicGate();

        $this->assertNull($gate->getPolicyFor(DummyWithoutUsePolicy::class));
    }

    public function testCanSetDenialResponseInConstructor(): void
    {
        $gate = new Gate(container: new Container, userResolver: function () {
        });

        $gate->defaultDenialResponse(Response::denyWithStatus(999, 'my_message', 'abc'));

        $gate->define('foo', function () {
            return false;
        });

        $response = $gate->inspect('foo', new AccessGateTestDummy);

        $this->assertTrue($response->denied());
        $this->assertFalse($response->allowed());
        $this->assertSame('my_message', $response->message());
        $this->assertSame('abc', $response->code());
        $this->assertSame(999, $response->status());
    }

    public function testCanSetDenialResponse(): void
    {
        $gate = new Gate(container: new Container, userResolver: function () {
        });

        $gate->define('foo', function () {
            return false;
        });
        $gate->defaultDenialResponse(Response::denyWithStatus(404, 'not_found', 'xyz'));

        $response = $gate->inspect('foo', new AccessGateTestDummy);
        $this->assertTrue($response->denied());
        $this->assertFalse($response->allowed());
        $this->assertSame('not_found', $response->message());
        $this->assertSame('xyz', $response->code());
        $this->assertSame(404, $response->status());
    }

    public function testGateEvaluationSkipsDispatchWhenThereAreNoListeners(): void
    {
        $container = new Container;
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(GateEvaluated::class)->returns(false);
        $events->expects('dispatch')->never();
        $container->instance(Dispatcher::class, $events);

        $gate = new Gate($container, fn () => new stdClass);
        $gate->define('allowed', fn () => true);

        $this->assertTrue($gate->check('allowed'));
    }

    public function testGateEvaluationDispatchesWhenThereIsAListener(): void
    {
        $container = new Container;
        $events = Double::for(Dispatcher::class)->strict();
        $events->expects('hasListeners')->with(GateEvaluated::class)->returns(true);
        $events->expects('dispatch')
            ->with(Argument::satisfies(fn (GateEvaluated $event): bool => $event->ability === 'allowed'));
        $container->instance(Dispatcher::class, $events);

        $gate = new Gate($container, fn () => new stdClass);
        $gate->define('allowed', fn () => true);

        $this->assertTrue($gate->check('allowed'));
    }

    public function testGateEvaluationDispatchesToAnEventFakeWithoutRealListeners(): void
    {
        $container = new Container;
        $events = new EventFake(new EventDispatcher($container));
        $container->instance(Dispatcher::class, $events);

        $gate = new Gate($container, fn () => new stdClass);
        $gate->define('allowed', fn () => true);

        $this->assertTrue($gate->check('allowed'));
        $events->assertDispatched(GateEvaluated::class);
    }

    #[DataProvider('authCallbackChecksProvider')]
    public function testASubclassedGateGivesTheSameResultAsTheBaseGate(Closure $define, ?stdClass $user, string $ability, mixed $arguments, mixed $expected): void
    {
        $results = [];

        foreach ([Gate::class, AccessGateTestInspectableGate::class] as $class) {
            $gate = new $class(new Container, fn () => $user);
            $define($gate);

            $result = $gate->raw($ability, $arguments);

            $results[] = $result instanceof Response ? $result->toArray() : $result;
        }

        $this->assertSame([$expected, $expected], $results);
    }

    public static function authCallbackChecksProvider(): array
    {
        $user = (object) ['id' => 1, 'isAdmin' => false];
        $policy = fn (string $policy): Closure => fn (Gate $gate) => $gate->policy(AccessGateTestDummy::class, $policy);

        return [
            'a policy method' => [$policy(AccessGateTestPolicy::class), $user, 'update', new AccessGateTestDummy, true],
            'a policy method for a dashed ability' => [$policy(AccessGateTestPolicy::class), $user, 'update-dash', new AccessGateTestDummy, true],
            'a policy before method' => [$policy(AccessGateTestPolicyWithBefore::class), $user, 'update', new AccessGateTestDummy, ['allowed' => true, 'message' => null, 'code' => null]],
            'a policy response for a class name' => [
                $policy(AccessGateTestPolicy::class),
                $user,
                'create',
                AccessGateTestDummy::class,
                ['allowed' => false, 'message' => 'You are not an admin.', 'code' => null],
            ],
            'an ability the policy has no method for' => [
                fn (Gate $gate) => $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicy::class)->define('view', fn ($user, $dummy) => true),
                $user,
                'view',
                new AccessGateTestDummy,
                true,
            ],
            'no policy method and no ability' => [$policy(AccessGateTestPolicy::class), $user, 'view', new AccessGateTestDummy, null],
            'a guest and a policy method that accepts guests' => [$policy(AccessGateTestPolicyThatAllowsGuests::class), null, 'edit', new AccessGateTestDummy, true],
            'a guest and a policy method that does not' => [$policy(AccessGateTestPolicyThatAllowsGuests::class), null, 'update', new AccessGateTestDummy, null],
            'a closure given plain data' => [fn (Gate $gate) => $gate->define('foo', fn ($user, int $value) => $value === 5), $user, 'foo', 5, true],
            'a class callback' => [fn (Gate $gate) => $gate->define('foo', AccessGateTestClass::class . '@foo'), $user, 'foo', [], true],
            'a guest and a class callback that accepts guests' => [fn (Gate $gate) => $gate->define('foo', AccessGateTestClassForGuest::class . '@foo'), null, 'foo', [], true],
            'a guest and a closure that does not accept guests' => [fn (Gate $gate) => $gate->define('foo', fn ($user) => true), null, 'foo', [], null],
            'an undefined ability' => [fn (Gate $gate) => $gate, $user, 'foo', [], null],
        ];
    }

    public function testASubclassedGateCallsItsOwnPolicyCallback(): void
    {
        $gate = new AccessGateTestGateWithOwnPolicyCallback(new Container, fn () => (object) ['id' => 1, 'isAdmin' => true]);
        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicy::class);

        $this->assertTrue($gate->check('update', new AccessGateTestDummy));
    }

    public function testPolicyCacheReturnsSameResultOnSecondCall(): void
    {
        $gate = $this->getBasicGate();

        $guesses = 0;
        $gate->guessPolicyNamesUsing(function () use (&$guesses) {
            ++$guesses;

            return [AccessGateTestPolicy::class];
        });

        // Resolve through gates created by forUser() first, so the result must reach the shared cache.
        $first = $gate->forUser((object) ['id' => 2])->getPolicyFor(new AccessGateTestDummy);
        $second = $gate->forUser((object) ['id' => 3])->getPolicyFor(new AccessGateTestDummy);
        $third = $gate->getPolicyFor(new AccessGateTestDummy);

        $this->assertInstanceOf(AccessGateTestPolicy::class, $first);
        $this->assertInstanceOf(AccessGateTestPolicy::class, $second);
        $this->assertInstanceOf(AccessGateTestPolicy::class, $third);
        $this->assertSame(1, $guesses);
    }

    public function testPolicyCacheDoesNotInterfereWithExplicitPolicies(): void
    {
        $gate = $this->getBasicGate();

        // Trigger cache for AccessGateTestDummy via attribute/guess (will cache as false)
        $this->assertNull($gate->getPolicyFor(new AccessGateTestDummy));

        // Now register an explicit policy — should take precedence over the cache
        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicy::class);

        $result = $gate->getPolicyFor(new AccessGateTestDummy);
        $this->assertInstanceOf(AccessGateTestPolicy::class, $result);
    }

    public function testPolicyCacheIsClearedWhenGuessCallbackChanges(): void
    {
        $gate = $this->getBasicGate();

        $counter = 0;
        $guesser = function () use (&$counter) {
            ++$counter;
            return [];
        };
        $gate->guessPolicyNamesUsing($guesser);

        $gate->getPolicyFor(AccessGateTestDummy::class);
        $gate->getPolicyFor(AccessGateTestDummy::class);
        $this->assertSame(1, $counter);

        // After the guesser changes, the same class should be guessed again
        $gate->guessPolicyNamesUsing($guesser);

        $gate->getPolicyFor(AccessGateTestDummy::class);
        $this->assertSame(2, $counter);
    }

    public function testPolicyCacheIsClearedWhenAPolicyIsRegistered(): void
    {
        $gate = $this->getBasicGate();
        $userGate = $gate->forUser((object) ['id' => 2]);

        $this->assertInstanceOf(DummyWithUsePolicyPolicy::class, $gate->getPolicyFor(ChildOfDummyWithUsePolicy::class));

        $gate->policy(DummyWithUsePolicy::class, AccessGateTestPolicy::class);

        // The registered parent policy precedes the inherited attribute, while the
        // earlier gate keeps its previous policies and cached resolution.
        $this->assertInstanceOf(AccessGateTestPolicy::class, $gate->getPolicyFor(ChildOfDummyWithUsePolicy::class));
        $this->assertInstanceOf(DummyWithUsePolicyPolicy::class, $userGate->getPolicyFor(ChildOfDummyWithUsePolicy::class));
    }

    public function testPolicyCacheIsNotSharedBetweenGatesWithDifferentPolicies(): void
    {
        $registered = $this->getBasicGate();
        $registered->policy(DummyWithUsePolicy::class, AccessGateTestPolicy::class);
        $unregistered = $this->getBasicGate();

        $this->assertInstanceOf(AccessGateTestPolicy::class, $registered->getPolicyFor(ChildOfDummyWithUsePolicy::class));
        $this->assertInstanceOf(DummyWithUsePolicyPolicy::class, $unregistered->getPolicyFor(ChildOfDummyWithUsePolicy::class));
    }

    #[TestWith([AccessGateTestDummy::class])]
    #[TestWith([GateTestUnitEnum::class])]
    public function testPolicyCacheStoresNullForClassWithNoPolicy(string $class): void
    {
        $gate = $this->getBasicGate();

        $counter = 0;
        $gate->guessPolicyNamesUsing(function () use (&$counter) {
            ++$counter;
            return [];
        });

        // First call — resolves and caches "no policy"
        $this->assertNull($gate->getPolicyFor($class));
        $this->assertSame(1, $counter);

        // Second call — returns cached "no policy" without calling guesser
        $this->assertNull($gate->getPolicyFor($class));
        $this->assertSame(1, $counter);
    }

    public function testGuestCacheIsClearedByFlushState(): void
    {
        $gate = new Gate(new Container, function () {
        });

        // Trigger guest cache by checking a policy method with null user
        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyThatAllowsGuests::class);
        $gate->check('edit', new AccessGateTestDummy);

        // Flush should clear the guest cache without errors
        Gate::flushState();

        // Re-run the same check — should work identically after flush
        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicyThatAllowsGuests::class);
        $this->assertTrue($gate->check('edit', new AccessGateTestDummy));
    }

    public function testFlushStateRestoresLazyGuestCallbackCacheSentinel(): void
    {
        $gate = new AccessGateTestInspectableGate(new Container, fn () => null);
        $gate->define('guest', new AccessGateTestGuestCallback);
        $gate->check('guest');

        $this->assertSame(1, AccessGateTestInspectableGate::guestCallbackCacheCount());

        Gate::flushState();

        $this->assertNull(AccessGateTestInspectableGate::guestCallbackCacheCount());
    }

    public function testFlushStateClearsAllCaches(): void
    {
        $gate = $this->getBasicGate();
        $gate->policy(AccessGateTestDummy::class, AccessGateTestPolicy::class);

        // Populate ability method cache
        $gate->check('update-dash', new AccessGateTestDummy);

        // Flush all — should not throw
        Gate::flushState();

        // Verify everything still works after flush
        $result = $gate->getPolicyFor(new AccessGateTestDummy);
        $this->assertInstanceOf(AccessGateTestPolicy::class, $result);
    }
}

class AccessGateTestInspectableGate extends Gate
{
    /**
     * Return the number of cached guest callback results.
     */
    public static function guestCallbackCacheCount(): ?int
    {
        return static::$guestCallbackCache === null
            ? null
            : count(static::$guestCallbackCache);
    }
}

class AccessGateTestGateWithOwnPolicyCallback extends Gate
{
    /**
     * Allow every policy check, whatever the policy says.
     */
    protected function resolvePolicyCallback(mixed $user, string $ability, array $arguments, mixed $policy): bool|callable
    {
        return fn (): bool => true;
    }
}

class AccessGateTestGuestCallback
{
    /**
     * Allow guest access.
     */
    public function __invoke(?stdClass $user): Response
    {
        return Response::allow();
    }
}

class AccessGateTestStaticGuestCallback
{
    /**
     * Allow guest access.
     */
    public static function allow(?stdClass $user): bool
    {
        return true;
    }
}

class AccessGateTestClassForGuest
{
    public static $calledMethod;

    public function foo($user = null)
    {
        static::$calledMethod = 'foo was called';

        return true;
    }

    public static function staticFoo($user = null)
    {
        static::$calledMethod = 'static foo was invoked';

        return true;
    }

    public function bar(?stdClass $user)
    {
        static::$calledMethod = 'bar got invoked';

        return true;
    }
}

class AccessGateTestStaticClass
{
    public static function foo($user)
    {
        return $user->id === 1;
    }
}

class AccessGateTestClass
{
    public function foo($user)
    {
        return $user->id === 1;
    }
}

class AccessGateTestInvokableClass
{
    public function __invoke($user)
    {
        return $user->id === 1;
    }
}

class AccessGateTestGuestInvokableClass
{
    public static $calledMethod;

    public function __invoke($user = null)
    {
        static::$calledMethod = '__invoke was called';

        return true;
    }
}

class AccessGateTestGuestNullableInvokable
{
    public static $calledMethod;

    public function __invoke(?stdClass $user)
    {
        static::$calledMethod = 'Nullable __invoke was called';

        return true;
    }
}

interface AccessGateTestDummyInterface
{
}

class AccessGateTestDummy implements AccessGateTestDummyInterface
{
}

class AccessGateTestSubDummy extends AccessGateTestDummy
{
}

class AccessGateTestPolicy
{
    use HandlesAuthorization;

    public function createAny($user, $additional)
    {
        return $additional;
    }

    public function create($user)
    {
        return $user->isAdmin ? $this->allow() : $this->deny('You are not an admin.');
    }

    public function updateAny($user, AccessGateTestDummy $dummy)
    {
        return ! $user->isAdmin;
    }

    public function update($user, AccessGateTestDummy $dummy)
    {
        return ! $user->isAdmin;
    }

    public function updateDash($user, AccessGateTestDummy $dummy)
    {
        return $user instanceof stdClass;
    }
}

class AccessGateTestPolicyWithBefore
{
    public function before($user, $ability): Response
    {
        return Response::allow();
    }

    public function update($user, AccessGateTestDummy $dummy)
    {
        return false;
    }
}

class AccessGateTestResource
{
    public function view($user)
    {
        return true;
    }

    public function create($user)
    {
        return true;
    }

    public function update($user, AccessGateTestDummy $dummy)
    {
        return true;
    }

    public function delete($user, AccessGateTestDummy $dummy)
    {
        return true;
    }
}

class AccessGateTestCustomResource
{
    public function foo($user)
    {
        return true;
    }

    public function bar($user)
    {
        return true;
    }
}

class AccessGateTestPolicyWithMixedPermissions
{
    public function edit($user, AccessGateTestDummy $dummy)
    {
        return false;
    }

    public function update($user, AccessGateTestDummy $dummy)
    {
        return true;
    }
}

class AccessGateTestPolicyWithNoPermissions
{
    public function edit($user, AccessGateTestDummy $dummy)
    {
        return false;
    }

    public function update($user, AccessGateTestDummy $dummy)
    {
        return false;
    }
}

class AccessGateTestPolicyWithAllPermissions
{
    public function edit($user, AccessGateTestDummy $dummy)
    {
        return true;
    }

    public function update($user, AccessGateTestDummy $dummy)
    {
        return true;
    }
}

class AccessGateTestPolicyThatAllowsGuests
{
    public function before(?stdClass $user)
    {
        $_SERVER['__laravel.testBefore'] = true;
    }

    public function edit(?stdClass $user, AccessGateTestDummy $dummy)
    {
        return true;
    }

    public function update($user, AccessGateTestDummy $dummy)
    {
        return true;
    }
}

class AccessGateTestPolicyWithNonGuestBefore
{
    public function before(stdClass $user)
    {
        $_SERVER['__laravel.testBefore'] = true;
    }

    public function edit(?stdClass $user, AccessGateTestDummy $dummy)
    {
        return true;
    }

    public function update($user, AccessGateTestDummy $dummy)
    {
        return true;
    }
}

class AccessGateTestBeforeCallback
{
    public function allowEverything($user = null): Response
    {
        return Response::allow();
    }

    public static function allowEverythingStatically($user = null): Response
    {
        return Response::allow();
    }
}

class AccessGateTestPolicyWithCode
{
    use HandlesAuthorization;

    public function view($user)
    {
        if (! $user->isAdmin) {
            return $this->deny('Not allowed to view as it is not published.', 'unpublished');
        }

        return true;
    }
}

class AccessGateTestPolicyWithDeniedResponseObject
{
    public function create()
    {
        return Response::deny('Not allowed.', 'some_code');
    }
}

class AccessGateTestPolicyThrowingAuthorizationException
{
    public function create()
    {
        throw new AuthorizationException('Not allowed.', 'some_code');
    }
}

enum GateTestUnitEnum
{
    case ManageUsers;
    case ViewReports;
}

enum GateTestIntBackedEnum: int
{
    case CreatePost = 1;
    case DeletePost = 2;
}
