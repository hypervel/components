<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use Closure;
use Egulias\EmailValidator\Validation\DNSGetRecordWrapper as BaseDnsGetRecordWrapper;
use Egulias\EmailValidator\Validation\DNSRecords;
use ErrorException;
use Hypervel\Coroutine\Coroutine;
use RuntimeException;

// @TODO: Remove when Egulias #378 ships and the minimum version handles hooked lookup failures without a shared error handler.
class DnsGetRecordWrapper extends BaseDnsGetRecordWrapper
{
    /**
     * Create an email DNS adapter for the validator's resolver.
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
        } catch (ErrorException|RuntimeException $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            $records = false;
        }

        return $records === false ? new DNSRecords([], true) : new DNSRecords($records);
    }
}
