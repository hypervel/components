<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\Transport;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Exceptions\AmbiguousWriteException;
use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Support\Str;
use Hypervel\Tests\Integration\ClickHouse\Fixtures\LostInsertAcknowledgementTransport;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function hrtime;
use function strtolower;

class InsertReplayTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('replayModes')]
    public function testLostAcknowledgementDoesNotDuplicateTheSourceOrMaterializedView(bool $synchronous, bool $factory, bool $factoryFails = false): void
    {
        $admin = ClickHouse::connection();
        $table = 'replay_' . strtolower(Str::random(16));
        $destination = $table . '_destination';
        $view = $table . '_view';
        $connection = null;

        try {
            foreach ([$table, $destination] as $name) {
                $admin->statement("CREATE TABLE `{$name}` (id UInt64, value UInt64) ENGINE = MergeTree ORDER BY id SETTINGS non_replicated_deduplication_window = 100");
            }

            $admin->statement("CREATE MATERIALIZED VIEW `{$view}` TO `{$destination}` AS SELECT id, value FROM `{$table}`");
            $config = $admin->getConfig();
            $selector = new EndpointSelector($config, new ConfigurationUrlParser);
            $endpoint = $selector->write[0];
            $opens = 0;
            $sql = "insert into `{$table}` format JSONEachRow";
            $connection = Double::for(new Connection(
                $config,
                $selector,
                new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
                new BinaryJsonDecoder,
                new ValueDecoder,
            ))->passthru();
            $connection->allows('transport')->resolves(static function () use (&$opens, $endpoint, $sql): Transport {
                $transport = ++$opens === 1 ? new LostInsertAcknowledgementTransport($endpoint, $sql) : new Transport($endpoint);
                $transport->open(hrtime(true) / 1_000_000_000 + $endpoint->connectTimeout);

                return $transport;
            });
            $hooks = 0;
            $connection->beforeExecuting(static function () use (&$hooks): void {
                ++$hooks;
            });
            $calls = 0;
            $failure = new LogicException('Replay source is unavailable.');
            $source = static function () use (&$calls, $factoryFails, $failure): iterable {
                if (++$calls === 2 && $factoryFails) {
                    throw $failure;
                }

                return [['id' => 42, 'value' => 7]];
            };

            try {
                $result = $connection->table($table)->queryId('retry-' . $table)->insertRows(
                    $factory ? $source : [['id' => 42, 'value' => 7]],
                    options: InsertOptions::make()->synchronous($synchronous)->deduplicated('token-' . $table),
                );
                $this->assertFalse($factoryFails);
                $this->assertTrue($result->retried());
                $this->assertTrue($result->waited());
                $this->assertSame('retry-' . $table, $result->queryId());
            } catch (QueryException $exception) {
                $this->assertTrue($factoryFails);
                $this->assertInstanceOf(AmbiguousWriteException::class, $exception->getPrevious());
                $this->assertSame($failure, $exception->getPrevious()->getPrevious());
                $this->assertSame('retry-' . $table, $exception->getPrevious()->queryId);
            }

            $this->assertSame($factoryFails ? 1 : 2, $opens);
            $this->assertSame(1, $hooks);
            $this->assertSame($factory ? 2 : 0, $calls);
            $this->assertSame($factoryFails ? 2 : 1, $connection->getErrorCount());
            $this->assertSame(1, $admin->table($table)->count());
            $this->assertSame(1, $admin->table($destination)->count());
            $this->assertSame('7', $admin->table($destination)->value('value'));
        } finally {
            try {
                $connection?->disconnect();
            } finally {
                foreach ([$view, $destination, $table] as $name) {
                    $admin->statement("DROP TABLE IF EXISTS `{$name}` SYNC");
                }
            }
        }
    }

    /**
     * Verify native deduplication for both acknowledgement policies and replay sources.
     */
    public static function replayModes(): iterable
    {
        yield 'awaited array' => [false, false];
        yield 'awaited factory' => [false, true];
        yield 'synchronous array' => [true, false];
        yield 'synchronous factory' => [true, true];
        yield 'awaited failed factory' => [false, true, true];
        yield 'synchronous failed factory' => [true, true, true];
    }
}
