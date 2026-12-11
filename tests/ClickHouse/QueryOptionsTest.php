<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\ClickHouse\Query\Progress;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_replace;
use function get_object_vars;

class QueryOptionsTest extends TestCase
{
    public function testDefaultsLeaveRequestValuesUnset(): void
    {
        $options = QueryOptions::make();

        $this->assertSame([], $options->settings);
        $this->assertNull($options->queryId);
        $this->assertNull($options->timeout);
        $this->assertNull($options->progress);
        $this->assertTrue($options->retryOnConnectionLoss);
        $this->assertSame([], $options->externalTables);
        $this->assertFalse($options->allowStreamLikeDirectSelect);
        $this->assertTrue($options->compressUploads);
        $this->assertTrue($options->isEmpty());
    }

    public function testEveryRequestOverrideMakesOptionsNonempty(): void
    {
        $defaults = QueryOptions::make();

        foreach ([
            $defaults->settings(['max_threads' => 0]),
            $defaults->queryId('0'),
            $defaults->timeout(1),
            $defaults->onProgress(static function (Progress $progress): void {
            }),
            $defaults->retryOnConnectionLoss(false),
            $defaults->externalTable(ExternalTable::fromRows('targets', ['id' => 'UInt64'], [])),
            $defaults->allowStreamLikeDirectSelect(),
            $defaults->compressUploads(false),
        ] as $options) {
            $this->assertFalse($options->isEmpty());
        }

        $this->assertTrue($defaults->settings([])->queryId(null)->timeout(null)->onProgress(null)
            ->retryOnConnectionLoss()->allowStreamLikeDirectSelect(false)->compressUploads()->isEmpty());
        $this->assertTrue($defaults->isEmpty());
    }

    public function testFluentOptionsPreserveEarlierValuesWithoutMutatingTheirSources(): void
    {
        $callback = static function (Progress $progress): void {
        };
        $defaults = QueryOptions::make();
        $settings = $defaults->settings(['max_threads' => 8, 'max_execution_time' => 10]);
        $identified = $settings->queryId('tenant-query');
        $timed = $identified->timeout(seconds: 30);
        $observed = $timed->onProgress($callback);
        $options = $observed->retryOnConnectionLoss(false);

        $this->assertSame([], $defaults->settings);
        $this->assertNull($settings->queryId);
        $this->assertNull($identified->timeout);
        $this->assertNull($timed->progress);
        $this->assertTrue($observed->retryOnConnectionLoss);
        $this->assertSame([
            'settings' => ['max_threads' => 8, 'max_execution_time' => 10],
            'queryId' => 'tenant-query',
            'timeout' => 30,
            'progress' => $callback,
            'retryOnConnectionLoss' => false,
            'externalTables' => [],
            'allowStreamLikeDirectSelect' => false,
            'compressUploads' => true,
        ], get_object_vars($options));
    }

    public function testEverySetterPreservesExternalInputsAndIndependentReplayPolicy(): void
    {
        $preparations = 0;
        $table = ExternalTable::fromRows('targets', ['id' => 'UInt64'], static function () use (&$preparations): array {
            ++$preparations;

            return [['id' => 42]];
        });
        $defaults = QueryOptions::make();
        $uncompressed = $defaults->compressUploads(false);
        $attached = $uncompressed->externalTable($table);
        $consuming = $attached->allowStreamLikeDirectSelect();
        $options = $consuming
            ->settings(['max_threads' => 4])
            ->queryId('page')
            ->timeout(3)
            ->onProgress(static function (Progress $progress): void {
            })
            ->retryOnConnectionLoss(false)
            ->retryOnConnectionLoss();
        $second = ExternalTable::fromRows('other_targets', ['id' => 'UInt64'], [['id' => 43]]);
        $appended = $options->externalTable($second);
        $disabled = $appended->allowStreamLikeDirectSelect(false);

        $this->assertSame([], $defaults->externalTables);
        $this->assertTrue($defaults->compressUploads);
        $this->assertFalse($uncompressed->compressUploads);
        $this->assertFalse($disabled->compressUploads);
        $this->assertSame(array_replace(get_object_vars($disabled), ['compressUploads' => true]), get_object_vars($disabled->compressUploads()));
        $this->assertFalse($attached->allowStreamLikeDirectSelect);
        $this->assertSame([$table], $options->externalTables);
        $this->assertSame([$table, $second], $appended->externalTables);
        $this->assertTrue($options->allowStreamLikeDirectSelect);
        $this->assertTrue($options->retryOnConnectionLoss);
        $this->assertTrue($appended->allowStreamLikeDirectSelect);
        $this->assertFalse($disabled->allowStreamLikeDirectSelect);
        $this->assertSame(array_replace(get_object_vars($options), [
            'externalTables' => [$table, $second],
            'allowStreamLikeDirectSelect' => false,
        ]), get_object_vars($disabled));
        $this->assertSame(0, $preparations);
    }

    public function testSettingsMergeWithTheLastValueWinning(): void
    {
        $options = QueryOptions::make()
            ->settings(['max_threads' => 8, 'max_block_size' => 65536])
            ->settings(['max_threads' => 4]);

        $this->assertSame(['max_threads' => 4, 'max_block_size' => 65536], $options->settings);
    }

    public function testRejectedSettingsLeaveTheOriginalOptionsUnchanged(): void
    {
        $options = QueryOptions::make()->settings(['max_threads' => 4])->queryId('original')->timeout(3);
        $original = get_object_vars($options);

        try {
            $options->settings(['max_threads' => 8, 'query_id' => 'private-query-id']);
            $this->fail('Transport-owned fields must be rejected when settings are added.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('QueryOptions::queryId()', $exception->getMessage());
            $this->assertStringNotContainsString('private-query-id', $exception->getMessage());
        }

        $this->assertSame($original, get_object_vars($options));
        $this->assertSame(['max_threads' => 2], $options->settings(['max_threads' => 2])->settings);
    }

    public function testOptionalOverridesCanBeClearedAndReadRetriesRestored(): void
    {
        $configured = QueryOptions::make()
            ->queryId('0')
            ->timeout(1)
            ->onProgress(static function (Progress $progress): void {
            })
            ->retryOnConnectionLoss(false);
        $cleared = $configured->queryId(null)->timeout(null)->onProgress(null)->retryOnConnectionLoss();

        $this->assertSame('0', $configured->queryId);
        $this->assertSame(1, $configured->timeout);
        $this->assertNotNull($configured->progress);
        $this->assertFalse($configured->retryOnConnectionLoss);
        $this->assertEquals(QueryOptions::make(), $cleared);
        $this->assertTrue($cleared->isEmpty());
    }

    public function testInvokableProgressCallbacksAreStoredWithoutBeingExecuted(): void
    {
        $observer = new class {
            public array $snapshots = [];

            /**
             * Collect each delivered progress snapshot.
             */
            public function __invoke(Progress $progress): void
            {
                $this->snapshots[] = $progress;
            }
        };
        $options = QueryOptions::make()->onProgress($observer);

        $this->assertSame([], $observer->snapshots);

        $progress = new Progress(readRows: 42);
        ($options->progress)($progress);

        $this->assertSame([$progress], $observer->snapshots);
    }

    #[DataProvider('invalidTimeouts')]
    public function testTimeoutValidationMatchesTheQueryBuilder(int $seconds): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Timeout must be greater than zero.');

        QueryOptions::make()->timeout($seconds);
    }

    /**
     * Provide invalid execution timeout values.
     */
    public static function invalidTimeouts(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
    }
}
