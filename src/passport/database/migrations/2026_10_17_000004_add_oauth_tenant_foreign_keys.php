<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Passport\Enums\TenancyMode;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\TenancyManager;

return new class extends Migration {
    /**
     * Determine if this migration should run.
     */
    public function shouldRun(): bool
    {
        return Container::getInstance()->bound(TenancyManager::class);
    }

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::pretending() && ! $this->shouldRun()) {
            return;
        }

        $tenantClients = config()->enum('passport.tenancy.clients', TenancyMode::class) === TenancyMode::Tenant;

        foreach (['oauth_auth_codes', 'oauth_access_tokens'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($tenantClients): void {
                if ($tenantClients) {
                    $table->sameTenantForeign('oauth_clients', 'client_id');
                } else {
                    $table->foreign('client_id')->references('id')->on('oauth_clients');
                }
            });
        }

        Schema::table('oauth_refresh_tokens', function (Blueprint $table): void {
            $table->sameTenantForeign('oauth_refresh_token_families', 'family_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $targets = [
            'oauth_refresh_tokens' => [['tenant_id', 'family_id']],
            'oauth_access_tokens' => [['tenant_id', 'client_id'], ['client_id']],
            'oauth_auth_codes' => [['tenant_id', 'client_id'], ['client_id']],
        ];

        $connection = Schema::getConnection();

        foreach ($targets as $name => $columnSets) {
            $foreignKeys = array_values(array_filter(
                $connection->withoutPretending(static fn (): array => Schema::getForeignKeys($name)),
                static fn (array $foreignKey): bool => in_array($foreignKey['columns'], $columnSets, true),
            ));

            Schema::table($name, function (Blueprint $table) use ($foreignKeys): void {
                foreach ($foreignKeys as $foreignKey) {
                    $table->dropForeign($foreignKey['columns'], $foreignKey['name']);
                }
            });
        }
    }

    /**
     * Get the migration connection name.
     */
    public function getConnection(): ?string
    {
        return $this->connection ?? config()->nullableString('passport.connection', null);
    }
};
