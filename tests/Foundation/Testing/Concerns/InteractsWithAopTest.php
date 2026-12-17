<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing\Concerns;

use ArgumentCountError;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Hypervel\Di\Aop\AbstractAspect;
use Hypervel\Di\Aop\AspectCollector;
use Hypervel\Di\Aop\ProceedingJoinPoint;
use Hypervel\Di\Aop\ProxyMarker;
use Hypervel\Foundation\Testing\Concerns\InteractsWithAop;
use Hypervel\Testbench\TestCase;
use LogicException;

use function array_merge;
use function strtoupper;

class InteractsWithAopTest extends TestCase
{
    use InteractsWithAop;

    /**
     * Allow focused aspect registration after the test application has booted.
     */
    protected function setUp(): void
    {
        parent::setUp();

        AspectCollector::unseal();
    }

    public function testCallWithAspectsRunsMatchingAspect(): void
    {
        AspectCollector::setAround(UppercaseGreetingAspect::class, [InteractsWithAopTarget::class . '::greet']);

        $result = $this->callWithAspects(new InteractsWithAopTarget, 'greet', ['name' => 'hypervel']);

        $this->assertSame('HELLO HYPERVEL', $result);
    }

    public function testCallWithAspectsReturnsOriginalResultWhenNoAspectMatches(): void
    {
        $result = $this->callWithAspects(new InteractsWithAopTarget, 'greet', ['name' => 'hypervel']);

        $this->assertSame('hello hypervel', $result);
    }

    public function testCallWithAspectsRespectsAspectPriority(): void
    {
        AspectCollector::setAround(OuterSequenceAspect::class, [InteractsWithAopTarget::class . '::sequence'], 20);
        AspectCollector::setAround(InnerSequenceAspect::class, [InteractsWithAopTarget::class . '::sequence'], 10);

        $result = $this->callWithAspects(new InteractsWithAopTarget, 'sequence');

        $this->assertSame('outer(inner(core))', $result);
    }

    public function testCallWithAspectsPassesBoundInstanceToAspect(): void
    {
        AspectCollector::setAround(UsesInstanceNameAspect::class, [InteractsWithAopTarget::class . '::instanceName']);

        $result = $this->callWithAspects(new InteractsWithAopTarget(name: 'Hypervel'), 'instanceName');

        $this->assertSame('Hypervel', $result);
    }

    public function testCallWithAspectsDistinguishesExplicitNullFromAMissingRequiredArgument(): void
    {
        $target = new InteractsWithAopTarget;
        $this->assertNull($this->callWithAspects($target, 'nullable', ['value' => null]));

        $this->expectException(ArgumentCountError::class);
        $this->callWithAspects($target, 'nullable');
    }

    public function testCallWithAspectsRejectsMissingArgumentsBeforeAnAspectCanShortCircuit(): void
    {
        AspectCollector::setAround(CaptureArgumentsAspect::class, [InteractsWithAopTarget::class . '::greet']);

        $this->expectException(ArgumentCountError::class);
        $this->callWithAspects(new InteractsWithAopTarget, 'greet');
    }

    public function testCallWithAspectsFillsOmittedOptionalParametersFromDefaults(): void
    {
        AspectCollector::setAround(CaptureArgumentsAspect::class, [InteractsWithAopTarget::class . '::withDefaults']);

        $result = $this->callWithAspects(new InteractsWithAopTarget, 'withDefaults');

        $this->assertSame([1, 'default'], $result);
    }

    public function testCallWithAspectsExposesNoInstanceForStaticMethods(): void
    {
        AspectCollector::setAround(UsesInstanceNameAspect::class, [InteractsWithAopTarget::class . '::staticName']);

        $this->assertSame('static', $this->callWithAspects(new InteractsWithAopTarget, 'staticName'));
    }

    public function testCallWithAspectsHandlesVariadicParameters(): void
    {
        AspectCollector::setAround(CaptureArgumentsAspect::class, [InteractsWithAopTarget::class . '::withVariadic']);

        $result = $this->callWithAspects(new InteractsWithAopTarget, 'withVariadic', [
            'id' => 2,
            'values' => ['alpha', 'beta'],
        ]);

        $this->assertSame([2, 'alpha', 'beta'], $result);
    }

    public function testCallWithAspectsAcceptsAReplacementWithoutVariadics(): void
    {
        AspectCollector::setAround(OmitVariadicsAspect::class, [InteractsWithAopTarget::class . '::withVariadic']);

        $result = $this->callWithAspects(new InteractsWithAopTarget, 'withVariadic', ['values' => ['discarded']]);

        $this->assertSame([2], $result);
    }

    public function testCallWithAspectsKeepsByReferenceWritesVisibleOnTheJoinPoint(): void
    {
        AspectCollector::setAround(ArgumentsAfterProcessAspect::class, [InteractsWithAopTarget::class . '::collect']);

        $result = $this->callWithAspects(new InteractsWithAopTarget, 'collect', [
            'value' => 1,
            'output' => [],
            'rest' => [10, 20],
        ]);

        $this->assertSame(['value' => 1, 'output' => [1], 'rest' => [11, 21]], $result);
    }

    public function testCallWithAspectsWritesBackToAReplacedArgumentMap(): void
    {
        AspectCollector::setAround(ReplaceAndCollectAspect::class, [InteractsWithAopTarget::class . '::collect']);

        $result = $this->callWithAspects(new InteractsWithAopTarget, 'collect', ['value' => 1, 'output' => []]);

        $this->assertSame(['value' => 2, 'output' => [2], 'rest' => ['named' => 11]], $result);
    }

    public function testCallWithAspectsSupportsExactMethodRules(): void
    {
        AspectCollector::setAround(AppendSuffixAspect::class, [InteractsWithAopTarget::class . '::intercepted']);

        $target = new InteractsWithAopTarget;

        $this->assertSame('intercepted [aspect]', $this->callWithAspects($target, 'intercepted'));
        $this->assertSame('untouched', $this->callWithAspects($target, 'untouched'));
    }

    public function testCallWithAspectsSupportsNonPublicMethods(): void
    {
        AspectCollector::setAround(AppendSuffixAspect::class, [InteractsWithAopTarget::class . '::hiddenValue']);

        $result = $this->callWithAspects(new InteractsWithAopTarget, 'hiddenValue');

        $this->assertSame('secret [aspect]', $result);
    }

    public function testCallWithAspectsThrowsForAlreadyProxiedInstances(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('already proxied by AOP');

        $this->callWithAspects(new InteractsWithAopProxiedTarget, 'get');
    }

    public function testIsAopProxiedDetectsGeneratedProxyMarkerUsage(): void
    {
        $this->assertFalse($this->isAopProxied(new InteractsWithAopTarget));
        $this->assertTrue($this->isAopProxied(new InteractsWithAopProxiedTarget));
        $this->assertTrue($this->isAopProxied(new InteractsWithAopInheritedProxyTarget));
    }

    public function testCallWithAspectsPreservesPromiseReturnValues(): void
    {
        AspectCollector::setAround(PassThroughAspect::class, [InteractsWithAopTarget::class . '::promiseResult']);

        $promise = $this->callWithAspects(new InteractsWithAopTarget, 'promiseResult');

        $this->assertInstanceOf(PromiseInterface::class, $promise);
        $this->assertSame('done', $promise->wait());
    }
}

class InteractsWithAopProxiedTarget
{
    use ProxyMarker;

    public function get(): string
    {
        return 'value';
    }
}

class InteractsWithAopInheritedProxyTarget extends InteractsWithAopProxiedTarget
{
}

class InteractsWithAopTarget
{
    public function __construct(public string $name = 'Hypervel')
    {
    }

    public function greet(string $name): string
    {
        return "hello {$name}";
    }

    public function sequence(): string
    {
        return 'core';
    }

    public function instanceName(): string
    {
        return 'unknown';
    }

    /**
     * Return a value without an intercepted object instance.
     */
    public static function staticName(): string
    {
        return 'static';
    }

    public function nullable(?int $value): ?int
    {
        return $value;
    }

    public function withDefaults(int $count = 1, string $label = 'default'): array
    {
        return [$count, $label];
    }

    public function withVariadic(int $id = 1, string ...$values): array
    {
        return array_merge([$id], $values);
    }

    public function collect(int $value, array &$output, int &...$rest): void
    {
        $output[] = $value;

        foreach ($rest as &$item) {
            ++$item;
        }
    }

    public function intercepted(): string
    {
        return 'intercepted';
    }

    public function untouched(): string
    {
        return 'untouched';
    }

    public function promiseResult(): PromiseInterface
    {
        return Create::promiseFor('done');
    }

    private function hiddenValue(): string
    {
        return 'secret';
    }
}

class UppercaseGreetingAspect extends AbstractAspect
{
    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        return strtoupper($proceedingJoinPoint->process());
    }
}

class OuterSequenceAspect extends AbstractAspect
{
    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        return 'outer(' . $proceedingJoinPoint->process() . ')';
    }
}

class InnerSequenceAspect extends AbstractAspect
{
    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        return 'inner(' . $proceedingJoinPoint->process() . ')';
    }
}

class UsesInstanceNameAspect extends AbstractAspect
{
    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        return $proceedingJoinPoint->getInstance()?->name ?? $proceedingJoinPoint->process();
    }
}

class CaptureArgumentsAspect extends AbstractAspect
{
    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        return $proceedingJoinPoint->getArguments();
    }
}

class OmitVariadicsAspect extends AbstractAspect
{
    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        $proceedingJoinPoint->arguments['keys'] = ['id' => 2];

        return $proceedingJoinPoint->process();
    }
}

class ArgumentsAfterProcessAspect extends AbstractAspect
{
    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        $proceedingJoinPoint->process();

        return $proceedingJoinPoint->arguments['keys'];
    }
}

class ReplaceAndCollectAspect extends ArgumentsAfterProcessAspect
{
    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        $proceedingJoinPoint->arguments['keys'] = ['value' => 2, 'output' => [], 'rest' => ['named' => 10]];

        return parent::process($proceedingJoinPoint);
    }
}

class AppendSuffixAspect extends AbstractAspect
{
    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        return $proceedingJoinPoint->process() . ' [aspect]';
    }
}

class PassThroughAspect extends AbstractAspect
{
    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        return $proceedingJoinPoint->process();
    }
}
