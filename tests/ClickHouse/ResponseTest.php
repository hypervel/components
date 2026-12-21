<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\Response;
use Hypervel\ClickHouse\Query\Progress;
use Hypervel\ClickHouse\Query\Summary;
use Hypervel\Tests\TestCase;
use JsonException;

use function serialize;

class ResponseTest extends TestCase
{
    public function testResponseStartsIncompleteWithItsRequestedQueryId(): void
    {
        $response = new Response('requested-query');

        $this->assertSame('requested-query', $response->queryId);
        $this->assertSame(0, $response->status);
        $this->assertFalse($response->completed);
        $this->assertFalse($response->transferCompleted);
        $this->assertFalse($response->sent);
        $this->assertSame(0, $response->curlError);
        $this->assertNull($response->exceptionTag);
        $this->assertNull($response->columns);
        $this->assertNull($response->totals);
        $this->assertNull($response->extremes);
        $this->assertNull($response->rowsBeforeLimitAtLeast);
        $this->assertEquals(new Progress, $response->progress());
        $this->assertEquals(new Summary, $response->summary());
    }

    public function testKnownHeadersAreCaseInsensitiveAndUnknownHeadersAreNotRetained(): void
    {
        $response = new Response('requested-query');
        $response->recordHeader('X-ClickHouse-Query-Id', 'server-query');
        $response->recordHeader('x-clickhouse-exception-code', '159');
        $response->recordHeader('X-ClickHouse-Exception-Tag', 'native-exception-tag');
        $response->recordHeader('X-CLICKHOUSE-FORMAT', 'JSONCompactEachRowWithProgress');
        $response->recordHeader('X-ClickHouse-Server-Display-Name', 'analytics-1');
        $response->recordHeader('X-ClickHouse-Timezone', 'Europe/Paris');
        $response->recordHeader('X-Unknown-Secret', 'do-not-store');

        $this->assertSame('server-query', $response->queryId);
        $this->assertSame(159, $response->exceptionCode);
        $this->assertSame('native-exception-tag', $response->exceptionTag);
        $this->assertSame('JSONCompactEachRowWithProgress', $response->format);
        $this->assertSame('analytics-1', $response->serverDisplayName);
        $this->assertSame('Europe/Paris', $response->timezone);
        $this->assertStringNotContainsString('do-not-store', serialize($response));
    }

    public function testProgressReplacesOnlySuppliedCountersAndDoesNotAddPackets(): void
    {
        $response = new Response('query');
        $response->recordProgress((object) [
            'read_rows' => '10',
            'read_bytes' => '1000',
            'total_rows_to_read' => '20',
            'written_rows' => '2',
            'written_bytes' => '200',
            'elapsed_ns' => (string) PHP_INT_MAX,
        ]);
        $snapshot = $response->progress();
        $response->recordProgress((object) ['read_rows' => '20', 'written_rows' => 0, 'unknown_field' => 'ignored']);

        $this->assertEquals(new Progress(10, 1000, 20, 2, 200, PHP_INT_MAX), $snapshot);
        $this->assertEquals(new Progress(20, 1000, 20, 0, 200, PHP_INT_MAX), $response->progress());
        $this->assertStringNotContainsString('unknown_field', serialize($response));
    }

    public function testFinalSummaryUsesProgressAndPreservesHeaderOnlyFields(): void
    {
        $response = new Response('query');
        $response->recordHeader('X-ClickHouse-Summary', '{"read_rows":"1","read_bytes":"100","written_rows":"2","written_bytes":"200","total_rows_to_read":"20","result_rows":"3","result_bytes":"300","elapsed_ns":"10","memory_usage":"4096"}');
        $response->recordProgress((object) ['read_rows' => '20', 'read_bytes' => '2000', 'elapsed_ns' => '900', 'written_rows' => '0']);

        $this->assertEquals(new Summary(20, 2000, 0, 200, 20, 3, 300, 900, 4096), $response->summary());

        $response->recordHeader('X-ClickHouse-Summary', '{"read_rows":"1","result_rows":"4","result_bytes":"400","memory_usage":"8192"}');

        $this->assertEquals(new Summary(20, 2000, 0, 0, 0, 4, 400, 900, 8192), $response->summary());
    }

    public function testInvalidSummaryJsonPropagatesAsAProtocolParsingError(): void
    {
        $response = new Response('query');

        $this->expectException(JsonException::class);

        $response->recordHeader('X-ClickHouse-Summary', '{"read_rows":');
    }
}
