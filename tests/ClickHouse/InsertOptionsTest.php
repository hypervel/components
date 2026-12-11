<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;

use function get_object_vars;

class InsertOptionsTest extends TestCase
{
    public function testDefaultsDoNotInventTokensOrEnablePermissiveInput(): void
    {
        $this->assertSame([
            'deduplicationToken' => null,
            'synchronous' => false,
            'mapsAsPairs' => false,
            'nullAsDefault' => false,
            'skipUnknownFields' => false,
        ], get_object_vars(InsertOptions::make()));
    }

    public function testFluentPoliciesPreserveTheTokenAndEarlierValues(): void
    {
        $deduplicated = InsertOptions::make()->deduplicated('logical-insert');
        $synchronous = $deduplicated->synchronous();
        $pairs = $synchronous->mapsAsPairs();
        $defaults = $pairs->nullAsDefault();
        $options = $defaults->skipUnknownFields();

        $this->assertFalse($deduplicated->synchronous);
        $this->assertFalse($synchronous->mapsAsPairs);
        $this->assertFalse($pairs->nullAsDefault);
        $this->assertFalse($defaults->skipUnknownFields);
        $this->assertSame([
            'deduplicationToken' => 'logical-insert',
            'synchronous' => true,
            'mapsAsPairs' => true,
            'nullAsDefault' => true,
            'skipUnknownFields' => true,
        ], get_object_vars($options));
    }

    public function testPoliciesCanBeDisabledWithoutChangingTheOriginal(): void
    {
        $options = InsertOptions::make()->deduplicated('0')->synchronous()->mapsAsPairs()->nullAsDefault()->skipUnknownFields();
        $restored = $options->synchronous(false)->mapsAsPairs(false)->nullAsDefault(false)->skipUnknownFields(false);

        $this->assertEquals(InsertOptions::make()->deduplicated('0'), $restored);
        $this->assertTrue($options->synchronous);
        $this->assertTrue($options->mapsAsPairs);
        $this->assertTrue($options->nullAsDefault);
        $this->assertTrue($options->skipUnknownFields);
    }

    public function testDeduplicationPreservesExistingPoliciesAndDoesNotMutateTheOriginal(): void
    {
        $original = InsertOptions::make()->synchronous()->mapsAsPairs()->nullAsDefault()->skipUnknownFields();
        $deduplicated = $original->deduplicated('first');
        $replaced = $deduplicated->deduplicated('second');

        $this->assertNull($original->deduplicationToken);
        $this->assertSame('first', $deduplicated->deduplicationToken);
        $this->assertSame([
            'deduplicationToken' => 'second',
            'synchronous' => true,
            'mapsAsPairs' => true,
            'nullAsDefault' => true,
            'skipUnknownFields' => true,
        ], get_object_vars($replaced));
    }

    public function testDeduplicationRejectsAnEmptyToken(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An insert deduplication token must not be empty.');

        InsertOptions::make()->deduplicated('');
    }
}
