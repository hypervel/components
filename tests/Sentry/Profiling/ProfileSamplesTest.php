<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Profiling;

use Hypervel\Sentry\Profiling\ProfileSamples;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Sentry\Context\OsContext;
use Sentry\Context\RuntimeContext;
use Sentry\Event;
use Sentry\Options;
use Sentry\Profiling\Profile;

use function array_column;

class ProfileSamplesTest extends TestCase
{
    use VerifiesDoubles;

    public function testAnIdleIntervalOnlySeparatesTwoRealSamples(): void
    {
        $samples = new ProfileSamples(1.0);
        $trace = [['file' => __FILE__, 'line' => __LINE__]];
        $samples->markIdle(1.125);
        $samples->record(1.25, $trace, 1);
        $samples->markIdle(1.375);
        $samples->markIdle(1.5);

        $samples->record(1.625, $trace, 3);
        $samples->markIdle(1.75);

        $recording = $samples->finish();
        $this->assertSame([0.25, 0.375, 0.625], array_column($recording, 'timestamp'));
        $this->assertSame([], $recording[1]['trace']);
        $this->assertSame(3, $recording[2]['event_count']);
    }

    #[TestWith([false, 31.0, 100], 'idle predecessor')]
    #[TestWith([true, 30.2, 10], 'real predecessor')]
    public function testLongProfilesRetainOnlyTheAdjacencyNeededByTheSdk(
        bool $ownsPredecessor,
        float $lastTimestamp,
        int $eventCount,
    ): void {
        $samples = new ProfileSamples(0.0);
        $trace = [['file' => __FILE__, 'line' => __LINE__]];
        $samples->record(29.9, $trace, 1);
        if ($ownsPredecessor) {
            $samples->record(30.1, $trace, 1);
        } else {
            $samples->markIdle(30.1);
        }
        $samples->record($lastTimestamp, $trace, $eventCount);
        $this->assertTrue($samples->tooLong);

        $recording = $samples->finish();
        $this->assertSame([30.1, $lastTimestamp], array_column($recording, 'timestamp'));
        $this->assertSame($ownsPredecessor, $recording[0]['trace'] !== []);
        $this->assertSame($eventCount, $recording[1]['event_count']);

        $logger = Double::for(LoggerInterface::class)->strict();
        $logger->expects('warning')->with(Argument::capture($warning));
        $profile = new Profile(new Options(['logger' => $logger]));
        $profile->setExcimerLog($recording);
        $event = Event::createTransaction()
            ->setTransaction('GET /')
            ->setContext('trace', ['trace_id' => '0123456789abcdef0123456789abcdef'])
            ->setOsContext(new OsContext('Linux', '6', machineType: 'x86_64'))
            ->setRuntimeContext(new RuntimeContext('PHP', PHP_VERSION, PHP_SAPI));

        $this->assertNull($profile->getFormattedData($event));
        $this->assertStringEndsWith('which is longer than the allowed 30s, the profile will be discarded.', $warning);
    }
}
