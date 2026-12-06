<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Http\Middleware\TrustProxies;
use Hypervel\Sentinel\Http\Middleware\SentinelMiddleware;
use Hypervel\Telescope\Contracts\EntriesRepository;
use Hypervel\Telescope\Http\Middleware\Authorize;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Storage\DatabaseEntriesRepository;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\TelescopeServiceProvider;
use InvalidArgumentException;
use ReflectionProperty;

use function array_column;

class TelescopeServiceProviderTest extends FeatureTestCase
{
    protected bool $yieldBeforeTelescopeContextPropagation = false;

    protected function defineEnvironment(ApplicationContract $app): void
    {
        // This runs before package providers boot, so the callback precedes Telescope's.
        Coroutine::afterCreated(function (): void {
            if ($this->yieldBeforeTelescopeContextPropagation) {
                Coroutine::sleep(0.01);
            }
        });

        parent::defineEnvironment($app);
    }

    public function testForkPreservesCapturedTelescopeContext(): void
    {
        CoroutineContext::set(Telescope::SHOULD_RECORD_CONTEXT_KEY, false);
        $this->yieldBeforeTelescopeContextPropagation = true;
        $recording = null;
        $parentRecording = null;

        $coroutineId = Coroutine::fork(function () use (&$recording, &$parentRecording): void {
            $recording = Telescope::isRecording();
            $parentRecording = CoroutineContext::get(
                Telescope::SHOULD_RECORD_CONTEXT_KEY,
                null,
                Coroutine::parentId(),
            );
        });

        CoroutineContext::set(Telescope::SHOULD_RECORD_CONTEXT_KEY, true);
        Coroutine::join([$coroutineId]);

        $this->assertFalse($recording);
        $this->assertTrue($parentRecording);
    }

    public function testCreateInheritsTelescopeContextFromParent(): void
    {
        CoroutineContext::set(Telescope::SHOULD_RECORD_CONTEXT_KEY, false);
        $this->yieldBeforeTelescopeContextPropagation = true;
        $recording = null;

        $coroutineId = Coroutine::create(function () use (&$recording): void {
            $recording = Telescope::isRecording();
        });

        CoroutineContext::set(Telescope::SHOULD_RECORD_CONTEXT_KEY, true);
        Coroutine::join([$coroutineId]);

        $this->assertTrue($recording);
    }

    public function testForkInheritsOmittedTelescopeContextFromParent(): void
    {
        CoroutineContext::set(Telescope::SHOULD_RECORD_CONTEXT_KEY, false);
        CoroutineContext::set('telescope-test.selected', 'selected');
        $this->yieldBeforeTelescopeContextPropagation = true;
        $observed = null;

        $coroutineId = Coroutine::fork(function () use (&$observed): void {
            $observed = [
                Telescope::isRecording(),
                CoroutineContext::get('telescope-test.selected'),
            ];
        }, ['telescope-test.selected']);

        CoroutineContext::set(Telescope::SHOULD_RECORD_CONTEXT_KEY, true);
        Coroutine::join([$coroutineId]);

        $this->assertSame([true, 'selected'], $observed);
    }

    public function testCreatedRecordingChildDoesNotInheritParentEntryGuard(): void
    {
        $storedBatches = [];
        $store = $this->fakeRecordingStore($storedBatches);
        $coroutineId = null;

        Telescope::tag(function (IncomingEntry $entry) use (&$coroutineId): array {
            if ($entry->content['message'] !== 'parent') {
                return [];
            }

            $coroutineId = Coroutine::create(function (): void {
                Telescope::recordLog(IncomingEntry::make(['message' => 'child']));
            });

            return [];
        });

        Telescope::recordLog(IncomingEntry::make(['message' => 'parent']));

        $this->assertIsInt($coroutineId);
        Coroutine::join([$coroutineId]);
        Telescope::store($store);

        $this->assertSame(['child'], array_column($storedBatches[0], 'message'));
        $this->assertSame(['parent'], array_column($storedBatches[1], 'message'));
        $this->assertNotNull($storedBatches[0][0]['batch_id']);
        $this->assertSame($storedBatches[0][0]['batch_id'], $storedBatches[1][0]['batch_id']);
    }

    public function testDetachedChildStartsWithoutParentRecordingOrBatch(): void
    {
        CoroutineContext::set(Telescope::SHOULD_RECORD_CONTEXT_KEY, true);
        CoroutineContext::set(Telescope::BATCH_ID_CONTEXT_KEY, 'parent-batch');
        $observed = [];

        $coroutineId = Coroutine::createOwned(
            static function () use (&$observed): void {
                $observed = [
                    Telescope::isRecording(),
                    CoroutineContext::get(Telescope::BATCH_ID_CONTEXT_KEY),
                ];
            },
            static function (Closure $run): void {
                $run();
            },
            detached: true,
        );

        Coroutine::join([$coroutineId]);

        $this->assertSame([false, null], $observed);
        $this->assertTrue(Telescope::isRecording());
        $this->assertSame('parent-batch', CoroutineContext::get(Telescope::BATCH_ID_CONTEXT_KEY));
    }

    public function testDetachedForkKeepsSelectedRecordingWithoutInheritingBatch(): void
    {
        CoroutineContext::set(Telescope::SHOULD_RECORD_CONTEXT_KEY, true);
        CoroutineContext::set(Telescope::BATCH_ID_CONTEXT_KEY, 'parent-batch');
        $observed = [];

        $coroutineId = Coroutine::forkOwned(
            static function () use (&$observed): void {
                $observed = [
                    Telescope::isRecording(),
                    CoroutineContext::get(Telescope::BATCH_ID_CONTEXT_KEY),
                ];
            },
            static function (Closure $run): void {
                $run();
            },
            [Telescope::SHOULD_RECORD_CONTEXT_KEY],
            detached: true,
        );

        Coroutine::join([$coroutineId]);

        $this->assertSame([true, null], $observed);
        $this->assertSame('parent-batch', CoroutineContext::get(Telescope::BATCH_ID_CONTEXT_KEY));
    }

    public function testRouteRegistrationRequiresStringPath(): void
    {
        config()->set('telescope.path', null);

        $provider = new class($this->app) extends TelescopeServiceProvider {
            public function registerRoutesForTest(): void
            {
                $this->registerRoutes();
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Configuration value for key [telescope.path] must be a string');

        $provider->registerRoutesForTest();
    }

    public function testDashboardRoutesRunSentinelBeforeTheConfiguredMiddleware(): void
    {
        $this->assertSame(
            [SentinelMiddleware::class . ':telescope', Authorize::class],
            $this->app->make('router')->getMiddlewareGroups()['telescope'],
        );
    }

    public function testLocalDashboardRejectsRequestsForwardedForPublicIps(): void
    {
        $this->app->instance('env', 'local');
        TrustProxies::at('*');

        $this->withHeaders(['X-Forwarded-For' => '202.168.65.217'])
            ->get('/telescope')
            ->assertUnauthorized();
    }

    public function testDatabaseRepositoryUsesDefaultChunkSizeWhenSettingIsOmitted(): void
    {
        $telescope = config()->array('telescope');

        $this->assertSame(
            DatabaseEntriesRepository::DEFAULT_CHUNK_SIZE,
            $telescope['storage']['database']['chunk'],
        );

        unset($telescope['storage']['database']['chunk']);
        config()->set('telescope', $telescope);
        $this->app->forgetInstance(EntriesRepository::class);

        $repository = $this->app->make(EntriesRepository::class);
        $chunkSize = new ReflectionProperty(DatabaseEntriesRepository::class, 'chunkSize');

        $this->assertSame(DatabaseEntriesRepository::DEFAULT_CHUNK_SIZE, $chunkSize->getValue($repository));
    }
}
