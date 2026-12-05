<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Queue\Attributes\MaxExceptions;
use Hypervel\Tenancy\Jobs\ExportTenantData;
use Hypervel\Tenancy\Jobs\ImportTenantData;
use Hypervel\Tenancy\Jobs\PurgeTenantData;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

class DataOperationJobRetryTest extends TestCase
{
    /**
     * Assert data-operation jobs bound exceptional retries independently.
     *
     * @param class-string $job
     */
    #[DataProvider('jobProvider')]
    public function testLimitsExceptionalRetries(string $job): void
    {
        $attributes = (new ReflectionClass($job))
            ->getAttributes(MaxExceptions::class);

        $this->assertCount(1, $attributes);
        $this->assertSame(
            5,
            $attributes[0]->newInstance()->maxExceptions,
        );
    }

    /**
     * Provide every queued data-operation delivery.
     *
     * @return iterable<string, array{class-string}>
     */
    public static function jobProvider(): iterable
    {
        yield 'export' => [ExportTenantData::class];
        yield 'import' => [ImportTenantData::class];
        yield 'purge' => [PurgeTenantData::class];
    }
}
