<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\OpenApi\Model\ResponseStatus;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_reverse;

class ResponseStatusTest extends TestCase
{
    #[DataProvider('dispatchCases')]
    public function testDeclaredOverridesRemainExcludedWhetherOrNotTheyAreSelected(string $selected, array $declared, array $excluded, array $accepted, array $rejected, array $bodyless): void
    {
        foreach ([$declared, array_reverse($declared)] as $declarations) {
            $status = ResponseStatus::from($selected, $declarations);

            $this->assertSame($excluded, $status->excluded);
            $this->assertSame($bodyless, $status->bodylessStatuses());

            foreach ($accepted as $code) {
                $this->assertTrue($status->matches($code), "Expected [{$selected}] to accept [{$code}].");
            }

            foreach ($rejected as $code) {
                $this->assertFalse($status->matches($code), "Expected [{$selected}] to reject [{$code}].");
            }
        }
    }

    /**
     * Cover exact, range and default precedence without expanding a status table.
     */
    public static function dispatchCases(): iterable
    {
        yield 'exact before range' => ['200', [200, '2XX', 'default'], [], [200], [201, 204, 400], []];
        yield 'range excludes exact' => ['2XX', [200, '2XX'], ['200'], [201, 204], [200, 300], [204, 205]];
        yield 'bodyless overrides remove null widening' => ['2XX', [204, 205, '2XX'], ['204', '205'], [200, 299], [204, 205, 304], []];
        yield 'default excludes a whole range' => ['default', [304, '3XX', 'default'], ['3XX'], [200, 404], [103, 300, 304, 399], [204, 205]];
        yield 'default excludes exact only' => ['default', [204, 304, 'default'], ['204', '304'], [200, 205, 400], [204, 304], [205]];
        yield 'ranges subsume redundant default exclusions' => ['default', [200, 404, '2XX', '4XX', 'default'], ['2XX', '4XX'], [304, 500], [200, 205, 404], [304]];
        yield 'interim declarations need no default branch' => ['default', [101, '1XX', 'default'], [], [200, 500], [100, 101, 199], [204, 205, 304]];
        yield 'explicit no content' => ['304', [304, '3XX'], [], [304], [200, 303], [304]];
    }
}
