<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Http;

use Hypervel\Cache\CacheManager;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\DB;
use Hypervel\Telescope\Database\Factories\EntryModelFactory;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\Http\Controllers\DumpController;
use Hypervel\Telescope\Http\Middleware\Authorize;
use Hypervel\Telescope\Storage\EntryQueryOptions;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testing\TestResponse;
use Hypervel\Tests\Telescope\FeatureTestCase;
use JMac\Testing\Double;
use PHPUnit\Framework\Assert as PHPUnit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_column;
use function http_build_query;
use function json_encode;

class RouteTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(Authorize::class);

        $this->registerAssertJsonExactFragmentMacro();
    }

    #[DataProvider('telescopeIndexRoutesProvider')]
    public function testRoute(string $endpoint, string $_entryType): void
    {
        $this->post($endpoint)
            ->assertSuccessful()
            ->assertJsonStructure(['entries' => []]);
    }

    #[DataProvider('telescopeIndexRoutesProvider')]
    public function testSimpleListOfEntries(string $endpoint, string $entryType): void
    {
        $entry = EntryModelFactory::new()->create(['type' => $entryType]);
        $entry->refresh();

        $this->post($endpoint)
            ->assertSuccessful()
            ->assertJsonExactFragment($entry->uuid, 'entries.0.id')
            ->assertJsonExactFragment($entryType, 'entries.0.type')
            ->assertJsonExactFragment($entry->sequence, 'entries.0.sequence')
            ->assertJsonExactFragment($entry->batch_id, 'entries.0.batch_id');
    }

    public static function telescopeIndexRoutesProvider(): array
    {
        return [
            'Mail' => ['/telescope/telescope-api/mail', EntryType::MAIL],
            'Exceptions' => ['/telescope/telescope-api/exceptions', EntryType::EXCEPTION],
            'Dumps' => ['/telescope/telescope-api/dumps', EntryType::DUMP],
            'Logs' => ['/telescope/telescope-api/logs', EntryType::LOG],
            'Notifications' => ['/telescope/telescope-api/notifications', EntryType::NOTIFICATION],
            'Jobs' => ['/telescope/telescope-api/jobs', EntryType::JOB],
            'Events' => ['/telescope/telescope-api/events', EntryType::EVENT],
            'Cache' => ['/telescope/telescope-api/cache', EntryType::CACHE],
            'Queries' => ['/telescope/telescope-api/queries', EntryType::QUERY],
            'Models' => ['/telescope/telescope-api/models', EntryType::MODEL],
            'Request' => ['/telescope/telescope-api/requests', EntryType::REQUEST],
            'Commands' => ['/telescope/telescope-api/commands', EntryType::COMMAND],
            'Schedule' => ['/telescope/telescope-api/schedule', EntryType::SCHEDULED_TASK],
            'Redis' => ['/telescope/telescope-api/redis', EntryType::REDIS],
            'Client Requests' => ['/telescope/telescope-api/client-requests', EntryType::CLIENT_REQUEST],
            'Reverb' => ['/telescope/telescope-api/reverb', EntryType::REVERB],
        ];
    }

    public function testDumpEntriesRemainReadableWhenCoordinationIsUnavailable(): void
    {
        $cache = Double::for(CacheManager::class)->strict();
        $cache->expects('coordinationStore')->throws(new RuntimeException('Cache unavailable.'));
        $this->app->instance(DumpController::class, new DumpController($cache));
        $entry = EntryModelFactory::new()->create(['type' => EntryType::DUMP]);

        $this->post('/telescope/telescope-api/dumps')
            ->assertSuccessful()
            ->assertJsonExactFragment($entry->uuid, 'entries.0.id');
    }

    public function testBlankFiltersAreAbsentWithoutMiddlewareThatNormalizesInput(): void
    {
        // The dashboard sends an empty string for an unset filter, and an application can turn off
        // the middleware that trims input, so the request is read here as it arrived.
        $options = EntryQueryOptions::fromRequest(Request::create('/', 'POST', [
            'tag' => '0',
            'family_hash' => '',
            'batch_id' => ' ',
            'before' => '',
            'take' => ' ',
            'uuids' => [],
        ]));

        $this->assertSame('0', $options->tag);
        $this->assertNull($options->familyHash);
        $this->assertNull($options->batchId);
        $this->assertNull($options->beforeSequence);
        $this->assertSame(50, $options->limit);
        $this->assertSame([], $options->uuids);
    }

    /**
     * @param array<string, mixed> $query
     */
    #[TestWith([['take' => 0], 'take'])]
    #[TestWith([['take' => -1], 'take'])]
    #[TestWith([['before' => 'latest'], 'before'])]
    #[TestWith([['before' => 0], 'before'])]
    #[TestWith([['batch_id' => 'not-a-uuid'], 'batch_id'])]
    #[TestWith([['uuids' => ['not-a-uuid']], 'uuids.0'])]
    #[TestWith([['uuids' => ['']], 'uuids.0'])]
    public function testAnInvalidFilterIsAValidationErrorInsteadOfAQuery(array $query, string $field): void
    {
        $this->postJson('/telescope/telescope-api/logs?' . http_build_query($query))
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    }

    public function testTagLinksMatchLiterallyWhileSearchesMatchAnyListedTag(): void
    {
        $entries = [];

        foreach (['a', 'b', 'a,b', 'unrelated'] as $tag) {
            $entry = EntryModelFactory::new()->create(['type' => EntryType::LOG]);
            $entries[$tag] = $entry->uuid;

            DB::table('telescope_entries_tags')->insert([
                'entry_uuid' => $entry->uuid,
                'tag' => $tag,
            ]);
        }

        $response = $this->post('/telescope/telescope-api/logs?tag=a%2Cb&exact_tag=1')
            ->assertSuccessful();

        $this->assertSame([$entries['a,b']], array_column($response->json('entries'), 'id'));

        foreach (['a,b', 'b, a'] as $search) {
            $response = $this->post('/telescope/telescope-api/logs?' . http_build_query(['tag' => $search]))
                ->assertSuccessful();

            $this->assertEqualsCanonicalizing(
                [$entries['a'], $entries['b']],
                array_column($response->json('entries'), 'id'),
            );
        }
    }

    public function testQueueDetailReturnsTheCompleteRelatedBatch(): void
    {
        $batchId = '84674055-d1ae-449b-9f27-a532ad669a84';
        $entry = EntryModelFactory::new()->create([
            'type' => EntryType::JOB,
            'content' => ['updated_batch_id' => $batchId],
        ]);

        EntryModelFactory::times(51)->create(['batch_id' => $batchId]);

        $response = $this->get("/telescope/telescope-api/jobs/{$entry->uuid}")
            ->assertSuccessful();

        $this->assertCount(51, $response->json('batch'));
    }

    public function testRecordingRequestsSetTheDesiredStateEvenWhenTheDashboardIsStale(): void
    {
        $cache = $this->app->make('cache')->coordinationStore();
        $url = '/telescope/telescope-api/recording';

        $this->putJson($url, [])->assertUnprocessable();
        foreach ([false, false, true, true] as $recording) {
            $this->putJson($url, ['recording' => $recording])->assertSuccessful();
            $this->assertSame(! $recording, $cache->get('telescope:pause-recording', false));
        }
    }

    private function registerAssertJsonExactFragmentMacro(): void
    {
        $assertion = function ($expected, $key) {
            $jsonResponse = $this->json(); // @phpstan-ignore-line

            PHPUnit::assertEquals(
                $expected,
                $actualValue = data_get($jsonResponse, $key),
                "Failed asserting that [{$actualValue}] matches expected [{$expected}]." . PHP_EOL . PHP_EOL
                    . json_encode($jsonResponse)
            );

            return $this;
        };

        TestResponse::macro('assertJsonExactFragment', $assertion);
    }

    public function testMailPreviewIsSandboxed(): void
    {
        $entry = EntryModelFactory::new()->create([
            'type' => EntryType::MAIL,
            'content' => ['html' => '<script>alert(document.domain)</script>'],
        ]);

        $this->get("/telescope/telescope-api/mail/{$entry->uuid}/preview")
            ->assertSuccessful()
            ->assertHeader('Content-Security-Policy', "sandbox allow-popups allow-popups-to-escape-sandbox; frame-ancestors 'self'")
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee('<script>alert(document.domain)</script>', false);
    }

    public function testNamedRoute(): void
    {
        $this->assertEquals(
            url(config('telescope.path')),
            route('telescope')
        );
    }

    #[WithConfig('telescope.domain', 'telescope.test')]
    public function testRoutesCanBeLimitedToTheConfiguredDomain(): void
    {
        $this->post('http://telescope.test/telescope/telescope-api/mail')
            ->assertSuccessful();

        $this->post('http://other.test/telescope/telescope-api/mail')
            ->assertNotFound();
    }
}
