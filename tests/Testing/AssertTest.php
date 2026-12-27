<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing;

use Hypervel\Testing\Assert;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\ExpectationFailedException;
use stdClass;

class AssertTest extends TestCase
{
    public function testArraySubset(): void
    {
        Assert::assertArraySubset([
            'string' => 'string',
            'object' => new stdClass,
        ], [
            'int' => 1,
            'string' => 'string',
            'object' => new stdClass,
        ]);
    }

    public function testArraySubsetMayFail(): void
    {
        $this->expectException(ExpectationFailedException::class);

        Assert::assertArraySubset([
            'int' => 2,
            'string' => 'string',
            'object' => new stdClass,
        ], [
            'int' => 1,
            'string' => 'string',
            'object' => new stdClass,
        ]);
    }

    public function testArraySubsetWithStrict(): void
    {
        Assert::assertArraySubset([
            'string' => 'string',
            'object' => $object = new stdClass,
        ], [
            'int' => 1,
            'string' => 'string',
            'object' => $object,
        ], true);
    }

    public function testArraySubsetWithStrictMayFail(): void
    {
        $this->expectException(ExpectationFailedException::class);

        Assert::assertArraySubset([
            'string' => 'string',
            'object' => new stdClass,
        ], [
            'int' => 1,
            'string' => 'string',
            'object' => new stdClass,
        ], true);
    }
}
