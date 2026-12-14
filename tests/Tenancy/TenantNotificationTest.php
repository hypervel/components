<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\TenantNotificationTest;

use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Notifications\Channels\DatabaseChannel;
use Hypervel\Notifications\Notification;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Concerns\TenantNotifiable;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantNotification;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;
use RuntimeException;

use function dirname;
use function ucfirst;

#[WithConfig('database.default', 'testing')]
class TenantNotificationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Prepare notification fixture tables.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::create('tenant_notification_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });

        $this->createNotificationsTable(withTenant: true);
    }

    /**
     * Assert database notifications are created and read within their tenant.
     */
    public function testDatabaseNotificationsAreTenantOwned(): void
    {
        $tenant = $this->tenant('acme');
        $otherTenant = $this->tenant('other');
        $user = TenantNotificationUser::create(['name' => 'Taylor']);
        $tenancy = $this->app->make(TenancyManager::class);
        $channel = new DatabaseChannel;

        $tenancy->setTenant($tenant);
        $first = $channel->send($user, $this->notification('first'));
        $tenancy->setTenant($otherTenant);
        $second = $channel->send($user, $this->notification('second'));

        $this->assertInstanceOf(TenantNotification::class, $first);
        $this->assertSame($tenant->id, $first->tenant_id);
        $this->assertSame($otherTenant->id, $second->tenant_id);

        $tenancy->setTenant($tenant);
        $this->assertSame(['first'], $user->notifications()->get()->pluck('data.message')->all());

        $tenancy->setTenant($otherTenant);
        $this->assertSame(['second'], $user->notifications()->get()->pluck('data.message')->all());
    }

    /**
     * Assert notification queries fail without tenant context.
     */
    public function testNotificationRelationFailsWithoutTenantContext(): void
    {
        $user = TenantNotificationUser::create(['name' => 'Taylor']);

        $this->expectException(TenantContextMissingException::class);

        $user->notifications()->get();
    }

    /**
     * Assert archived tenants cannot receive new database notifications.
     */
    public function testArchivedTenantCannotReceiveDatabaseNotifications(): void
    {
        $tenant = $this->tenant('acme', TenantStatus::Archived);
        $user = TenantNotificationUser::create(['name' => 'Taylor']);
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $this->expectException(TenantArchivedException::class);

        (new DatabaseChannel)->send($user, $this->notification('blocked'));
    }

    /**
     * Assert the published migration refuses ambiguous existing rows.
     */
    public function testPublishedMigrationRequiresExistingRowsToBeBackfilled(): void
    {
        Schema::drop('notifications');
        $this->createNotificationsTable(withTenant: false);
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid7(),
            'type' => TenantDatabaseNotification::class,
            'notifiable_type' => TenantNotificationUser::class,
            'notifiable_id' => (string) Str::uuid7(),
            'data' => '{}',
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $migration = $this->notificationOwnershipMigration();

        try {
            $migration->up();
            $this->fail('The migration should reject existing unowned rows.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'Backfill each notification with its tenant',
                $exception->getMessage(),
            );
        }

        $this->assertFalse(Schema::hasColumn('notifications', 'tenant_id'));
    }

    /**
     * Assert the published migration adds required tenant ownership when empty.
     */
    public function testPublishedMigrationAddsTenantOwnershipToAnEmptyTable(): void
    {
        Schema::drop('notifications');
        $this->createNotificationsTable(withTenant: false);
        $migration = $this->notificationOwnershipMigration();

        $migration->up();

        $this->assertTrue(Schema::hasColumn('notifications', 'tenant_id'));
        $migration->down();
        $this->assertFalse(Schema::hasColumn('notifications', 'tenant_id'));
    }

    /**
     * Create a customer tenant fixture.
     */
    protected function tenant(
        string $slug,
        TenantStatus $status = TenantStatus::Active,
    ): Tenant {
        $tenant = Tenant::create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => TenantStatus::Active,
            'settings' => [],
        ]);

        if ($status === TenantStatus::Archived) {
            $tenant->status = TenantStatus::Archived;
            $tenant->archived_at = now();
            $tenant->purge_eligible_at = now()->addDay();
            $tenant->syncOriginal();
        }

        return $tenant;
    }

    /**
     * Create a database notification fixture.
     */
    protected function notification(string $message): TenantDatabaseNotification
    {
        $notification = new TenantDatabaseNotification($message);
        $notification->id = (string) Str::uuid7();

        return $notification;
    }

    /**
     * Create the framework notification table shape.
     */
    protected function createNotificationsTable(bool $withTenant): void
    {
        Schema::create('notifications', function (Blueprint $table) use ($withTenant): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->uuidMorphs('notifiable');

            if ($withTenant) {
                $table->foreignUuid('tenant_id')->constrained('tenants');
            }

            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            if ($withTenant) {
                $table->index(['tenant_id', 'created_at']);
            }
        });
    }

    /**
     * Load the published notification ownership migration.
     */
    protected function notificationOwnershipMigration(): Migration
    {
        return require dirname(__DIR__, 2)
            . '/src/tenancy/database/publish/'
            . '2026_07_23_000600_add_tenant_id_to_notifications_table.php';
    }
}

/**
 * @property string $id
 * @property string $name
 */
class TenantNotificationUser extends Model
{
    use HasUuids;
    use TenantNotifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected array $fillable = [
        'name',
    ];
}

class TenantDatabaseNotification extends Notification
{
    /**
     * Create a new notification.
     */
    public function __construct(protected string $message)
    {
    }

    /**
     * Get the database representation of the notification.
     */
    public function toDatabase(TenantNotificationUser $notifiable): array
    {
        return [
            'message' => $this->message,
        ];
    }
}
