<?php

declare(strict_types=1);

namespace Hypervel\Tests\Log;

use DateTimeImmutable;
use Hypervel\Contracts\Log\ContextLogProcessor;
use Hypervel\Log\Context\Repository;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger as Monolog;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

class ContextLogProcessorTest extends TestCase
{
    #[WithConfig('app.sensitive_fields', ['tax_number'])]
    public function testContextIsAddedToLogRecords(): void
    {
        Repository::getInstance()->add('trace_id', 'abc-123');
        Repository::getInstance()->add('user_id', 42);
        Repository::getInstance()->add('tax_number', 'private');

        $handler = new TestHandler;
        $logger = new Monolog('test', [$handler], [$this->app->make(ContextLogProcessor::class)]);

        $logger->info('test message');

        $record = $handler->getRecords()[0];
        $this->assertSame('abc-123', $record->extra['trace_id']);
        $this->assertSame(42, $record->extra['user_id']);
        $this->assertSame('REDACTED', $record->extra['tax_number']);
    }

    public function testContextPreservesNumericKeysInLogRecords(): void
    {
        Repository::getInstance()->add('123', 'new');

        $record = new LogRecord(
            datetime: new DateTimeImmutable,
            channel: 'test',
            level: Level::Info,
            message: 'test',
            extra: [123 => 'old', 456 => 'kept'],
        );

        $record = ($this->app->make(ContextLogProcessor::class))($record);

        $this->assertSame([123 => 'new', 456 => 'kept'], $record->extra);
    }

    public function testHiddenContextIsNotAddedToLogRecords(): void
    {
        Repository::getInstance()->addHidden('secret', 'sensitive-data');

        $handler = new TestHandler;
        $logger = new Monolog('test', [$handler], [$this->app->make(ContextLogProcessor::class)]);

        $logger->info('test message');

        $record = $handler->getRecords()[0];
        $this->assertArrayNotHasKey('secret', $record->extra);
    }

    public function testContextDoesNotOverrideLogMessageContext(): void
    {
        Repository::getInstance()->add('request_id', 'propagated-value');

        $handler = new TestHandler;
        $logger = new Monolog('test', [$handler], [$this->app->make(ContextLogProcessor::class)]);

        $logger->info('test message', ['request_id' => 'message-value']);

        $record = $handler->getRecords()[0];
        // Message context and propagated context live in separate places
        $this->assertSame('message-value', $record->context['request_id']);
        $this->assertSame('propagated-value', $record->extra['request_id']);
    }

    public function testLogProcessorSkipsWhenNoContextExists(): void
    {
        $processor = $this->app->make(ContextLogProcessor::class);

        $record = new LogRecord(
            datetime: new DateTimeImmutable,
            channel: 'test',
            level: \Monolog\Level::Info,
            message: 'test',
        );

        $result = $processor($record);

        // Should return the same record unchanged — no Repository allocated
        $this->assertSame($record, $result);
        $this->assertFalse(Repository::hasInstance());
    }

    public function testLogProcessorSkipsWhenContextIsEmpty(): void
    {
        // Access context but don't add anything
        Repository::getInstance();
        $this->assertTrue(Repository::hasInstance());

        $processor = $this->app->make(ContextLogProcessor::class);

        $record = new LogRecord(
            datetime: new DateTimeImmutable,
            channel: 'test',
            level: \Monolog\Level::Info,
            message: 'test',
        );

        $result = $processor($record);

        // Should return the same record unchanged — context exists but is empty
        $this->assertSame($record, $result);
    }

    public function testCustomLogProcessorCanBeBound(): void
    {
        $custom = new class implements ProcessorInterface {
            public bool $called = false;

            public function __invoke(LogRecord $record): LogRecord
            {
                $this->called = true;

                return $record->with(extra: [...$record->extra, 'custom' => true]);
            }
        };

        $handler = new TestHandler;
        $logger = new Monolog('test', [$handler], [$custom]);

        $logger->info('test message');

        $this->assertTrue($custom->called);
        $record = $handler->getRecords()[0];
        $this->assertTrue($record->extra['custom']);
    }
}
