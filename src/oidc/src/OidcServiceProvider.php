<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Auth\Events\CurrentDeviceLogout;
use Hypervel\Auth\Events\Login;
use Hypervel\Auth\Events\Logout;
use Hypervel\Auth\Events\OtherDeviceLogout;
use Hypervel\Auth\Events\PasswordConfirmed;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Redis\RedisUsage;
use Hypervel\Contracts\Redis\ReportsRedisUsage;
use Hypervel\Doctor\Support\Configured;
use Hypervel\Oidc\Bridge\IdTokenResponse;
use Hypervel\Oidc\Concerns\HasOidcClientMetadata;
use Hypervel\Oidc\Concerns\HasOidcContext;
use Hypervel\Oidc\Console\PruneCommand;
use Hypervel\Oidc\Contracts\LoggedOutResponse as LoggedOutResponseContract;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Oidc\Http\Responses\LoggedOutResponse;
use Hypervel\Oidc\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Oidc\Integrations\Tenancy\TenantBackChannelLogoutDispatcher;
use Hypervel\Oidc\Integrations\Tenancy\TenantClientSessionRepository;
use Hypervel\Oidc\Integrations\Tenancy\TenantOidcSettingsResolver;
use Hypervel\Oidc\Integrations\Tenancy\TenantUserResolver;
use Hypervel\Oidc\Listeners\ApproveAuthorizationIdentity;
use Hypervel\Oidc\Listeners\CaptureAuthorizationIdentity;
use Hypervel\Oidc\Listeners\ManageBrowserSessions;
use Hypervel\Oidc\Listeners\RecordPasswordConfirmation;
use Hypervel\Oidc\Listeners\ValidateAuthorizationRequest;
use Hypervel\Oidc\Listeners\ValidateClientMetadata;
use Hypervel\Passport\AuthCode as PassportAuthCode;
use Hypervel\Passport\Bridge\TokenIssuance;
use Hypervel\Passport\Client as PassportClient;
use Hypervel\Passport\DeviceCode as PassportDeviceCode;
use Hypervel\Passport\Events\AuthorizationApproved;
use Hypervel\Passport\Events\AuthorizationRequestValidated;
use Hypervel\Passport\Events\AuthorizationUserResolved;
use Hypervel\Passport\Events\ClientMetadataValidated;
use Hypervel\Passport\Passport;
use Hypervel\Passport\RefreshToken as PassportRefreshToken;
use Hypervel\Passport\RefreshTokenFamily as PassportRefreshTokenFamily;
use Hypervel\Passport\Token as PassportToken;
use Hypervel\Support\ServiceProvider;
use Hypervel\Tenancy\TenancyManager;
use InvalidArgumentException;

use function array_replace;
use function array_unique;
use function array_values;
use function in_array;

class OidcServiceProvider extends ServiceProvider implements ReportsRedisUsage
{
    public function reportRedisUsage(RedisUsage $usage): void
    {
        $configured = $this->app->make(Configured::class);
        $usage->queueConnection($configured->string('oidc.logout_connection'));
    }

    /**
     * Register the identity provider's configuration and default policy.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/oidc.php', 'oidc');
        $this->app->singletonIf(
            OidcSettingsResolver::class,
            static fn ($app) => $app->make(
                $app->bound(TenancyManager::class) ? TenantOidcSettingsResolver::class : ConfigOidcSettingsResolver::class,
            ),
        );
        $this->app->singletonIf(
            UserResolver::class,
            static fn ($app) => $app->build(
                $app->bound(TenancyManager::class) ? TenantUserResolver::class : UserResolver::class,
            ),
        );
        $this->app->singletonIf(
            ClientSessionRepository::class,
            static fn ($app) => $app->build(
                $app->bound(TenancyManager::class) ? TenantClientSessionRepository::class : ClientSessionRepository::class,
            ),
        );
        $this->app->singletonIf(
            BackChannelLogoutDispatcher::class,
            static fn ($app) => $app->build(
                $app->bound(TenancyManager::class) ? TenantBackChannelLogoutDispatcher::class : BackChannelLogoutDispatcher::class,
            ),
        );
        $this->app->singletonIf(LoggedOutResponseContract::class, LoggedOutResponse::class);

        $configureDefaults = function (): void {
            if ($this->app->bound(TenancyManager::class)) {
                TenancyIntegration::selectDefaultModels($this->app->make(Repository::class));
            } else {
                $this->registerModels();
            }
        };

        if ($this->app->isBooted()) {
            $configureDefaults();
        } else {
            $this->app->booting($configureDefaults);
        }
    }

    /**
     * Integrate identity metadata and evidence at the existing framework boundaries.
     */
    public function boot(Dispatcher $events, Repository $config): void
    {
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule) use ($config): void {
            if ($config->boolean('oidc.pruning.enabled')) {
                $schedule->command(PruneCommand::class)->cron($config->string('oidc.pruning.schedule'))
                    ->onOneServer()->withoutOverlapping()->runInBackground();
            }
        });

        $this->registerRoutes();

        if ($this->app->bound(TenancyManager::class)) {
            $this->app->make(TenancyIntegration::class)->boot();
        }
        $events->listen(ClientMetadataValidated::class, function (ClientMetadataValidated $event): void {
            $this->app->make(ValidateClientMetadata::class)->handle($event);
        });
        $events->listen(PasswordConfirmed::class, function (PasswordConfirmed $event): void {
            $this->app->make(RecordPasswordConfirmation::class)->handle($event);
        });
        $events->listen([Login::class, Logout::class, CurrentDeviceLogout::class, OtherDeviceLogout::class], function (Login|Logout|CurrentDeviceLogout|OtherDeviceLogout $event): void {
            $this->app->make(ManageBrowserSessions::class)->handle($event);
        });
        $events->listen(AuthorizationRequestValidated::class, function (AuthorizationRequestValidated $event): void {
            $this->app->make(ValidateAuthorizationRequest::class)->handle($event);
        });
        $events->listen(AuthorizationUserResolved::class, function (AuthorizationUserResolved $event): void {
            $this->app->make(CaptureAuthorizationIdentity::class)->handle($event);
        });
        $events->listen(AuthorizationApproved::class, function (AuthorizationApproved $event): void {
            $this->app->make(ApproveAuthorizationIdentity::class)->handle($event);
        });

        $this->app->booted(function (): void {
            $this->validateModels();
            Passport::deviceCodeModel()::creating(static function (PassportDeviceCode $code): void {
                $audience = TokenIssuance::current()?->publicClientId;
                if ($audience !== null && in_array('openid', $code->scopes, true)) {
                    $code->setAttribute('oidc', ['aud' => $audience]);
                }
            });
            Passport::inheritGrantAttributes(array_values(array_unique([...Passport::$inheritedGrantAttributes, 'oidc'])));
            Passport::tokensCan(array_replace([
                'openid' => 'Sign you in',
                'profile' => 'Read your profile',
                'email' => 'Read your email address',
                'address' => 'Read your address',
                'phone' => 'Read your phone number',
                'offline_access' => 'Access your account while you are away',
            ], Passport::$scopes));
            $this->configureTokenResponse();
        });

        if ($this->app->runningInConsole()) {
            $this->commands([PruneCommand::class]);
            $this->publishes([__DIR__ . '/../config/oidc.php' => config_path('oidc.php')], 'oidc-config');
            $this->publishesMigrations([__DIR__ . '/../database/migrations' => database_path('migrations')], 'oidc-migrations');
        }
    }

    /**
     * Register protocol routes independently of Passport's OAuth endpoint prefix.
     */
    protected function registerRoutes(): void
    {
        if (! Oidc::$registersRoutes) {
            return;
        }

        Oidc::routes();
    }

    /**
     * Compose identity issuance with the application's response and refresh policies.
     */
    protected function configureTokenResponse(): void
    {
        if (Passport::$authorizationServerResponseType === null) {
            Passport::useAuthorizationServerResponseType($this->app->make(IdTokenResponse::class));
        } elseif (! Passport::$authorizationServerResponseType instanceof IdTokenResponse) {
            throw new InvalidArgumentException('The OIDC authorization response must extend IdTokenResponse.');
        }

        $previous = Passport::$issueRefreshTokensCallback;
        Passport::issueRefreshTokensUsing(static function (PassportToken $token) use ($previous): bool {
            if ($previous !== null && ! $previous($token)) {
                return false;
            }

            $identity = $token->getAttribute('oidc');

            return $identity === null || ($identity['offline_access'] ?? false);
        });
    }

    /**
     * Supply models only where the application has retained Passport's defaults.
     */
    protected function registerModels(): void
    {
        if (Passport::clientModel() === PassportClient::class) {
            Passport::useClientModel(Client::class);
        }

        if (Passport::authCodeModel() === PassportAuthCode::class) {
            Passport::useAuthCodeModel(AuthCode::class);
        }

        if (Passport::deviceCodeModel() === PassportDeviceCode::class) {
            Passport::useDeviceCodeModel(DeviceCode::class);
        }

        if (Passport::tokenModel() === PassportToken::class) {
            Passport::useTokenModel(Token::class);
        }

        if (Passport::refreshTokenModel() === PassportRefreshToken::class) {
            Passport::useRefreshTokenModel(RefreshToken::class);
        }

        if (Passport::refreshTokenFamilyModel() === PassportRefreshTokenFamily::class) {
            Passport::useRefreshTokenFamilyModel(RefreshTokenFamily::class);
        }
    }

    /**
     * Fail at initialization when custom models cannot persist identity context atomically.
     */
    protected function validateModels(): void
    {
        $models = [Passport::authCode(), Passport::deviceCode(), Passport::token(), Passport::refreshToken(), Passport::refreshTokenFamily()];

        foreach ($models as $model) {
            if (! in_array(HasOidcContext::class, class_uses_recursive($model), true)) {
                throw new InvalidArgumentException($model::class . ' must use HasOidcContext to persist identity authorization.');
            }
        }

        if (! in_array(HasOidcClientMetadata::class, class_uses_recursive(Passport::clientModel()), true)) {
            throw new InvalidArgumentException(Passport::clientModel() . ' must use HasOidcClientMetadata.');
        }

        $defaultConnection = $this->app->make(Repository::class)->string('database.default');

        if ((Oidc::clientSession()->getConnectionName() ?? $defaultConnection) !== (Passport::token()->getConnectionName() ?? $defaultConnection)) {
            throw new InvalidArgumentException('OIDC client sessions must use the same database connection as Passport credentials.');
        }
    }
}
