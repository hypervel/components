<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use Closure;
use Egulias\EmailValidator\Validation\DNSGetRecordWrapper as BaseDnsGetRecordWrapper;
use Egulias\EmailValidator\Validation\DNSRecords;
use Exception;
use Hypervel\Coroutine\Coroutine;

// @TODO: Remove once the minimum Egulias version also handles exceptions from hooked DNS lookups without a shared error handler.
// See https://github.com/egulias/EmailValidator/pull/378, which only handles a false result.
class DnsGetRecordWrapper extends BaseDnsGetRecordWrapper
{
    /**
     * Create a new DNS record wrapper.
     *
     * @param Closure(string, int): (false|list<array<string, mixed>>) $lookup
     */
    public function __construct(private readonly Closure $lookup)
    {
    }

    /**
     * Resolve the host without intercepting warnings from other coroutines.
     */
    public function getRecords(string $host, int $type): DNSRecords
    {
        try {
            $records = @($this->lookup)($host, $type);
        } catch (Exception $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            $records = false;
        }

        return $records === false ? new DNSRecords([], true) : new DNSRecords($records);
    }
}
