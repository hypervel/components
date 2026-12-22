<?php

declare(strict_types=1);

namespace Hypervel\Tests\Validation;

use Closure;
use ErrorException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Tests\TestCase;
use Hypervel\Translation\ArrayLoader;
use Hypervel\Translation\Translator;
use Hypervel\Validation\DnsGetRecordWrapper;
use Hypervel\Validation\Validator;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Throwable;

use function get_error_handler;

class DnsValidationTest extends TestCase
{
    public function testEmailLookupLeavesSiblingWarningsAlone(): void
    {
        $resume = new Channel;
        $validator = new DnsLookupValidator(new Translator(new ArrayLoader, 'en'), ['email' => 'test@example.com'], ['email' => 'email:dns']);
        $validator->lookup = static function (string $host, int $type) use ($resume): array {
            if ($host === 'example.com' && ($type & DNS_MX)) {
                return $resume->pop(2);
            }

            return [];
        };

        $handler = get_error_handler();
        $lookup = Coroutine::create(static function () use ($validator, &$valid): void {
            $valid = $validator->passes();
        });

        try {
            $this->assertTrue(EngineCoroutine::exists($lookup));
            $this->assertFalse(@file_get_contents(__FILE__ . '/missing'));
            $this->assertSame($handler, get_error_handler());
        } finally {
            $resume->push([['type' => 'MX', 'target' => 'mail.example.com']]);
            $this->assertTrue(Coroutine::joinUninterruptibly([$lookup], 2));
        }

        $this->assertTrue($valid);
        $this->assertSame($handler, get_error_handler());
    }

    public function testEmailLookupDistinguishesFailuresFromAnEmptyAnswer(): void
    {
        $wrapper = new DnsGetRecordWrapper(static fn (): array => []);
        $this->assertFalse($wrapper->getRecords('example.com', DNS_A)->withError());

        foreach ([false, new ErrorException, new RuntimeException] as $failure) {
            $wrapper = new DnsGetRecordWrapper(static fn (): false => $failure === false ? false : throw $failure);
            $result = $wrapper->getRecords('example.com', DNS_A);
            $this->assertTrue($result->withError());
            $this->assertSame([], $result->getRecords());
        }

        $failure = new RuntimeException('Lookup cleanup failed.', previous: new CanceledException);
        $wrapper = new DnsGetRecordWrapper(static fn (): never => throw $failure);
        $this->expectExceptionObject($failure);
        $wrapper->getRecords('example.com', DNS_A);
    }

    #[TestWith(['active_url', 'https://example.com'])]
    #[TestWith(['email:dns', 'test@example.com'])]
    public function testCancellationStopsValidation(string $rule, string $value): void
    {
        $wait = new Channel;
        $validator = new DnsLookupValidator(new Translator(new ArrayLoader, 'en'), ['value' => $value], ['value' => $rule]);
        $validator->lookup = static fn (): never => throw new RuntimeException('Lookup failed.');
        $this->assertFalse($validator->passes());

        $validator->lookup = static fn () => $wait->pop(2);
        $lookup = Coroutine::create(static function () use ($validator, &$failure): void {
            try {
                $validator->passes();
            } catch (Throwable $exception) {
                $failure = $exception;
            }
        });

        try {
            $this->assertTrue(EngineCoroutine::cancelById($lookup, throwException: true));
        } finally {
            $this->assertTrue(Coroutine::joinUninterruptibly([$lookup], 2));
        }
        $this->assertInstanceOf(CanceledException::class, $failure);
    }
}

class DnsLookupValidator extends Validator
{
    public Closure $lookup;

    /**
     * Resolve records without querying a live DNS server.
     */
    protected function getDnsRecords(string $hostname, int $type): array|false
    {
        return ($this->lookup)($hostname, $type);
    }
}
