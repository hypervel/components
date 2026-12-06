<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Models\ImpersonationToken;
use Hypervel\Tenancy\Models\SessionHandoffToken;
use Hypervel\Tenancy\Models\Tenant;

use function hash;

class TenantTokenPruningTest extends TestCase
{
    use DatabaseTruncation;

    /**
     * Assert consumed or expired handoff tokens are prunable.
     */
    public function testPrunesConsumedOrExpiredHandoffTokens(): void
    {
        CarbonImmutable::setTestNow('2026-07-26 12:00:00');

        $expired = $this->handoff(
            expiresAt: CarbonImmutable::now()->subSecond(),
        );
        $consumed = $this->handoff(
            expiresAt: CarbonImmutable::now()->addHour(),
            consumedAt: CarbonImmutable::now(),
        );
        $active = $this->handoff(
            expiresAt: CarbonImmutable::now()->addHour(),
        );
        $revoked = $this->handoff(
            expiresAt: CarbonImmutable::now()->addHour(),
            revokedAt: CarbonImmutable::now(),
        );

        $this->assertEqualsCanonicalizing(
            [$expired->id, $consumed->id],
            (new SessionHandoffToken)->prunable()->pluck('id')->all(),
        );

        $this->assertSame(2, (new SessionHandoffToken)->pruneAll());
        $this->assertTrue($active->fresh()->exists);
        $this->assertTrue($revoked->fresh()->exists);
    }

    /**
     * Assert impersonation tokens preserve the configured audit window.
     */
    public function testPrunesExpiredAndRetainedImpersonationTokens(): void
    {
        CarbonImmutable::setTestNow('2026-07-26 12:00:00');

        $expired = $this->impersonation(
            expiresAt: CarbonImmutable::now()->subSecond(),
        );
        $retained = $this->impersonation(
            expiresAt: CarbonImmutable::now()->subDays(30),
            consumedAt: CarbonImmutable::now()->subDays(89),
        );
        $old = $this->impersonation(
            expiresAt: CarbonImmutable::now()->subDays(100),
            consumedAt: CarbonImmutable::now()->subDays(90),
        );
        $revoked = $this->impersonation(
            expiresAt: CarbonImmutable::now()->addHour(),
            revokedAt: CarbonImmutable::now(),
        );

        $this->assertEqualsCanonicalizing(
            [$expired->id, $old->id],
            (new ImpersonationToken)->prunable()->pluck('id')->all(),
        );

        $this->assertSame(2, (new ImpersonationToken)->pruneAll());
        $this->assertTrue($retained->fresh()->exists);
        $this->assertTrue($revoked->fresh()->exists);
    }

    /**
     * Create a handoff token.
     */
    protected function handoff(
        CarbonImmutable $expiresAt,
        ?CarbonImmutable $consumedAt = null,
        ?CarbonImmutable $revokedAt = null,
    ): SessionHandoffToken {
        return SessionHandoffToken::create([
            'token_hash' => hash('sha256', (string) str()->uuid()),
            'tenant_id' => Tenant::LANDLORD_KEY,
            'source_host' => 'source.test',
            'target_host' => 'target.test',
            'guard' => 'web',
            'provider' => 'users',
            'user_id' => (string) str()->uuid(),
            'expires_at' => $expiresAt,
            'consumed_at' => $consumedAt,
            'revoked_at' => $revokedAt,
        ]);
    }

    /**
     * Create an impersonation token.
     */
    protected function impersonation(
        CarbonImmutable $expiresAt,
        ?CarbonImmutable $consumedAt = null,
        ?CarbonImmutable $revokedAt = null,
    ): ImpersonationToken {
        return ImpersonationToken::create([
            'token_hash' => hash('sha256', (string) str()->uuid()),
            'tenant_id' => Tenant::LANDLORD_KEY,
            'source_actor_type' => 'user',
            'source_actor_id' => (string) str()->uuid(),
            'source_guard' => 'landlord',
            'source_host' => 'admin.test',
            'target_host' => 'target.test',
            'target_guard' => 'web',
            'target_provider' => 'users',
            'user_id' => (string) str()->uuid(),
            'expires_at' => $expiresAt,
            'consumed_at' => $consumedAt,
            'revoked_at' => $revokedAt,
        ]);
    }
}
