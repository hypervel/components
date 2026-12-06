<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Testing\LazilyRefreshDatabase;
use Hypervel\Oidc\Client;
use Hypervel\Oidc\ConfigOidcSettingsResolver;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Oidc\Listeners\ValidateClientMetadata;
use Hypervel\Passport\ClientMetadataValidator;
use Hypervel\Passport\Events\ClientMetadataValidated;
use Hypervel\Passport\Exceptions\InvalidClientMetadataException;
use Hypervel\Passport\Passport;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Passport\RemoteDocumentFetcher;
use Hypervel\Support\Arr;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;

use function dirname;
use function str_repeat;

class ClientMetadataTest extends TestCase
{
    use VerifiesDoubles;
    use LazilyRefreshDatabase;

    /**
     * Exercise complete-document persistence with the actual client columns.
     */
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom([
            dirname((new ReflectionClass(Passport::class))->getFileName(), 2) . '/database/migrations',
            __DIR__ . '/../../src/oidc/database/migrations',
        ]);
    }

    /**
     * Register the actual native metadata validator.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [PassportServiceProvider::class];
    }

    /**
     * Configure the identity listener and a stable pairwise secret.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('oidc', require __DIR__ . '/../../src/oidc/config/oidc.php');
        $app->make('config')->set('oidc.pairwise_secret', str_repeat('s', 32));
        $app->bind(OidcSettingsResolver::class, ConfigOidcSettingsResolver::class);
        $app->make(Dispatcher::class)->listen(ClientMetadataValidated::class, ValidateClientMetadata::class);
    }

    public function testIdentityMetadataRoundTripsThroughModelCasts(): void
    {
        $metadata = $this->validate([
            'post_logout_redirect_uris' => ['https://app.example/signed-out'],
            'backchannel_logout_uri' => 'https://app.example/logout?realm=main',
            'backchannel_logout_session_required' => true,
            'require_auth_time' => true,
            'default_max_age' => 0,
            'default_acr_values' => ['urn:example:mfa', 'urn:example:password', 'urn:example:mfa'],
            'unknown_extension' => 'ignored',
            'frontchannel_logout_uri' => 'https://app.example/front-logout',
            'frontchannel_logout_session_required' => true,
            'request_uris' => ['https://app.example/request.jwt'],
        ]);
        $client = new Client($metadata);
        $client->setConnection('testing');
        $restored = $client->newFromBuilder($client->getAttributes());

        $this->assertSame('public', $restored->subject_type);
        $this->assertSame('RS256', $restored->id_token_signed_response_alg);
        $this->assertSame(['https://app.example/signed-out'], $restored->post_logout_redirect_uris);
        $this->assertSame('https://app.example/logout?realm=main', $restored->backchannel_logout_uri);
        $this->assertTrue($restored->backchannel_logout_session_required);
        $this->assertTrue($restored->require_auth_time);
        $this->assertSame(0, $restored->default_max_age);
        $this->assertSame(['urn:example:mfa', 'urn:example:password', 'urn:example:mfa'], $restored->default_acr_values);
        $this->assertArrayNotHasKey('unknown_extension', $metadata);
        $this->assertArrayNotHasKey('frontchannel_logout_uri', $metadata);
        $this->assertArrayNotHasKey('frontchannel_logout_session_required', $metadata);
        $this->assertArrayNotHasKey('request_uris', $metadata);
    }

    public function testCompleteMetadataUpdatesClearRemovedIdentitySettings(): void
    {
        $client = new Client([
            'name' => 'App', 'revoked' => false,
            'redirect_uris' => ['https://app.example/callback'], 'grant_types' => ['authorization_code'],
            'sector_identifier_uri' => 'https://sector.example/uris.json',
            'post_logout_redirect_uris' => ['https://app.example/signed-out'],
            'backchannel_logout_uri' => 'https://app.example/logout',
            'default_max_age' => 300, 'default_acr_values' => ['urn:example:mfa'],
        ]);
        $client->save();
        $metadata = $this->app->make(ClientMetadataValidator::class)->validate([
            'redirect_uris' => ['https://app.example/callback'],
            'token_endpoint_auth_method' => 'none',
        ], $client);
        $client->forceFill(Arr::except($metadata, ['client_name', 'scope', 'response_types']))->save();
        $client->refresh();

        foreach (['sector_identifier_uri', 'post_logout_redirect_uris', 'backchannel_logout_uri', 'default_max_age', 'default_acr_values'] as $name) {
            $this->assertNull($client->getAttribute($name));
        }
    }

    #[TestWith([null, InvalidClientMetadataException::class, 'Pairwise subjects are not configured'])]
    #[TestWith(['short', InvalidArgumentException::class, 'secret of at least 32 bytes'])]
    public function testPairwiseRegistrationRequiresAConfiguredSecret(?string $secret, string $exception, string $message): void
    {
        config(['oidc.pairwise_secret' => $secret]);
        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        $this->validate(['subject_type' => 'pairwise']);
    }

    #[TestWith(['post_logout_redirect_uris', ['javascript:alert(1)']])]
    #[TestWith(['post_logout_redirect_uris', ['https://app.example/#fragment']])]
    #[TestWith(['post_logout_redirect_uris', [['nested']]])]
    #[TestWith(['backchannel_logout_uri', 'https://app.example/logout#fragment'])]
    #[TestWith(['backchannel_logout_uri', 'http://app.example/logout'])]
    #[TestWith(['default_max_age', '300'])]
    #[TestWith(['default_max_age', -1])]
    #[TestWith(['default_acr_values', [false]])]
    #[TestWith(['id_token_signed_response_alg', 'none'])]
    #[TestWith(['userinfo_signed_response_alg', 'RS256'])]
    #[TestWith(['request_object_signing_alg', 'RS256'])]
    public function testRejectsInvalidOrUnsupportedIdentityMetadata(string $name, mixed $value): void
    {
        $this->expectException(InvalidClientMetadataException::class);
        $this->validate([$name => $value]);
    }

    public function testNativePostLogoutCallbacksReuseTheRegisteredApplicationType(): void
    {
        $metadata = $this->validate([
            'application_type' => 'native',
            'redirect_uris' => ['com.example.app:/callback'],
            'post_logout_redirect_uris' => ['com.example.app:/signed-out'],
        ]);
        $this->assertSame(['com.example.app:/signed-out'], $metadata['post_logout_redirect_uris']);
    }

    #[TestWith([['https://first.example/callback', 'https://second.example/callback'], true])]
    #[TestWith([['https://first.example/callback'], false])]
    #[TestWith([['redirects' => ['https://first.example/callback', 'https://second.example/callback']], false])]
    public function testSectorDocumentMustListEveryExactRedirect(array $document, bool $valid): void
    {
        $documents = Double::for(RemoteDocumentFetcher::class)->strict();
        $documents->expects('fetch')->with('https://sector.example/uris.json')->returns($document);
        $this->app->instance(RemoteDocumentFetcher::class, $documents);

        if (! $valid) {
            $this->expectException(InvalidClientMetadataException::class);
        }

        $metadata = $this->validate([
            'subject_type' => 'pairwise',
            'sector_identifier_uri' => 'https://sector.example/uris.json',
            'redirect_uris' => ['https://first.example/callback', 'https://second.example/callback'],
        ]);
        $this->assertSame('pairwise', $metadata['subject_type']);
    }

    /**
     * Validate a complete ordinary public code client with the supplied identity metadata.
     */
    protected function validate(array $metadata): array
    {
        return $this->app->make(ClientMetadataValidator::class)->validate($metadata + [
            'client_name' => 'App',
            'redirect_uris' => ['https://app.example/callback'],
            'token_endpoint_auth_method' => 'none',
        ]);
    }
}
