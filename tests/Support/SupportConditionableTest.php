<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Hypervel\Support\Traits\Conditionable;
use Hypervel\Tests\TestCase;

use function array_push;
use function in_array;

class SupportConditionableTest extends TestCase
{
    public function testWhenConditionCallback(): void
    {
        // With static condition
        $logger = (new ConditionableLogger)
            ->when(2, function ($logger, $condition) {
                $logger->log('when', $condition);
            }, function ($logger, $condition) {
                $logger->log('default', $condition);
            });

        $this->assertSame(['when', 2], $logger->values);

        // With callback condition
        $logger = (new ConditionableLogger)->log('init')
            ->when(function ($logger) {
                return $logger->has('init');
            }, function ($logger, $condition) {
                $logger->log('when', $condition);
            }, function ($logger, $condition) {
                $logger->log('default', $condition);
            });

        $this->assertSame(['init', 'when', true], $logger->values);
    }

    public function testWhenDefaultCallback(): void
    {
        // With static condition
        $logger = (new ConditionableLogger)
            ->when(null, function ($logger, $condition) {
                $logger->log('when', $condition);
            }, function ($logger, $condition) {
                $logger->log('default', $condition);
            });

        $this->assertSame(['default', null], $logger->values);

        // With callback condition
        $logger = (new ConditionableLogger)
            ->when(function ($logger) {
                return $logger->has('missing');
            }, function ($logger, $condition) {
                $logger->log('when', $condition);
            }, function ($logger, $condition) {
                $logger->log('default', $condition);
            });

        $this->assertSame(['default', false], $logger->values);
    }

    public function testUnlessConditionCallback(): void
    {
        // With static condition
        $logger = (new ConditionableLogger)
            ->unless(null, function ($logger, $condition) {
                $logger->log('unless', $condition);
            }, function ($logger, $condition) {
                $logger->log('default', $condition);
            });

        $this->assertSame(['unless', null], $logger->values);

        // With callback condition
        $logger = (new ConditionableLogger)
            ->unless(function ($logger) {
                return $logger->has('missing');
            }, function ($logger, $condition) {
                $logger->log('unless', $condition);
            }, function ($logger, $condition) {
                $logger->log('default', $condition);
            });

        $this->assertSame(['unless', false], $logger->values);
    }

    public function testUnlessDefaultCallback(): void
    {
        // With static condition
        $logger = (new ConditionableLogger)
            ->unless(2, function ($logger, $condition) {
                $logger->log('unless', $condition);
            }, function ($logger, $condition) {
                $logger->log('default', $condition);
            });

        $this->assertSame(['default', 2], $logger->values);

        // With callback condition
        $logger = (new ConditionableLogger)->log('init')
            ->unless(function ($logger) {
                return $logger->has('init');
            }, function ($logger, $condition) {
                $logger->log('unless', $condition);
            }, function ($logger, $condition) {
                $logger->log('default', $condition);
            });

        $this->assertSame(['init', 'default', true], $logger->values);
    }

    public function testWhenProxy(): void
    {
        // With static condition
        $logger = (new ConditionableLogger)
            ->when(true)->log('one')
            ->when(false)->log('two');

        $this->assertSame(['one'], $logger->values);

        // With callback condition
        $logger = (new ConditionableLogger)->log('init')
            ->when(function ($logger) {
                return $logger->has('init');
            })
            ->log('one')
            ->when(function ($logger) {
                return $logger->has('missing');
            })
            ->log('two')
            ->when()->has('init')->log('three')
            ->when()->has('missing')->log('four')
            ->when()->toggle->log('five')
            ->toggle()
            ->when()->toggle->log('six');

        $this->assertSame(['init', 'one', 'three', 'six'], $logger->values);
    }

    public function testWhenProxyUsesNonBooleanTruthiness(): void
    {
        $logger = (new ConditionableLogger)
            ->when(1)->log('direct truthy')
            ->when(0)->log('direct falsy')
            ->when()->truthyProperty->log('property truthy')
            ->when()->falsyProperty->log('property falsy')
            ->when()->truthyMethod()->log('method truthy')
            ->when()->falsyMethod()->log('method falsy');

        $this->assertSame(['direct truthy', 'property truthy', 'method truthy'], $logger->values);
    }

    public function testUnlessProxy(): void
    {
        // With static condition
        $logger = (new ConditionableLogger)
            ->unless(true)->log('one')
            ->unless(false)->log('two');

        $this->assertSame(['two'], $logger->values);

        // With callback condition
        $logger = (new ConditionableLogger)->log('init')
            ->unless(function ($logger) {
                return $logger->has('init');
            })
            ->log('one')
            ->unless(function ($logger) {
                return $logger->has('missing');
            })
            ->log('two')
            ->unless()->has('init')->log('three')
            ->unless()->has('missing')->log('four')
            ->unless()->toggle->log('five')
            ->toggle()
            ->unless()->toggle->log('six');

        $this->assertSame(['init', 'two', 'four', 'five'], $logger->values);
    }

    public function testUnlessProxyUsesNonBooleanTruthiness(): void
    {
        $logger = (new ConditionableLogger)
            ->unless()->truthyProperty->log('truthy')
            ->unless()->falsyProperty->log('falsy');

        $this->assertSame(['falsy'], $logger->values);
    }
}

class ConditionableLogger
{
    use Conditionable;

    public array $values = [];

    public bool $toggle = false;

    public int $truthyProperty = 1;

    public int $falsyProperty = 0;

    public function log(mixed ...$values): static
    {
        array_push($this->values, ...$values);

        return $this;
    }

    public function has(mixed $value): bool
    {
        return in_array($value, $this->values);
    }

    public function truthyMethod(): int
    {
        return 1;
    }

    public function falsyMethod(): int
    {
        return 0;
    }

    public function toggle(): static
    {
        $this->toggle = ! $this->toggle;

        return $this;
    }
}
