<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Oidc\ClientSession;
use Hypervel\Oidc\Jobs\SendBackChannelLogout;
use Hypervel\Support\Facades\Bus;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Facades\DB;
use Hypervel\Tests\Oidc\Fixtures\FeatureTestCase;

use function count;

class PruneCommandTest extends FeatureTestCase
{
    public function testPrunesAcrossBatchesWithoutDeletingLiveParticipation(): void
    {
        $live = ClientSession::factory()->create();
        $live->client->forceFill(['backchannel_logout_uri' => 'https://app.example/logout'])->save();
        ClientSession::factory()->count(101)->create([
            'client_id' => $live->client_id,
            'expires_at' => Date::now()->subMinute(),
        ]);
        Bus::fake();
        DB::enableQueryLog();

        $this->artisan('oidc:prune')->expectsOutputToContain('Pruned 101')->assertSuccessful();
        $this->assertLessThan(10, count(DB::getQueryLog()));
        DB::disableQueryLog();
        Bus::assertDispatchedTimes(SendBackChannelLogout::class, 101);
        $this->assertSame([$live->id], ClientSession::pluck('id')->all());
    }
}
