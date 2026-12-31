<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Hypervel;

use Hypervel\Sentry\SentryConfig;
use Hypervel\Tests\Sentry\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use Sentry\DataCollection\DataCollectionOptions;
use Sentry\DataCollection\HttpMessageType;
use Sentry\DataCollection\KeyValueCollectionBehavior;
use Sentry\State\HubInterface;

class HypervelDataCollectionConfigOptionTest extends TestCase
{
    public function testEmptyCollectionKeepsAllSensitiveCategoriesOff(): void
    {
        $this->assertSame(SentryConfig::DATA_COLLECTION_DEFAULTS, config('sentry.data_collection'));
        $this->resetApplicationWithConfig(['sentry.data_collection' => []]);
        $collection = $this->getDataCollectionOptions();

        $this->assertFalse($collection->shouldCollectUserInfo());
        $this->assertTrue($collection->getCookies()->isOff());
        $this->assertTrue($collection->getHttpHeaders()['request']->isOff());
        $this->assertTrue($collection->getHttpHeaders()['response']->isOff());
        $this->assertSame([], $collection->getHttpBodies());
        $this->assertTrue($collection->getUrlQueryParams()->isOff());
        $this->assertSame(['inputs' => false, 'outputs' => false], $collection->getGenAi());
        $this->assertFalse($collection->shouldCollectDatabaseQueryData());
        $this->assertFalse($collection->shouldCollectQueues());
        $this->assertTrue($collection->getStackFrameVariables()->isOff());
        $this->assertSame(5, $collection->getFrameContextLines());
    }

    #[TestWith(['send_default_pii', true])]
    #[TestWith(['context_lines', 2])]
    #[TestWith(['breadcrumbs.sql_bindings', true])]
    #[TestWith(['tracing.sql_bindings', false])]
    #[TestWith(['data_collection', null])]
    #[TestWith(['data_collection', ['http_headers' => ['mode' => 'off']]])]
    #[TestWith(['data_collection', ['cookies' => ['terms' => ['theme']]]])]
    #[TestWith(['data_collection', ['http_headers' => ['request' => ['mode' => 'typo']]]])]
    public function testInvalidPolicyFailsAtBoot(string $key, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('sentry.' . $key);
        $this->resetApplicationWithConfig(['sentry.' . $key => $value]);
    }

    public function testDataCollectionIsResolvedFromConfig(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => [
                'user_info' => false,
                'cookies' => [
                    'mode' => 'allowList',
                    'terms' => ['theme'],
                ],
                'http_headers' => [
                    'request' => [
                        'mode' => 'denyList',
                        'terms' => ['x-forwarded-for'],
                    ],
                    'response' => [
                        'mode' => 'off',
                    ],
                ],
                'http_bodies' => ['incomingRequest', 'outgoingRequest'],
                'url_query_params' => [
                    'mode' => 'denyList',
                    'terms' => ['email'],
                ],
                'gen_ai' => [
                    'inputs' => false,
                    'outputs' => true,
                ],
                'database_query_data' => false,
                'queues' => false,
                'stack_frame_variables' => [
                    'mode' => 'allowList',
                    'terms' => ['id'],
                ],
                'frame_context_lines' => 3,
            ],
        ]);

        $dataCollection = $this->getDataCollectionOptions();

        $this->assertNotNull($dataCollection);
        $this->assertFalse($dataCollection->shouldCollectUserInfo());
        $this->assertEquals(KeyValueCollectionBehavior::allowList(['theme']), $dataCollection->getCookies());
        $this->assertEquals([
            'request' => KeyValueCollectionBehavior::denyList(['x-forwarded-for']),
            'response' => KeyValueCollectionBehavior::off(),
        ], $dataCollection->getHttpHeaders());
        $this->assertSame([HttpMessageType::incomingRequest(), HttpMessageType::outgoingRequest()], $dataCollection->getHttpBodies());
        $this->assertEquals(KeyValueCollectionBehavior::denyList(['email']), $dataCollection->getUrlQueryParams());
        $this->assertSame(['inputs' => false, 'outputs' => true], $dataCollection->getGenAi());
        $this->assertFalse($dataCollection->shouldCollectDatabaseQueryData());
        $this->assertFalse($dataCollection->shouldCollectQueues());
        $this->assertEquals(KeyValueCollectionBehavior::allowList(['id']), $dataCollection->getStackFrameVariables());
        $this->assertSame(3, $dataCollection->getFrameContextLines());
    }

    public function testPartialSettingsLeaveOtherCategoriesOff(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => [
                'http_headers' => ['request' => ['mode' => 'allowList', 'terms' => ['x-request-id']]],
                'gen_ai' => ['inputs' => true],
                'cookies' => [],
                'stack_frame_variables' => [],
            ],
        ]);

        $collection = $this->getDataCollectionOptions();
        $this->assertEquals(KeyValueCollectionBehavior::allowList(['x-request-id']), $collection->getHttpHeaders()['request']);
        $this->assertTrue($collection->getHttpHeaders()['response']->isOff());
        $this->assertTrue($collection->getCookies()->isOff());
        $this->assertTrue($collection->getStackFrameVariables()->isOff());
        $this->assertSame(['inputs' => true, 'outputs' => false], $collection->getGenAi());
    }

    /**
     * Get the data collection options from the Sentry client.
     */
    private function getDataCollectionOptions(): ?DataCollectionOptions
    {
        return app(HubInterface::class)->getClient()->getOptions()->getDataCollection();
    }
}
