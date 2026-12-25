<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Horizon\Controller;

use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Horizon\Contracts\TagRepository;
use Hypervel\Horizon\JobPayload;
use Hypervel\Tests\Integration\Horizon\Controller\Fixtures\User;
use Hypervel\Tests\Integration\Horizon\ControllerTestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function json_encode;

class MonitoringControllerTest extends ControllerTestCase
{
    use VerifiesDoubles;

    public function testMonitoredTagsAndJobCountsAreReturned(): void
    {
        $tags = Double::for(TagRepository::class)->strict();

        $tags->allows('monitoring')->returns(['first', 'second']);
        $tags->allows('count')->with('first')->returns(1);
        $tags->allows('count')->with('failed:first')->returns(1);
        $tags->allows('count')->with('second')->returns(2);
        $tags->allows('count')->with('failed:second')->returns(2);

        $this->app->instance(TagRepository::class, $tags);

        $response = $this->actingAs(new User)
            ->get('/horizon/api/monitoring');

        $response->assertJson([
            ['tag' => 'first', 'count' => 2],
            ['tag' => 'second', 'count' => 4],
        ]);
    }

    public function testMonitoredJobsCanBePaginatedByTag(): void
    {
        $tags = resolve(TagRepository::class);
        $jobs = resolve(JobRepository::class);

        // Add monitored jobs...
        for ($i = 0; $i < 50; ++$i) {
            $tags->add((string) $i, ['tag']);

            $jobs->remember('redis', 'default', new JobPayload(
                json_encode(['id' => (string) $i, 'displayName' => 'foo'])
            ));
        }

        // Paginate first set...
        $response = $this->actingAs(new User)
            ->get('/horizon/api/monitoring/tag?tag=tag');

        $results = $response->json('jobs');

        $this->assertCount(25, $results);
        $this->assertSame('49', $results[0]['id']);
        $this->assertSame('25', $results[24]['id']);

        $this->get('/horizon/api/monitoring/tag?limit=0')->assertJsonCount(25, 'jobs');

        // Paginate second set...
        $response = $this->actingAs(new User)
            ->get('/horizon/api/monitoring/tag?starting_at=25&tag=tag');

        $results = $response->json('jobs');

        $this->assertCount(25, $results);
        $this->assertSame('24', $results[0]['id']);
        $this->assertSame('0', $results[24]['id']);
        $this->assertSame(25, $results[0]['index']);
        $this->assertSame(49, $results[24]['index']);
    }

    public function testCanPaginateWhereJobsDontExist(): void
    {
        $tags = resolve(TagRepository::class);

        for ($i = 0; $i < 50; ++$i) {
            $tags->add((string) $i, ['tag']);
        }

        $response = $this->actingAs(new User)
            ->get('/horizon/api/monitoring/tag?starting_at=1000');

        $this->assertCount(0, $response->json('jobs'));
    }

    public function testCanStartMonitoringTags(): void
    {
        $tags = resolve(TagRepository::class);

        $this->actingAs(new User)
            ->post('/horizon/api/monitoring', ['tag' => 'taylor']);

        $this->assertEquals(['taylor'], $tags->monitoring());
    }

    public function testCanStopMonitoringTags(): void
    {
        $tags = resolve(TagRepository::class);
        $jobs = resolve(JobRepository::class);

        // Add monitored jobs...
        for ($i = 0; $i < 50; ++$i) {
            $tags->add((string) $i, ['tag']);

            $jobs->remember('redis', 'default', new JobPayload(
                json_encode(['id' => (string) $i, 'displayName' => 'foo'])
            ));
        }

        $this->actingAs(new User)
            ->delete('/horizon/api/monitoring/tag');

        // Ensure monitored jobs were deleted...
        $response = $this->actingAs(new User)
            ->get('/horizon/api/monitoring/tag?tag=tag');

        $results = $response->json('jobs');

        $this->assertCount(0, $results);
    }
}
