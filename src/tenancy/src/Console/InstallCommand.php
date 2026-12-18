<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Support\Env;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use Symfony\Component\Console\Attribute\AsCommand;

use function Hypervel\Prompts\select;
use function Hypervel\Prompts\text;
use function in_array;
use function is_string;
use function trim;

#[AsCommand(name: 'tenancy:install')]
class InstallCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'tenancy:install
        {--resolver= : The app-role tenant resolver (domain or path)}
        {--domain= : The base domain for platform subdomains when using domain tenancy}
        {--users= : The user ownership model (shared or tenant-owned)}';

    /**
     * The console command description.
     */
    protected string $description = 'Install and configure Hypervel Tenancy';

    /**
     * Create the tenancy installer command.
     */
    public function __construct(
        protected DomainNormalizer $domains,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $resolver = $this->option('resolver');
        $domainOption = $this->option('domain');
        $users = $this->option('users');

        if (is_string($resolver) && ! in_array($resolver, ['domain', 'path'], true)) {
            $this->components->error(
                "Invalid --resolver [{$resolver}]. Expected [domain] or [path].",
            );

            return self::FAILURE;
        }

        if (is_string($users) && ! in_array($users, ['shared', 'tenant-owned'], true)) {
            $this->components->error(
                "Invalid --users [{$users}]. Expected [shared] or [tenant-owned].",
            );

            return self::FAILURE;
        }

        $domain = null;

        if (is_string($domainOption) && $domainOption !== '') {
            try {
                $domain = $this->domains->normalize($domainOption)->hostname;
            } catch (InvalidDomainException $exception) {
                $this->components->error(
                    "Invalid --domain [{$domainOption}]: {$exception->getMessage()}",
                );

                return self::FAILURE;
            }
        }

        $resolver = is_string($resolver) ? $resolver : $this->promptResolver();

        if ($resolver === 'path' && $domain !== null) {
            $this->components->error(
                'The --domain option cannot be used with path tenancy.',
            );

            return self::FAILURE;
        }

        if ($domainOption === null && $resolver === 'domain') {
            $domain = $this->promptBaseDomain();
        }

        $users = is_string($users) ? $users : $this->promptUserOwnership();

        $variables = [
            'TENANCY_APP_RESOLVER' => $resolver,
            'TENANCY_URL_ORIGIN_ROLE' => $resolver === 'path' ? 'null' : 'app',
        ];

        if ($domain !== null) {
            $variables['TENANCY_PLATFORM_BASE_DOMAIN'] = $domain;
        }

        Env::writeVariables($variables, $this->hypervel->environmentFilePath());

        if ($this->callSilent('vendor:publish', [
            '--tag' => 'tenancy-config',
        ]) !== self::SUCCESS) {
            $this->components->error(
                'Unable to publish the [tenancy-config] resources.',
            );

            return self::FAILURE;
        }

        $this->components->info('Tenancy resources installed successfully.');
        $this->renderNextSteps($resolver, $domain, $users);

        return self::SUCCESS;
    }

    /**
     * Prompt for the app-role tenant resolver.
     */
    protected function promptResolver(): string
    {
        if (! $this->input->isInteractive()) {
            return 'domain';
        }

        return (string) select(
            label: 'How should tenants be resolved for the app surface?',
            options: [
                'domain' => 'Domain (subdomains and custom domains)',
                'path' => 'Path (e.g. /{tenant}/...)',
            ],
            default: 'domain',
        );
    }

    /**
     * Prompt for the optional platform base domain for domain tenancy.
     */
    protected function promptBaseDomain(): ?string
    {
        if (! $this->input->isInteractive()) {
            return null;
        }

        $value = trim(text(
            label: 'Platform base domain for tenant subdomains (leave blank to configure later)',
            placeholder: 'app.example.com',
            validate: function (string $input): ?string {
                $trimmed = trim($input);

                if ($trimmed === '') {
                    return null;
                }

                try {
                    $this->domains->normalize($trimmed);

                    return null;
                } catch (InvalidDomainException $exception) {
                    return $exception->getMessage();
                }
            },
        ));

        return $value === '' ? null : $this->domains->normalize($value)->hostname;
    }

    /**
     * Prompt for the user ownership model.
     */
    protected function promptUserOwnership(): string
    {
        if (! $this->input->isInteractive()) {
            return 'shared';
        }

        return (string) select(
            label: 'How are users owned in your application?',
            options: [
                'shared' => 'Shared across tenants (global users table with tenant access grants)',
                'tenant-owned' => 'Owned by each tenant (tenant_id on users table)',
            ],
            default: 'shared',
        );
    }

    /**
     * Print concise next steps tailored to the selected tenancy setup.
     */
    protected function renderNextSteps(string $resolver, ?string $domain, string $users): void
    {
        $this->newLine();

        if ($users === 'shared') {
            $this->line(
                'Users (shared): before migrating, keep the stock traits on App\Models\User, implement HasTenantAccess with HasTenantAccessGrants, and add \'users\' to tenancy.schema.global_tables in config/tenancy.php. After migrating and creating tenants, grant access with $user->grantTenantAccess($tenant); on an already-migrated app, backfill tenant_access_grants for existing users.',
            );
        } else {
            $this->line(
                'Users (tenant-owned): before migrating, implement HasTenantAccess with TenantScoped on App\Models\User and update auth.passwords.users to set \'driver\' => \'cache\' and \'store\' => \'tenant\' (preserving \'provider\', \'expire\', and \'throttle\'). On a fresh schema, keep $table->string(\'email\') without chaining ->unique(), add $table->tenantUuid(indexed: false), and add $table->tenantUnique(\'email\') in your users migration. On an already-migrated app, add a new migration that adds nullable tenant_id, backfills existing rows to their known owners, makes tenant_id non-null with a foreign key to tenants, and replaces the global email unique index with $table->tenantUnique(\'email\').',
            );
        }

        if ($resolver === 'domain' && $domain === null) {
            $this->line(
                'Set TENANCY_PLATFORM_BASE_DOMAIN (or configure tenancy.domains.platform_domains) before creating platform subdomains.',
            );
        }

        if ($resolver === 'path') {
            $this->line(
                'Call Tenancy::corsRoutes() inside each path-resolved tenant route group when cross-origin preflight requests are needed.',
            );
        }

        $this->line(
            'Integer user primary keys need no ID configuration. If your authenticatable models use UUID or ULID primary keys, call Schema::morphUsingUuids() or Schema::morphUsingUlids() in AppServiceProvider::boot() before running `php artisan migrate`.',
        );
        $this->line(
            'If you store Saloon connected OAuth accounts, generate the account migration with `php artisan make:oauth-accounts-table`.',
        );
        $this->line(
            'If you use database notifications, keep Hypervel\'s standard Notifiable concern; run `php artisan make:notifications-table` for a fresh table (for an existing notifications table, backfill tenant_id in an application migration or declare `notifications` in tenancy.schema.global_tables).',
        );
        $this->line(
            'Run `php artisan migrate`, then verify schema classification and data-operation configuration with `php artisan tenancy:schema:check` (or `php artisan doctor`).',
        );
        $this->line(
            'Run a dedicated data-operation worker (`php artisan queue:work tenancy-data --queue=tenancy-data`) for tenant purge, export, and import, and run the application scheduler for domain checks and token pruning.',
        );
        $this->line(
            'Session handoff and impersonation routes register automatically via Tenancy::routes(); call Tenancy::ignoreRoutes() in AppServiceProvider::register() if you want to mount them manually.',
        );
    }
}
