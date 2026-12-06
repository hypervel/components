<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\TenantFactoryTest;

use Hypervel\Database\Eloquent\Attributes\UseFactory;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Factories\Attributes\UseModel;
use Hypervel\Database\Eloquent\Factories\Factory;
use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\ImpersonationToken;
use Hypervel\Tenancy\Models\SessionHandoffToken;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantAccessGrant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\Testing\Factories\ImpersonationTokenFactory;
use Hypervel\Tenancy\Testing\Factories\SessionHandoffTokenFactory;
use Hypervel\Tenancy\Testing\Factories\TenantAccessGrantFactory;
use Hypervel\Tenancy\Testing\Factories\TenantDomainFactory;
use Hypervel\Tenancy\Testing\Factories\TenantFactory;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;

#[WithConfig('database.default', 'testing')]
class TenantFactoryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Prepare access-grant factory fixtures.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::create('factory_subjects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('tenant_access_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants');
            $table->uuidMorphs('subject');
            $table->string('grant_type')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'subject_type', 'subject_id']);
        });
    }

    /**
     * Assert package factories preserve the calling model class.
     */
    public function testFactoriesResolveBaseAndApplicationModels(): void
    {
        $this->assertInstanceOf(Tenant::class, Tenant::factory()->make());
        $this->assertInstanceOf(
            FactoryApplicationTenant::class,
            FactoryApplicationTenant::factory()->make(),
        );

        $domain = TenantDomain::factory()->make();

        $this->assertInstanceOf(TenantDomain::class, $domain);
        $this->assertNull($domain->tenant_id);
        $this->assertInstanceOf(
            FactoryApplicationTenantDomain::class,
            FactoryApplicationTenantDomain::factory()->make(),
        );

        $grant = TenantAccessGrant::factory()->make();

        $this->assertInstanceOf(TenantAccessGrant::class, $grant);
        $this->assertNull($grant->tenant_id);
        $this->assertNull($grant->subject_id);
        $this->assertInstanceOf(
            FactoryApplicationTenantAccessGrant::class,
            FactoryApplicationTenantAccessGrant::factory()->make(),
        );

        $this->assertInstanceOf(
            SessionHandoffToken::class,
            SessionHandoffToken::factory()->make(),
        );
        $this->assertInstanceOf(
            FactoryApplicationSessionHandoffToken::class,
            FactoryApplicationSessionHandoffToken::factory()->make(),
        );
        $this->assertInstanceOf(
            ImpersonationToken::class,
            ImpersonationToken::factory()->make(),
        );
        $this->assertInstanceOf(
            FactoryApplicationImpersonationToken::class,
            FactoryApplicationImpersonationToken::factory()->make(),
        );
    }

    /**
     * Assert tenant lifecycle states apply only after creation.
     */
    public function testTenantFactoryLifecycleStates(): void
    {
        CarbonImmutable::setTestNow('2026-07-27 12:00:00');
        $this->app->make('config')->set(
            'tenancy.purge.grace_days',
            12,
        );

        $this->assertSame(
            TenantStatus::Active,
            Tenant::factory()->suspended()->make()->status,
        );
        $this->assertSame(
            TenantStatus::Active,
            Tenant::factory()->archived()->make()->status,
        );

        $suspended = Tenant::factory()->suspended()->create();
        $archived = Tenant::factory()->archived()->create();

        $this->assertSame(TenantStatus::Suspended, $suspended->status);
        $this->assertNull($suspended->archived_at);
        $this->assertNull($suspended->purge_eligible_at);
        $this->assertSame(TenantStatus::Archived, $archived->status);
        $this->assertSame(
            CarbonImmutable::now()->getTimestamp(),
            $archived->archived_at?->getTimestamp(),
        );
        $this->assertSame(
            CarbonImmutable::now()->addDays(12)->getTimestamp(),
            $archived->purge_eligible_at?->getTimestamp(),
        );
    }

    /**
     * Assert domain proof states remain independently composable.
     */
    public function testTenantDomainFactoryStates(): void
    {
        CarbonImmutable::setTestNow('2026-07-27 12:00:00');
        $tenant = Tenant::factory()->create();

        $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            function () use ($tenant): void {
                $made = TenantDomain::factory()
                    ->verified()
                    ->validated()
                    ->activated()
                    ->make();

                $this->assertNull($made->is_verified);
                $this->assertNull($made->is_validated);
                $this->assertNull($made->activated_at);

                $verified = TenantDomain::factory()->verified()->create();
                $unverified = TenantDomain::factory()
                    ->verified()
                    ->unverified()
                    ->create();
                $validated = TenantDomain::factory()->validated()->create();
                $activated = TenantDomain::factory()->activated()->create();
                $primary = TenantDomain::factory()->primary()->create();

                $this->assertSame($tenant->id, $verified->tenant_id);
                $this->assertNull($verified->platform_domain_key);
                $this->assertNull($verified->subdomain);
                $this->assertNull($verified->base_domain);
                $this->assertTrue($verified->is_verified);
                $this->assertNotNull($verified->verified_at);
                $this->assertFalse($verified->is_validated);
                $this->assertNull($verified->activated_at);
                $this->assertFalse($unverified->is_verified);
                $this->assertNull($unverified->verified_at);
                $this->assertFalse($validated->is_verified);
                $this->assertTrue($validated->is_validated);
                $this->assertNotNull($validated->validated_at);
                $this->assertNull($validated->activated_at);
                $this->assertFalse($activated->is_verified);
                $this->assertFalse($activated->is_validated);
                $this->assertNotNull($activated->activated_at);
                $this->assertTrue($primary->is_primary);
                $this->assertSame('type:app', $primary->primary_slot);
                $this->assertSame(
                    'central',
                    TenantDomain::factory()->type('central')->make()->type,
                );
            },
        );
    }

    /**
     * Assert access-grant factories use ambient ownership and native relations.
     */
    public function testTenantAccessGrantFactoryStatesAndSubjects(): void
    {
        $tenant = Tenant::factory()->create();
        $subject = FactorySubject::create(['name' => 'Taylor']);

        $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            function () use ($subject, $tenant): void {
                $inactive = TenantAccessGrant::factory()
                    ->forSubject($subject)
                    ->type('owner')
                    ->inactive()
                    ->create();
                $fromFactory = TenantAccessGrant::factory()
                    ->forSubject(FactorySubjectFactory::new())
                    ->active()
                    ->create();

                $this->assertSame($tenant->id, $inactive->tenant_id);
                $this->assertSame(
                    $subject->getMorphClass(),
                    $inactive->subject_type,
                );
                $this->assertSame($subject->id, $inactive->subject_id);
                $this->assertSame('owner', $inactive->grant_type);
                $this->assertFalse($inactive->is_active);
                $this->assertSame($tenant->id, $fromFactory->tenant_id);
                $this->assertInstanceOf(
                    FactorySubject::class,
                    $fromFactory->subject,
                );
                $this->assertTrue($fromFactory->is_active);
            },
        );
    }

    /**
     * Assert one-time token factories expose their lifecycle states.
     */
    public function testTokenFactoryStates(): void
    {
        CarbonImmutable::setTestNow('2026-07-27 12:00:00');

        $handoff = SessionHandoffToken::factory()
            ->expired()
            ->consumed()
            ->revoked()
            ->make();
        $impersonation = ImpersonationToken::factory()
            ->expired()
            ->consumed()
            ->revoked()
            ->make();

        $this->assertTrue($handoff->expires_at->isPast());
        $this->assertNotNull($handoff->consumed_at);
        $this->assertNotNull($handoff->revoked_at);
        $this->assertTrue($impersonation->expires_at->isPast());
        $this->assertNotNull($impersonation->consumed_at);
        $this->assertNotNull($impersonation->revoked_at);
        $this->assertSame('admin.example.com', $impersonation->source_host);
    }

    /**
     * Assert an impersonation audit row resolves its source actor.
     */
    public function testImpersonationAuditResolvesSourceActor(): void
    {
        $tenant = Tenant::factory()->create();
        $actor = FactorySubjectFactory::new()->create();
        $audit = ImpersonationToken::factory()->create([
            'tenant_id' => $tenant->id,
            'source_actor_type' => $actor->getMorphClass(),
            'source_actor_id' => $actor->id,
        ]);

        $this->assertInstanceOf(FactorySubject::class, $audit->sourceActor);
        $this->assertSame($actor->id, $audit->sourceActor->getKey());
    }
}

#[UseFactory(TenantFactory::class)]
class FactoryApplicationTenant extends Tenant
{
    protected ?string $table = 'tenants';
}

#[UseFactory(TenantDomainFactory::class)]
class FactoryApplicationTenantDomain extends TenantDomain
{
    protected ?string $table = 'tenant_domains';
}

#[UseFactory(TenantAccessGrantFactory::class)]
class FactoryApplicationTenantAccessGrant extends TenantAccessGrant
{
    protected ?string $table = 'tenant_access_grants';
}

#[UseFactory(SessionHandoffTokenFactory::class)]
class FactoryApplicationSessionHandoffToken extends SessionHandoffToken
{
    protected ?string $table = 'session_handoff_tokens';
}

#[UseFactory(ImpersonationTokenFactory::class)]
class FactoryApplicationImpersonationToken extends ImpersonationToken
{
    protected ?string $table = 'impersonation_tokens';
}

class FactorySubject extends Model
{
    use HasFactory;
    use HasUuids;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected array $fillable = [
        'name',
    ];
}

/**
 * @extends Factory<FactorySubject>
 */
#[UseModel(FactorySubject::class)]
class FactorySubjectFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
        ];
    }
}
