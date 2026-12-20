<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mcp\Unit\Server;

use Closure;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Http\Request;
use Hypervel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Hypervel\Mcp\Server\Registrar;
use Hypervel\Passport\Client;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Database\Factories\SigningKeyFactory;
use Hypervel\Passport\Passport;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Passport\ProtectedResource;
use Hypervel\Passport\ServerFactory;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Routing\Route as RoutingRoute;
use Hypervel\Routing\RouteCollection;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\URL;
use Hypervel\Support\Str;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Tests\Mcp\Fixtures\CustomPassportClient;
use Hypervel\Tests\Mcp\Fixtures\ExampleServer;
use Hypervel\Tests\Mcp\Fixtures\PassportClient;
use Hypervel\Tests\Mcp\Fixtures\PassportClientRepository;
use Hypervel\Tests\Mcp\Fixtures\PassportClientWithDefaultScopes;
use Hypervel\Tests\Mcp\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\HttpFoundation\Response;

use function array_keys;
use function array_map;
use function count;
use function range;
use function str_repeat;

class RegistrarTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Load Passport's registration limiter and client services.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [...parent::getPackageProviders($app), PassportServiceProvider::class];
    }

    /**
     * Configure isolated client storage.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $app->make('config')->set('database.default', 'clients');
        $app->make('config')->set('database.connections.clients', ['driver' => 'sqlite', 'database' => ':memory:']);
        $app->make('config')->set('passport.connection', 'clients');
        $app->make('config')->set('passport.issuer', 'https://localhost');
        $keys = (new SigningKeyFactory)->definition();
        $app->make('config')->set('passport.private_key', $keys['private_key']);
        $app->make('config')->set('passport.public_key', $keys['public_key']);
    }

    /**
     * Configure request-scoped defaults for parameterized registration routes.
     */
    protected function withRegistrationContext(Application $app): void
    {
        $app->make('config')->set('passport.middleware', [RegistrationContextMiddleware::class]);
    }

    /**
     * Use the test client model and repository.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Passport::useClientModel(PassportClient::class);
        $this->app->instance(ClientRepository::class, new PassportClientRepository);
    }

    /**
     * Provide real client storage for registration requests.
     */
    protected function setUpInCoroutine(): void
    {
        $this->createOauthClientsTable();
    }

    /**
     * Create the client columns used by the current registration case.
     */
    private function createOauthClientsTable(
        ?string $scopesDefault = null,
        array $metadataColumns = [],
        bool $withGrantTypesColumn = true,
        bool $withRegistrationIdColumn = true,
    ): void {
        $model = Passport::client();
        $schema = $model->getConnection()->getSchemaBuilder();

        $schema->dropIfExists($model->getTable());
        $schema->create($model->getTable(), function (Blueprint $table) use ($scopesDefault, $metadataColumns, $withGrantTypesColumn, $withRegistrationIdColumn): void {
            $table->string('id')->primary();

            if ($withRegistrationIdColumn) {
                $table->uuid('registration_id')->nullable()->unique();
            }

            $table->string('name');
            $table->string('secret')->nullable();
            $table->string('provider')->nullable();
            $table->nullableMorphs('owner');
            $table->boolean('third_party')->default(false);
            $table->string('token_endpoint_auth_method')->nullable();
            $table->boolean('revoked')->default(false);

            if ($withGrantTypesColumn) {
                $table->jsonb('grant_types');
            }

            $table->jsonb('redirect_uris');

            foreach ($metadataColumns as $column) {
                $table->text($column)->nullable();
            }

            if ($scopesDefault !== null) {
                $table->jsonb('scopes')->default($scopesDefault);
            } else {
                $table->jsonb('scopes')->nullable();
            }
        });
    }

    /**
     * Create a ClientRepository subclass that records stateless registrations.
     */
    private function statelessClientRepository(): ClientRepository
    {
        return new class extends ClientRepository {
            /** @var list<array{name: string, redirect_uris: array<int, string>, attributes: array<string, mixed>}> */
            public array $calls = [];

            /**
             * Record the stateless client payload and return a predictable identifier.
             *
             * @param array<int, string> $redirectUris
             * @param array<string, mixed> $attributes
             */
            public function createStatelessAuthorizationCodeGrantClient(string $name, array $redirectUris, array $attributes = []): string
            {
                $this->calls[] = ['name' => $name, 'redirect_uris' => $redirectUris, 'attributes' => $attributes];

                return 'sc_' . count($this->calls);
            }
        };
    }

    /**
     * Prepare stateless registration with the requested schema and model options.
     *
     * @param list<string> $metadataColumns
     * @param class-string<Client> $clientModel
     */
    private function prepareStatelessRegistration(
        array $metadataColumns = ['logo_uri', 'client_uri'],
        string $clientModel = PassportClient::class,
        ?string $scopesDefault = null,
        bool $withGrantTypesColumn = true,
        bool $withRegistrationIdColumn = true,
    ): ClientRepository {
        Passport::useClientModel($clientModel);
        $this->createOauthClientsTable($scopesDefault, $metadataColumns, $withGrantTypesColumn, $withRegistrationIdColumn);

        $repository = $this->statelessClientRepository();
        app()->instance(ClientRepository::class, $repository);
        (new Registrar)->oauthRoutes();

        return $repository;
    }

    /**
     * Create a repository that stores the test client model.
     */
    private function databaseClientRepository(?array $initialScopes = null): object
    {
        return new class($initialScopes) {
            public Model $client;

            /**
             * Set the scopes supplied at client creation.
             */
            public function __construct(protected ?array $initialScopes = null)
            {
            }

            /**
             * Store the client with the supplied scopes.
             */
            public function createAuthorizationCodeGrantClient(string $name, array $redirectUris, bool $confidential = true, ?Authenticatable $user = null, bool $enableDeviceFlow = false): Model
            {
                $client = Passport::client()->forceFill([
                    'id' => 'test-client-id',
                    'name' => $name,
                    'grant_types' => ['authorization_code'],
                    'redirect_uris' => $redirectUris,
                    ...($this->initialScopes === null ? [] : ['scopes' => $this->initialScopes]),
                ]);
                $client->save();
                $client->plainSecret = $confidential ? 'test-secret' : null;

                return $this->client = $client;
            }
        };
    }

    /**
     * Prepare registration with the requested metadata columns.
     */
    private function prepareOauthRegistration(array $metadataColumns = ['logo_uri', 'client_uri'], string $clientModel = PassportClient::class): object
    {
        Passport::useClientModel($clientModel);
        $this->createOauthClientsTable(metadataColumns: $metadataColumns);

        $repository = $this->databaseClientRepository();
        app()->instance(ClientRepository::class, $repository);
        (new Registrar)->oauthRoutes();

        return $repository;
    }

    public function testRegistersALocalServerAndRetrievesIt(): void
    {
        $registrar = new Registrar;

        $registrar->local('test-server', ExampleServer::class);

        $server = $registrar->getLocalServer('test-server');

        $this->assertIsCallable($server);
    }

    public function testReturnsNullForNonExistentLocalServer(): void
    {
        $registrar = new Registrar;

        $server = $registrar->getLocalServer('non-existent');

        $this->assertNull($server);
    }

    public function testRegistersAWebServerAndRetrievesIt(): void
    {
        $registrar = new Registrar;

        $route = $registrar->web('/api/mcp', ExampleServer::class);

        $webServer = $registrar->getWebServer('api/mcp');

        $this->assertInstanceOf(RoutingRoute::class, $webServer);
        $this->assertSame($route, $webServer);
    }

    public function testReturnsNullForNonExistentWebServer(): void
    {
        $registrar = new Registrar;

        $server = $registrar->getWebServer('non-existent');

        $this->assertNull($server);
    }

    public function testReturnsAllRegisteredServers(): void
    {
        $registrar = new Registrar;

        $registrar->local('local-server', ExampleServer::class);
        $registrar->web('/web/mcp', ExampleServer::class);

        $servers = $registrar->servers();

        $this->assertCount(2, $servers);
        $this->assertArrayHasKey('local-server', $servers);
        $this->assertArrayHasKey('web/mcp', $servers);
    }

    public function testRegistersOauthRoutes(): void
    {
        $registrar = new Registrar;

        $registrar->oauthRoutes();

        // Get the registered routes
        $routes = Route::getRoutes();
        $hasProtectedResource = false;
        $hasRegisterRoute = false;

        foreach ($routes as $route) {
            if ($route->getName() === 'mcp.oauth.protected-resource') {
                $hasProtectedResource = true;
            }

            if ($route->getName() === 'passport.clients.register') {
                $hasRegisterRoute = true;
            }
        }

        $this->assertTrue($hasProtectedResource);
        $this->assertTrue($hasRegisterRoute);
    }

    public function testRegistersOauthRoutesWithCustomPrefix(): void
    {
        $registrar = new Registrar;

        $registrar->oauthRoutes('custom-oauth');

        // Get the registered routes
        $routes = Route::getRoutes();
        $hasProtectedResource = false;
        $hasRegisterRoute = false;

        foreach ($routes as $route) {
            if ($route->getName() === 'mcp.oauth.protected-resource') {
                $hasProtectedResource = true;
            }

            if ($route->getName() === 'passport.clients.register' && $route->uri() === 'custom-oauth/register') {
                $hasRegisterRoute = true;
            }
        }

        $this->assertTrue($hasProtectedResource);
        $this->assertTrue($hasRegisterRoute);
    }

    // REMOVED: MCP authorization-server route preservation; Passport owns that discovery endpoint.

    public function testDoesNotOverrideAnExistingExactOauthProtectedResourceRoute(): void
    {
        Route::get('/.well-known/oauth-protected-resource', fn () => response()->json(['existing' => true]));

        $registrar = new Registrar;
        $registrar->oauthRoutes();

        $response = $this->getJson('/.well-known/oauth-protected-resource');

        $response->assertStatus(200);
        $response->assertJson(['existing' => true]);

        $nestedResponse = $this->getJson('/.well-known/oauth-protected-resource/mcp/weather');

        $nestedResponse->assertStatus(200);
        $nestedResponse->assertJson([
            'resource' => url('/mcp/weather'),
            'authorization_servers' => ['https://localhost'],
            'scopes_supported' => ['mcp:use'],
        ]);
    }

    #[TestWith([null])]
    #[TestWith(['b.example.com'])]
    public function testExistingDiscoveryOnAnotherDomainDoesNotSuppressTheCurrentGroup(?string $domain): void
    {
        Route::domain('a.example.com')->get('/api/.well-known/oauth-protected-resource', fn () => ['existing' => true]);
        Route::group(['domain' => $domain, 'prefix' => 'api'], function (): void {
            (new Registrar)->oauthRoutes();
        });

        $this->getJson('http://a.example.com/api/.well-known/oauth-protected-resource')
            ->assertOk()->assertJsonPath('existing', true);
        $this->getJson('http://b.example.com/api/.well-known/oauth-protected-resource')
            ->assertOk()->assertJsonPath('resource', 'http://b.example.com');
    }

    public function testAuthorizationMetadataIsUnavailableWithoutPassportRoutes(): void
    {
        Route::setRoutes(new RouteCollection);
        config(['mcp.authorization_server' => 'https://auth.example.com']);
        $servers = Double::for(ServerFactory::class)->strict();
        $servers->expects('settings')->never();
        $this->app->instance(ServerFactory::class, $servers);
        (new Registrar)->oauthRoutes(registration: false);

        $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
        $this->getJson('/.well-known/oauth-authorization-server/mcp/server')->assertNotFound();
        $this->getJson('/.well-known/oauth-protected-resource/mcp/server')
            ->assertOk()->assertJsonPath('authorization_servers', ['https://auth.example.com']);
    }

    public function testResolvesTheNestedProtectedResourcePathWhenARouteParameterPrecedesIt(): void
    {
        Route::group(['domain' => '{account}.example.com'], function (): void {
            (new Registrar)->oauthRoutes();
        });

        $response = $this->getJson('http://tenant.example.com/.well-known/oauth-protected-resource/mcp/server');

        $response->assertStatus(200);
        $response->assertJson([
            'resource' => 'http://tenant.example.com/mcp/server',
        ]);
    }

    public function testAddsMcpScopeWhenPassportIsAvailable(): void
    {
        $registrar = new Registrar;

        // Clear any existing scopes
        Passport::$scopes = [];

        $registrar->oauthRoutes();

        $this->assertArrayHasKey('mcp:use', Passport::$scopes);
        $this->assertSame('Use MCP server', Passport::$scopes['mcp:use']);
    }

    public function testDoesNotDuplicateMcpScopeIfAlreadyExists(): void
    {
        $registrar = new Registrar;

        // Set existing scope
        Passport::$scopes = ['mcp:use' => 'Existing MCP scope'];

        $registrar->oauthRoutes();

        // Should not overwrite existing scope
        $this->assertSame('Existing MCP scope', Passport::$scopes['mcp:use']);
    }

    public function testHandlesOauthRegistrationEndpoint(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => ['http://localhost:3000/callback'],
            'third_party' => false,
        ]);

        $response->assertStatus(201)->assertHeader('Cache-Control', 'no-store, private');
        $response->assertJson([
            'client_id' => 'test-client-id',
            'client_name' => 'Test Client',
            'grant_types' => ['authorization_code'],
            'response_types' => ['code'],
            'redirect_uris' => ['http://localhost:3000/callback'],
            'scope' => 'mcp:use',
            'token_endpoint_auth_method' => 'none',
        ]);

        $client = Passport::client()->findOrFail('test-client-id');
        $this->assertTrue($client->third_party);
        $this->assertFalse($client->firstParty());
    }

    #[TestWith(['third_party'])]
    #[TestWith(['scopes'])]
    #[TestWith(['logo_uri'])]
    public function testRollsBackRegistrationWhenAnObserverCancelsSaving(string $attribute): void
    {
        $this->createOauthClientsTable(scopesDefault: '[]', metadataColumns: ['logo_uri']);
        PassportClient::updating(fn (PassportClient $client): bool => ! $client->isDirty($attribute));
        (new Registrar)->oauthRoutes();

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['https://example.com/callback'],
            'logo_uri' => 'https://example.com/logo.png',
        ])->assertStatus(500)->assertJsonPath('error', 'server_error')->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame(0, Passport::client()->newQuery()->count());
    }

    public function testRegistrationHonorsTheApplicationPassportRateLimit(): void
    {
        $this->app->make(RateLimiter::class)->for('passport', fn (): Limit => Limit::perMinute(1));
        (new Registrar)->oauthRoutes();

        $registration = ['redirect_uris' => ['https://example.com/callback']];

        $this->postJson('/oauth/register', $registration)->assertCreated();
        $this->postJson('/oauth/register', $registration)->assertTooManyRequests();
    }

    public function testRegistrationCancellationIsNotConvertedToAServerError(): void
    {
        $exception = new CanceledException('Registration canceled.');
        $repository = Double::for(ClientRepository::class)->strict();
        $repository->expects('createAuthorizationCodeGrantClient')->throws($exception);
        $this->app->instance(ClientRepository::class, $repository);

        try {
            (new OAuthRegisterController)(Request::create('/oauth/register', 'POST', [
                'redirect_uris' => ['https://example.com/callback'],
            ]));
            $this->fail('Registration must propagate cancellation.');
        } catch (CanceledException $caught) {
            $this->assertSame($exception, $caught);
        }
    }

    public function testIgnoresRegistrationMetadataWhenTheClientTableHasNoMetadataColumns(): void
    {
        (new Registrar)->oauthRoutes();

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
            'logo_uri' => 'https://example.com/logo.png',
            'client_uri' => 'https://example.com',
        ])->assertCreated()->assertJsonMissingPath('logo_uri')->assertJsonMissingPath('client_uri');
    }

    #[DataProvider('registrationMetadata')]
    public function testPersistsAndReturnsSupportedRegistrationMetadata(array $expected): void
    {
        config()->set('passport.connection', 'clients');
        $repository = $this->prepareOauthRegistration(metadataColumns: array_keys($expected));

        $response = $this->postJson('/oauth/register', [
            'redirect_uris' => ['https://example.com/callback'],
            'logo_uri' => 'https://example.com/logo.png',
            'client_uri' => 'http://example.com',
        ])->assertCreated();

        $this->assertSame($expected, $response->collect()->only(['logo_uri', 'client_uri'])->all());
        $this->assertSame($expected, $repository->client->fresh()->only(array_keys($expected)));
    }

    /**
     * Return supported registration metadata combinations.
     */
    public static function registrationMetadata(): array
    {
        return [
            'both columns' => [['logo_uri' => 'https://example.com/logo.png', 'client_uri' => 'http://example.com']],
            'logo only' => [['logo_uri' => 'https://example.com/logo.png']],
            'website only' => [['client_uri' => 'http://example.com']],
            'neither column' => [[]],
        ];
    }

    #[DataProvider('missingMetadata')]
    public function testOmitsMissingOrNullRegistrationMetadataFromTheResponse(array $metadata): void
    {
        $repository = $this->prepareOauthRegistration();

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['https://example.com/callback'],
            ...$metadata,
        ])->assertCreated()->assertJsonMissingPath('logo_uri')->assertJsonMissingPath('client_uri');

        $this->assertSame(['logo_uri' => null, 'client_uri' => null], $repository->client->fresh()->only(['logo_uri', 'client_uri']));
    }

    /**
     * Return omitted and null metadata.
     */
    public static function missingMetadata(): array
    {
        return [
            'omitted' => [[]],
            'null' => [['logo_uri' => null, 'client_uri' => null]],
        ];
    }

    #[DataProvider('invalidMetadata')]
    public function testRejectsInvalidRegistrationMetadataBeforeCreatingAClient(string $attribute, mixed $value): void
    {
        $this->prepareOauthRegistration();

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['https://example.com/callback'],
            $attribute => $value,
        ])->assertBadRequest()->assertJson(['error' => 'invalid_client_metadata']);

        $this->assertDatabaseCount('oauth_clients', 0);
    }

    /**
     * Return invalid values for each metadata field.
     */
    public static function invalidMetadata(): iterable
    {
        foreach (['logo_uri', 'client_uri'] as $attribute) {
            foreach ([
                'invalid URL' => 'not-a-url',
                'unsupported scheme' => 'ftp://example.com/logo.png',
                'non-string' => ['https://example.com'],
                'too long' => 'https://example.com/' . str_repeat('a', 2030),
            ] as $case => $value) {
                yield $attribute . ' ' . $case => [$attribute, $value];
            }
        }
    }

    #[TestWith([[42, 'https://example.com/callback']])]
    #[TestWith([['https://example.com/callback', 42]])]
    public function testRejectsNonStringRedirectUrisBeforeCreatingAClient(array $redirects): void
    {
        $this->prepareOauthRegistration();

        $this->postJson('/oauth/register', [
            'redirect_uris' => $redirects,
        ])->assertBadRequest()->assertJson(['error' => 'invalid_redirect_uri']);

        $this->assertDatabaseCount('oauth_clients', 0);
    }

    #[DataProvider('oversizedRedirectUris')]
    public function testRejectsTooManyOrTooLongRedirectUrisBeforeCreatingAClient(array $redirectUris): void
    {
        $this->prepareOauthRegistration();

        $this->postJson('/oauth/register', [
            'redirect_uris' => $redirectUris,
        ])->assertBadRequest()->assertJson(['error' => 'invalid_redirect_uri']);

        $this->assertDatabaseCount('oauth_clients', 0);
    }

    /**
     * Provide redirect lists that exceed registration limits.
     */
    public static function oversizedRedirectUris(): array
    {
        return [
            'too many' => [array_map(fn (int $index): string => "https://example.com/callback/{$index}", range(1, 11))],
            'too long' => [['https://example.com/' . str_repeat('a', 1005)]],
        ];
    }

    public function testAcceptsUpToTenRedirectUris(): void
    {
        $this->prepareOauthRegistration();

        $this->postJson('/oauth/register', [
            'redirect_uris' => array_map(fn (int $index): string => "https://example.com/callback/{$index}", range(1, 10)),
        ])->assertCreated();
    }

    public function testKeepsRedirectErrorsAheadOfMetadataErrors(): void
    {
        $this->prepareOauthRegistration();

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['not-a-url'],
            'logo_uri' => 'not-a-url',
        ])->assertBadRequest()->assertExactJson([
            'error' => 'invalid_redirect_uri',
            'error_description' => 'redirect_uris.0 is not a valid URL.',
        ]);
    }

    public function testDescribesTheRedirectErrorWhenAnEarlierRuleAlsoFails(): void
    {
        $this->prepareOauthRegistration();

        $this->postJson('/oauth/register', [
            'client_name' => 123,
            'redirect_uris' => ['not-a-url'],
        ])->assertBadRequest()->assertExactJson([
            'error' => 'invalid_redirect_uri',
            'error_description' => 'redirect_uris.0 is not a valid URL.',
        ]);
    }

    #[DataProvider('authorizeMetadata')]
    public function testRendersClientMetadataOnTheAuthorizeView(array $metadataColumns, array $attributes, array $expected, array $missing, string $redirectUri = 'https://callback.example/return', string $display = 'callback.example'): void
    {
        $this->withoutVite();
        $this->prepareOauthRegistration(metadataColumns: $metadataColumns);
        Route::post('oauth/authorize', fn (): null => null)->name('passport.authorizations.approve');
        Route::delete('oauth/authorize', fn (): null => null)->name('passport.authorizations.deny');
        Model::preventAccessingMissingAttributes();

        $client = Passport::client()->forceFill(['id' => 'client-id', 'name' => 'Example', 'grant_types' => [], 'redirect_uris' => [], ...$attributes]);
        $client->save();

        $html = view('mcp::authorize', [
            'client' => $client->fresh(),
            'user' => (object) ['email' => 'user@example.com'],
            'scopes' => [],
            'resources' => [new ProtectedResource('https://api.example/<resource>', '<Resource>')],
            'redirectUri' => $redirectUri,
            'authToken' => 'token',
            'appearance' => 'light',
        ])->render();

        Model::preventAccessingMissingAttributes(false);

        $this->assertStringContainsString($display, $html);
        $this->assertStringContainsString('&lt;Resource&gt; (https://api.example/&lt;resource&gt;)', $html);
        $this->assertStringNotContainsString('window.close', $html);
        $this->assertStringNotContainsString('name="state"', $html);
        $this->assertStringNotContainsString('name="client_id"', $html);

        foreach ($expected as $fragment) {
            $this->assertStringContainsString($fragment, $html);
        }

        foreach ($missing as $fragment) {
            $this->assertStringNotContainsString($fragment, $html);
        }
    }

    /**
     * Return authorization view metadata cases.
     */
    public static function authorizeMetadata(): array
    {
        return [
            'with metadata' => [
                ['logo_uri', 'client_uri'],
                ['logo_uri' => 'https://example.com/logo.png', 'client_uri' => 'https://example.com'],
                ['<img src="https://example.com/logo.png"', '<a href="https://example.com"'],
                ['h-12 w-12 text-primary'],
            ],
            'without columns' => [
                [],
                [],
                ['h-12 w-12 text-primary'],
                ['<img', '<a href='],
            ],
            'native callback' => [
                [], [], [], [], 'cursor://client.example/callback?label=<x>', 'cursor://client.example/callback?label=&lt;x&gt;',
            ],
        ];
    }

    public function testReturnsMetadataTransformedByACustomClientModel(): void
    {
        $repository = $this->prepareOauthRegistration(clientModel: CustomPassportClient::class);

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['https://example.com/callback'],
            'logo_uri' => 'https://example.com/LOGO.png',
        ])->assertCreated()->assertJsonPath('logo_uri', 'https://example.com/logo.png');

        $this->assertSame('https://example.com/logo.png', $repository->client->fresh()->logo_uri);
    }

    public function testPersistsTheAdvertisedMcpScopeWhenPassportClientsAreScopeRestrictedByDefault(): void
    {
        $this->createOauthClientsTable(scopesDefault: '[]');
        $clientRepository = $this->databaseClientRepository();
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        $this->app->instance(ClientRepository::class, $clientRepository);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => ['http://localhost:3000/callback'],
        ]);

        $response->assertStatus(201);
        $response->assertJson(['scope' => 'mcp:use']);

        $this->assertSame(['mcp:use'], $clientRepository->client->fresh()?->scopes);
    }

    public function testPreservesCustomScopesAndRemovesDuplicatesAndProvisioningAuthorityWhenAddingTheMcpScope(): void
    {
        $this->createOauthClientsTable();
        $clientRepository = $this->databaseClientRepository(initialScopes: ['*', 'custom:scope', 'passport:register', 'custom:scope']);
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        $this->app->instance(ClientRepository::class, $clientRepository);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => ['http://localhost:3000/callback'],
        ]);

        $response->assertStatus(201);

        $response->assertJsonPath('scope', 'custom:scope mcp:use');
        $this->assertSame(['custom:scope', 'mcp:use'], $clientRepository->client->fresh()?->scopes);
    }

    public function testDoesNotDuplicateTheMcpScopeWhenItWasAlreadyGrantedAtCreation(): void
    {
        $this->createOauthClientsTable();
        $clientRepository = $this->databaseClientRepository(initialScopes: ['mcp:use']);
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        $this->app->instance(ClientRepository::class, $clientRepository);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => ['http://localhost:3000/callback'],
        ]);

        $response->assertStatus(201);

        $this->assertSame(['mcp:use'], $clientRepository->client->fresh()?->scopes);
    }

    public function testAppliesTheAnonymousScopeAllowanceWhenTheScopesValueIsNull(): void
    {
        config(['passport.registration.scopes' => ['read']]);
        $this->createOauthClientsTable();
        $clientRepository = $this->databaseClientRepository();
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        $this->app->instance(ClientRepository::class, $clientRepository);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => ['http://localhost:3000/callback'],
        ]);

        $response->assertStatus(201);
        $response->assertJson(['scope' => 'read mcp:use']);

        $this->assertSame(['read', 'mcp:use'], $clientRepository->client->fresh()?->scopes);
    }

    // REMOVED: Missing scopes-column registration; explicit client ceilings require the current Passport schema.

    #[TestWith([null])]
    #[TestWith([[]])]
    public function testCustomScopePoliciesReturnTheirEffectiveCeiling(?array $scopes): void
    {
        $repository = $this->prepareStatelessRegistration();
        $this->app->instance(OAuthRegisterController::class, new class($scopes) extends OAuthRegisterController {
            /**
             * Set the application's deliberate scope policy.
             */
            public function __construct(private ?array $scopes)
            {
            }

            /**
             * Apply the application's replacement policy.
             */
            protected function grantMcpScope(Client $client): void
            {
                $client->forceFill(['scopes' => $this->scopes])->save();
            }
        });
        $response = $this->postJson('/oauth/register', ['redirect_uris' => ['https://client.example/callback']])->assertCreated();

        if ($scopes === null) {
            $response->assertJsonMissingPath('scope');
        } else {
            $response->assertJsonPath('scope', '');
        }

        $this->assertSame([], $repository->calls);
        $client = Passport::client()->sole();
        $this->assertSame($scopes, $client->scopes);
        $this->assertTrue($client->third_party);
    }

    public function testFallsBackToTheRedirectHostWhenNoClientNameIsProvided(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        $response = $this->postJson('/oauth/register', [
            'redirect_uris' => ['https://example.com/callback'],
        ]);

        $response->assertStatus(201);

        $this->assertSame('example.com', Passport::client()->findOrFail('test-client-id')->name);
    }

    public function testReturnsInvalidClientMetadataWhenClientMetadataIsInvalid(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        $response = $this->postJson('/oauth/register', [
            'client_name' => str_repeat('a', 256),
            'redirect_uris' => ['https://example.com/callback'],
        ]);

        $response->assertStatus(400)->assertHeader('Cache-Control', 'no-store, private');
        $response->assertJson([
            'error' => 'invalid_client_metadata',
        ]);
    }

    public function testPreservesAFalsyClientNameForOauthRegistration(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        $response = $this->postJson('/oauth/register', [
            'client_name' => '0',
            'redirect_uris' => ['https://example.com/callback'],
        ]);

        $response->assertStatus(201);

        $this->assertSame('0', Passport::client()->findOrFail('test-client-id')->name);
    }

    public function testFallsBackToTheLegacyNameFieldForOauthRegistration(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        $response = $this->postJson('/oauth/register', [
            'name' => 'Legacy Client',
            'redirect_uris' => ['http://localhost:3000/callback'],
        ]);

        $response->assertStatus(201);

        $this->assertSame('Legacy Client', Passport::client()->findOrFail('test-client-id')->name);
    }

    public function testPrefersClientNameOverNameForOauthRegistration(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Preferred Client',
            'name' => 'Legacy Client',
            'redirect_uris' => ['http://localhost:3000/callback'],
        ]);

        $response->assertStatus(201);

        $this->assertSame('Preferred Client', Passport::client()->findOrFail('test-client-id')->name);
    }

    public function testHandlesOauthRegistrationWithAllowedDomains(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        config()->set('mcp.redirect_domains', ['http://localhost:3000/']);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => ['http://localhost:3000/callback'],
        ]);

        $response->assertStatus(201);
        $response->assertJson([
            'client_id' => 'test-client-id',
            'grant_types' => ['authorization_code'],
            'response_types' => ['code'],
            'redirect_uris' => ['http://localhost:3000/callback'],
            'scope' => 'mcp:use',
            'token_endpoint_auth_method' => 'none',
        ]);
    }

    #[TestWith([
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-*',
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-123-app_example_com',
    ], 'wildcard path')]
    #[TestWith([
        'https://*.example.com/*',
        'https://tenant.example.com/oauth/callback',
    ], 'wildcard host')]
    #[TestWith([
        'https://*.example.com/callback-*',
        'https://tenant.example.com/callback-123',
    ], 'wildcard host and path')]
    #[TestWith([
        'https://*.example.com',
        'https://tenant.example.com/oauth/callback',
    ], 'wildcard host without a path')]
    #[TestWith([
        'https://*.example.com/*',
        'https://tenant.example.com/oauth/callback?state=1',
    ], 'wildcard path with a query')]
    #[TestWith([
        'https://*.example.com/*',
        'https://Tenant.Example.com/oauth/callback',
    ], 'wildcard host in a different case')]
    public function testRegistersConcreteRedirectUrisMatchingWildcardPatterns(string $domain, string $redirect): void
    {
        $repository = $this->prepareOauthRegistration(metadataColumns: []);

        config()->set('mcp.redirect_domains', [$domain]);

        $this->postJson('/oauth/register', ['redirect_uris' => [$redirect]])
            ->assertCreated()
            ->assertJsonPath('redirect_uris', [$redirect]);

        $this->assertSame([$redirect], $repository->client->fresh()->redirect_uris);
    }

    #[TestWith([
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-*',
        'https://oauth-redirect.googleusercontent.com/r/another-project',
    ], 'different path')]
    #[TestWith([
        'https://*.example.com/*',
        'https://outside.example/callback.example.com/oauth',
    ], 'configured host suffix appears only in the path')]
    #[TestWith([
        'https://example.com/callback-*/finish',
        'https://example.com/callback-123?next=/finish',
    ], 'configured path suffix appears only in the query')]
    #[TestWith([
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-*',
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-1/../../r/other',
    ], 'dot segments escape the wildcard path')]
    #[TestWith([
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-*',
        'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-1/%2e%2e%2F%2e%2e%2Fr/other',
    ], 'encoded dot segments escape the wildcard path')]
    public function testRejectsRedirectUrisOutsidePermittedWildcardPatterns(string $domain, string $redirect): void
    {
        $this->prepareOauthRegistration(metadataColumns: []);

        config()->set('mcp.redirect_domains', [$domain]);

        $this->postJson('/oauth/register', ['redirect_uris' => [$redirect]])
            ->assertBadRequest()
            ->assertJsonPath('error', 'invalid_redirect_uri');

        $this->assertSame(0, PassportClient::count());
    }

    #[DataProvider('loopbackRedirects')]
    public function testAllowsLocalhostWithDynamicPortWhenLocalhostIsInRedirectDomains(string $uri): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        config()->set('mcp.redirect_domains', ['https://example.com', 'http://localhost']);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => [$uri],
        ]);

        $response->assertStatus(201);
    }

    /**
     * Return loopback redirects using dynamic ports.
     */
    public static function loopbackRedirects(): array
    {
        return [
            'localhost' => ['http://localhost:18293/callback'],
            '127.0.0.1' => ['http://127.0.0.1:29100/callback'],
            'IPv6 loopback' => ['http://[::1]:39201/callback'],
        ];
    }

    #[DataProvider('loopbackRedirects')]
    public function testRejectsLocalhostWithDynamicPortWhenLocalhostIsNotInRedirectDomains(string $uri): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        config()->set('mcp.redirect_domains', ['https://example.com']);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => [$uri],
        ]);

        $response->assertStatus(400);
    }

    public function testDoesNotAllowNonLocalhostUrlsWhenLocalhostIsInRedirectDomains(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        config()->set('mcp.redirect_domains', ['https://example.com', 'http://localhost']);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => ['http://evil.com:18293/callback'],
        ]);

        $response->assertStatus(400);
    }

    #[DataProvider('redirectsWithUserInfo')]
    public function testRejectsRedirectUrisWithUserinfo(string $uri, array $domains): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        config()->set('mcp.redirect_domains', $domains);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => [$uri],
        ]);

        $response->assertStatus(400)
            ->assertJson(['error' => 'invalid_redirect_uri']);
    }

    /**
     * Return redirects containing user information.
     */
    public static function redirectsWithUserInfo(): array
    {
        return [
            ['http://localhost:53123@evil.example/cb', ['https://example.com', 'http://localhost']],
            ['http://127.0.0.1:1@evil.example/cb', ['https://example.com', 'http://127.0.0.1']],
            ['http://localhost@evil.example/cb', ['https://example.com', 'http://localhost']],
            ['https://example.com@evil.example/cb', ['https://example.com']],
            ['https://user:pass@example.com/cb', ['*']],
        ];
    }

    public function testDoesNotAllowHttpsLocalhostUrlsViaLocalhostRedirectDomain(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        config()->set('mcp.redirect_domains', ['https://example.com', 'http://localhost']);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => ['https://localhost:18293/callback'],
        ]);

        $response->assertStatus(400);
    }

    #[DataProvider('loopbackDomains')]
    public function testAllowsAllLocalhostHostsWhenAnyLocalhostVariantIsInRedirectDomains(string $configDomain): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        config()->set('mcp.redirect_domains', [$configDomain]);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => ['http://localhost:18293/callback'],
        ]);

        $response->assertStatus(201);
    }

    /**
     * Return configured loopback domain forms.
     */
    public static function loopbackDomains(): array
    {
        return [
            'http://127.0.0.1' => ['http://127.0.0.1'],
            'http://[::1]' => ['http://[::1]'],
            'localhost without scheme' => ['localhost'],
        ];
    }

    public function testHandlesOauthRegistrationWithIncorrectRedirectDomain(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        config()->set('mcp.redirect_domains', ['http://allowed-domain.com/']);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => ['http://not-allowed.com/callback'],
        ]);

        $response->assertStatus(400);
    }

    #[TestWith(['https://client.example/callback', ['*'], 201])]
    #[TestWith(['http://client.example/callback', ['*'], 400])]
    #[TestWith(['http://client.example/callback', ['*', 'http://client.example'], 201])]
    #[TestWith(['http://localhost:12345/callback', ['*'], 201])]
    #[TestWith(['http://127.0.0.1:12345/callback', ['*'], 201])]
    #[TestWith(['http://[::1]:12345/callback', ['*'], 201])]
    public function testWildcardCallbacksRequireHttpsOrLoopbackUnlessExplicitlyAllowed(string $uri, array $domains, int $status): void
    {
        config(['mcp.redirect_domains' => $domains]);
        (new Registrar)->oauthRoutes();

        $this->postJson('/oauth/register', ['redirect_uris' => [$uri]])->assertStatus($status);
    }

    public function testHandlesOauthDiscoveryWithMultiSegmentPaths(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        // Test protected resource endpoint with multi-segment path
        $response = $this->getJson('/.well-known/oauth-protected-resource/mcp/weather');

        $response->assertStatus(200);
        $response->assertJson([
            'resource' => url('/mcp/weather'),
            'authorization_servers' => ['https://localhost'],
            'scopes_supported' => ['mcp:use'],
        ]);

        // REMOVED: Arbitrary nested authorization-server aliases; discovery follows Passport's issuer path.
    }

    public function testHandlesOauthDiscoveryWithSingleSegmentPaths(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        // Test backward compatibility with single-segment paths
        $response = $this->getJson('/.well-known/oauth-protected-resource/mcp');

        $response->assertStatus(200);
        $response->assertJson([
            'resource' => url('/mcp'),
            'authorization_servers' => ['https://localhost'],
            'scopes_supported' => ['mcp:use'],
        ]);

        // REMOVED: MCP-path authorization-server alias; Passport checks the configured issuer.
    }

    public function testHandlesOauthDiscoveryWithNoPath(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        // Test with no path (root)
        $response = $this->getJson('/.well-known/oauth-protected-resource');

        $response->assertStatus(200);
        $response->assertJson([
            'resource' => url('/'),
            'authorization_servers' => ['https://localhost'],
            'scopes_supported' => ['mcp:use'],
        ]);

        $response = $this->getJson('https://localhost/.well-known/oauth-authorization-server');

        $response->assertStatus(200);
        $response->assertJson([
            'issuer' => 'https://localhost',
        ]);
    }

    #[TestWith(['https://auth.example.com', 'https://auth.example.com'])]
    #[TestWith([null, 'https://localhost'])]
    #[TestWith(['', 'https://localhost'])]
    public function testUsesConfiguredAuthorizationServerForAuthorizationServersField(?string $configured, string $expected): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        config()->set('mcp.authorization_server', $configured);

        $response = $this->getJson('/.well-known/oauth-protected-resource/mcp');

        $response->assertStatus(200);
        $response->assertJson([
            'resource' => url('/mcp'),
            'authorization_servers' => [$expected],
        ]);
    }

    // REMOVED: MCP configuration overriding local AS metadata; Passport owns its issuer.

    #[DataProvider('customSchemeRedirects')]
    public function testAcceptsCustomSchemeRedirectUrisWhenTheSchemeIsConfigured(string $uri): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        config()->set('mcp.custom_schemes', ['cursor', 'vscode', 'claude']);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Desktop Client',
            'redirect_uris' => [$uri],
        ]);

        $response->assertStatus(201);
        $response->assertJson([
            'client_id' => 'test-client-id',
            'redirect_uris' => [$uri],
        ]);
    }

    /**
     * Return supported custom scheme callbacks.
     */
    public static function customSchemeRedirects(): array
    {
        return [
            'cursor scheme' => ['cursor://anysphere.cursor-mcp/oauth/callback'],
            'vscode scheme' => ['vscode://extension.mcp/callback'],
            'claude scheme' => ['claude://desktop.app/oauth/callback'],
        ];
    }

    public function testRejectsCustomSchemeRedirectUrisWhenTheSchemeIsNotConfigured(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        config()->set('mcp.custom_schemes', []);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Desktop Client',
            'redirect_uris' => ['cursor://anysphere.cursor-mcp/oauth/callback'],
        ]);

        $response->assertStatus(400);
    }

    public function testRejectsCustomSchemeRedirectUrisWhenADifferentSchemeIsConfigured(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        config()->set('mcp.custom_schemes', ['vscode']);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Desktop Client',
            'redirect_uris' => ['cursor://anysphere.cursor-mcp/oauth/callback'],
        ]);

        $response->assertStatus(400);
    }

    public function testRejectsCustomSchemeRedirectUrisWithMissingHost(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        config()->set('mcp.custom_schemes', ['cursor']);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Desktop Client',
            'redirect_uris' => ['cursor:///callback'],
        ]);

        $response->assertStatus(400);
    }

    public function testStillAllowsStandardHttpUrlsWhenCustomSchemesAreConfigured(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        config()->set('mcp.custom_schemes', ['cursor']);

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Web Client',
            'redirect_uris' => ['http://localhost:3000/callback'],
        ]);

        $response->assertStatus(201);
    }

    public function testReturnsJsonValidationErrorsEvenWithoutAcceptApplicationJsonHeader(): void
    {
        $registrar = new Registrar;
        $registrar->oauthRoutes();

        $response = $this->post('/oauth/register', [
            'redirect_uris' => ['not-a-valid-url'],
        ], ['Accept' => '*/*']);

        $response->assertStatus(400);
        $response->assertHeader('Content-Type', 'application/json');
        $response->assertJsonStructure(['error', 'error_description']);
    }

    public function testDoesNotRegisterTheClientRegistrationRouteWhenRegistrationIsDisabled(): void
    {
        (new Registrar)->oauthRoutes(registration: false);

        $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => ['https://example.com/callback'],
        ])->assertNotFound();
    }

    public function testOmitsTheRegistrationEndpointFromTheMetadataWhenRegistrationIsDisabled(): void
    {
        (new Registrar)->oauthRoutes(registration: false);

        $response = $this->getJson('https://localhost/.well-known/oauth-authorization-server');

        $response->assertStatus(200);
        $response->assertJsonMissingPath('registration_endpoint');
        $response->assertJson([
            'issuer' => 'https://localhost',
            'authorization_endpoint' => 'https://localhost/oauth/authorize',
            'token_endpoint' => 'https://localhost/oauth/token',
            'scopes_supported' => ['mcp:use'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post', 'private_key_jwt'],
        ]);
    }

    public function testAdvertisesTheRegistrationEndpointUnderACustomPrefix(): void
    {
        (new Registrar)->oauthRoutes('custom-oauth');

        $this->getJson('https://localhost/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('registration_endpoint', 'https://localhost/custom-oauth/register');
    }

    #[DefineEnvironment('withRegistrationContext')]
    public function testParameterizedRegistrationUsesPassportMiddlewareAndUrlDefaults(): void
    {
        Route::prefix('servers/{server}')->group(static function (): void {
            (new Registrar)->oauthRoutes();
        });

        $this->getJson('https://localhost/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('registration_endpoint', 'https://localhost/servers/calendar/oauth/register');
        $this->postJson('https://localhost/servers/calendar/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
        ])->assertCreated()->assertHeader('X-Registration-Context', 'calendar');
    }

    public function testRejectsAnObjectOfRedirectUris(): void
    {
        (new Registrar)->oauthRoutes();

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['callback' => 'http://localhost:3000/callback'],
        ])->assertBadRequest()->assertJsonPath('error', 'invalid_redirect_uri');
        $this->assertSame(0, Passport::client()->newQuery()->count());
    }

    public function testAdvertisesACustomRegistrationRouteWhenRegistrationIsDisabled(): void
    {
        (new Registrar)->oauthRoutes(registration: false);

        Route::post('/clients/register', OAuthRegisterController::class)
            ->middleware('throttle:60,1')
            ->name('passport.clients.register');

        $this->getJson('https://localhost/.well-known/oauth-authorization-server')
            ->assertStatus(200)
            ->assertJsonPath('registration_endpoint', 'https://localhost/clients/register');
    }

    #[DataProvider('allowedRootRedirects')]
    public function testAcceptsAllowedDomainRootsWithoutChangingRedirectBytes(string $uri): void
    {
        config()->set('mcp.redirect_domains', ['https://example.com']);
        (new Registrar)->oauthRoutes();

        $this->postJson('/oauth/register', ['redirect_uris' => [$uri]])
            ->assertCreated()->assertJsonPath('redirect_uris.0', $uri);
    }

    /**
     * Return root redirects with and without a query.
     */
    public static function allowedRootRedirects(): array
    {
        return [['https://example.com'], ['https://example.com?client=mcp']];
    }

    public function testRejectsALookalikeRedirectHost(): void
    {
        config()->set('mcp.redirect_domains', ['https://example.com']);
        (new Registrar)->oauthRoutes();

        $this->postJson('/oauth/register', ['redirect_uris' => ['https://example.com.evil.test?client=mcp']])
            ->assertBadRequest()->assertJsonPath('error', 'invalid_redirect_uri');
    }

    #[DataProvider('redirectsWithFragments')]
    public function testRejectsRedirectFragmentsBeforeDomainAndSchemeAllowances(string $uri, array $domains): void
    {
        config()->set('mcp.redirect_domains', $domains);
        config()->set('mcp.custom_schemes', ['cursor']);
        (new Registrar)->oauthRoutes();

        $this->postJson('/oauth/register', ['redirect_uris' => [$uri]])
            ->assertBadRequest()->assertJsonPath('error', 'invalid_redirect_uri');
    }

    /**
     * Return forbidden fragments across supported redirect forms.
     */
    public static function redirectsWithFragments(): array
    {
        return [
            'HTTPS wildcard' => ['https://example.com/callback#fragment', ['*']],
            'loopback' => ['http://localhost:18293/callback#fragment', ['http://localhost']],
            'custom scheme' => ['cursor://extension/callback#fragment', []],
            'empty fragment' => ['https://example.com/callback#', ['https://example.com']],
        ];
    }

    public function testRegistersAStatelessClientWithoutStoringIt(): void
    {
        $repository = $this->prepareStatelessRegistration();

        $this->postJson('/oauth/register', [
            'client_name' => 'Test Client',
            'redirect_uris' => ['http://localhost:3000/callback'],
            'logo_uri' => 'https://example.com/logo.png',
        ])->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'client_id' => 'sc_1',
                'client_name' => 'Test Client',
                'grant_types' => ['authorization_code', 'refresh_token'],
                'response_types' => ['code'],
                'redirect_uris' => ['http://localhost:3000/callback'],
                'scope' => 'mcp:use',
                'token_endpoint_auth_method' => 'none',
                'logo_uri' => 'https://example.com/logo.png',
            ]);

        $this->assertSame([[
            'name' => 'Test Client',
            'redirect_uris' => ['http://localhost:3000/callback'],
            'attributes' => [
                'logo_uri' => 'https://example.com/logo.png',
                'scopes' => ['mcp:use'],
            ],
        ]], $repository->calls);

        $this->assertDatabaseCount('oauth_clients', 0);
    }

    public function testStatelessRegistrationEnforcesConfiguredAnonymousScopes(): void
    {
        config()->set('passport.registration.scopes', ['read']);
        $this->createOauthClientsTable(metadataColumns: ['logo_uri']);
        $repository = new ClientRepository;
        $this->app->instance(ClientRepository::class, $repository);
        (new Registrar)->oauthRoutes();

        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Stateless MCP Client',
            'redirect_uris' => ['https://example.com/callback'],
            'logo_uri' => 'https://example.com/logo.png',
        ])->assertCreated()
            ->assertJsonPath('scope', 'read mcp:use');

        $clientId = $response->json('client_id');
        $this->assertTrue($repository->isStatelessIdentifier($clientId));
        $this->assertDatabaseCount('oauth_clients', 0);

        $client = $repository->findActive($clientId);
        $this->assertInstanceOf(Client::class, $client);
        $this->assertTrue($client->stateless());
        $this->assertTrue($client->third_party);
        $this->assertFalse($client->firstParty());
        $this->assertSame(['read', 'mcp:use'], $client->scopes);
        $this->assertTrue($client->hasScope('read'));
        $this->assertTrue($client->hasScope('mcp:use'));
        $this->assertFalse($client->hasScope('admin'));
        $this->assertSame('https://example.com/logo.png', $client->logo_uri);
    }

    public function testStatelessRegistrationRespectsSupportedMetadataColumnsOverride(): void
    {
        $repository = $this->prepareStatelessRegistration(metadataColumns: ['logo_uri', 'client_uri']);
        $this->app->instance(OAuthRegisterController::class, new class extends OAuthRegisterController {
            /**
             * Restrict registration metadata to the client URI column.
             */
            protected function supportedMetadataColumns(Client $client): array
            {
                return ['client_uri'];
            }
        });

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['https://example.com/callback'],
            'logo_uri' => 'https://example.com/logo.png',
            'client_uri' => 'https://example.com',
        ])->assertCreated()
            ->assertJsonMissingPath('logo_uri')
            ->assertJsonPath('client_uri', 'https://example.com');

        $this->assertSame([
            'client_uri' => 'https://example.com',
            'scopes' => ['mcp:use'],
        ], $repository->calls[0]['attributes']);
    }

    public function testOnlyPassesStatelessClientMetadataTheClientsTableCanStore(): void
    {
        $repository = $this->prepareStatelessRegistration(metadataColumns: ['client_uri']);

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['https://example.com/callback'],
            'logo_uri' => 'https://example.com/logo.png',
            'client_uri' => 'https://example.com',
        ])->assertCreated()->assertJsonMissingPath('logo_uri')->assertJsonPath('client_uri', 'https://example.com');

        $this->assertSame([
            'client_uri' => 'https://example.com',
            'scopes' => ['mcp:use'],
        ], $repository->calls[0]['attributes']);
    }

    public function testReturnsStatelessClientMetadataTransformedByACustomClientModel(): void
    {
        $repository = $this->prepareStatelessRegistration(clientModel: CustomPassportClient::class);

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['https://example.com/callback'],
            'logo_uri' => 'https://example.com/LOGO.png',
        ])->assertCreated()->assertJsonPath('logo_uri', 'https://example.com/logo.png');

        $this->assertSame([
            'logo_uri' => 'https://example.com/LOGO.png',
            'scopes' => ['mcp:use'],
        ], $repository->calls[0]['attributes']);
    }

    // REMOVED: Object-shaped redirect_uris coercion tests; Hypervel rejects non-list redirect_uris per RFC 7591 (see testRejectsAnObjectOfRedirectUris).

    public function testUsesStatelessClientsWhenTheScopesColumnHasNoDefault(): void
    {
        $repository = $this->prepareStatelessRegistration();

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
        ])->assertCreated()->assertJsonPath('client_id', 'sc_1');

        $this->assertCount(1, $repository->calls);
        $this->assertDatabaseCount('oauth_clients', 0);
    }

    #[DataProvider('defaultScopeConfigurations')]
    public function testFallsBackToStoredClientsWhenStatelessClientsWouldLoseTheMcpScope(array $options): void
    {
        $repository = $this->prepareStatelessRegistration(...$options);

        $response = $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
        ])->assertCreated();

        $this->assertTrue(Str::isUuid($response->json('client_id')));
        $this->assertSame([], $repository->calls);
        $this->assertSame(['mcp:use'], Passport::client()->newQuery()->sole()->scopes);
    }

    /**
     * Return client configurations with default scopes.
     */
    public static function defaultScopeConfigurations(): array
    {
        return [
            'scopes column default' => [['scopesDefault' => '[]']],
            'client model default' => [['clientModel' => PassportClientWithDefaultScopes::class]],
        ];
    }

    #[TestWith(['withGrantTypesColumn', false])]
    #[TestWith(['withRegistrationIdColumn', false])]
    public function testDoesNotIssueStatelessClientsWhenRequiredSchemaColumnsAreMissing(string $option, bool $value): void
    {
        $repository = $this->prepareStatelessRegistration(...[$option => $value]);

        $response = $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
        ]);

        $this->assertSame([], $repository->calls);

        if ($option === 'withGrantTypesColumn') {
            $response->assertStatus(500)->assertJsonPath('error', 'server_error');
            $this->assertDatabaseCount('oauth_clients', 0);
        } else {
            $response->assertCreated();
            $this->assertTrue(Str::isUuid($response->json('client_id')));
            $this->assertDatabaseCount('oauth_clients', 1);
        }
    }

    // REMOVED: Passport::$clientUuids = false fallback test; Hypervel Passport omits the legacy clientUuids switch (custom client models define their own keys).

    public function testFallsBackToStoredClientsWhenStatelessClientsAreDisabled(): void
    {
        $repository = $this->prepareStatelessRegistration();
        config()->set('mcp.stateless_clients', false);

        $response = $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
        ])->assertCreated();

        $this->assertTrue(Str::isUuid($response->json('client_id')));
        $this->assertSame([], $repository->calls);
        $this->assertDatabaseCount('oauth_clients', 1);
    }

    public function testFallsBackToStoredClientsWhenTheClientRepositoryCustomizesClientCreation(): void
    {
        $this->prepareStatelessRegistration();
        $repository = new class extends ClientRepository {
            public bool $statelessCalled = false;

            /**
             * Record unexpected stateless client creation.
             */
            public function createStatelessAuthorizationCodeGrantClient(string $name, array $redirectUris, array $attributes = []): string
            {
                $this->statelessCalled = true;

                return 'sc_1';
            }

            /**
             * Create a custom stored client.
             */
            public function createAuthorizationCodeGrantClient(
                string $name,
                array $redirectUris,
                bool $confidential = true,
                ?Authenticatable $user = null,
                bool $enableDeviceFlow = false,
            ): Client {
                return Passport::client()->newQuery()->forceCreate([
                    'id' => 'custom-client-id',
                    'name' => $name,
                    'grant_types' => ['authorization_code'],
                    'redirect_uris' => $redirectUris,
                ]);
            }
        };
        $this->app->instance(ClientRepository::class, $repository);

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
        ])->assertCreated()->assertJsonPath('client_id', 'custom-client-id');

        $this->assertFalse($repository->statelessCalled);
    }

    public function testFallsBackToStoredClientsWhenTheClientRepositoryCustomizesTheCreateMethod(): void
    {
        $this->prepareStatelessRegistration();
        $repository = new class extends ClientRepository {
            public bool $statelessCalled = false;

            /**
             * Record unexpected stateless client creation.
             */
            public function createStatelessAuthorizationCodeGrantClient(string $name, array $redirectUris, array $attributes = []): string
            {
                $this->statelessCalled = true;

                return 'sc_1';
            }

            /**
             * Create a client through a customized create method.
             */
            protected function create(
                string $name,
                array $grantTypes,
                array $redirectUris = [],
                ?string $provider = null,
                bool $confidential = true,
                ?Authenticatable $user = null,
            ): Client {
                return Passport::client()->newQuery()->forceCreate([
                    'id' => 'custom-create-id',
                    'name' => $name,
                    'grant_types' => $grantTypes,
                    'redirect_uris' => $redirectUris,
                ]);
            }
        };
        $this->app->instance(ClientRepository::class, $repository);

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
        ])->assertCreated()->assertJsonPath('client_id', 'custom-create-id');

        $this->assertFalse($repository->statelessCalled);
    }

    public function testFallsBackToStoredClientsWhenTheClientRepositoryCustomizesRedirectAndGrantAttributes(): void
    {
        $this->prepareStatelessRegistration();
        $this->app->instance(ClientRepository::class, new class extends ClientRepository {
            /**
             * Restrict grant types to authorization_code only.
             */
            protected function redirectAndGrantAttributes(array $columns, array $grantTypes, array $redirectUris): array
            {
                return [
                    'redirect_uris' => $redirectUris,
                    'grant_types' => ['authorization_code'],
                ];
            }
        });

        $response = $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
        ])->assertCreated()->assertJsonPath('grant_types', ['authorization_code']);

        $this->assertTrue(Str::isUuid($response->json('client_id')));
        $this->assertSame(['authorization_code'], Passport::client()->newQuery()->sole()->grant_types);
    }

    #[TestWith(['creating'])]
    #[TestWith(['created'])]
    #[TestWith(['saving'])]
    #[TestWith(['saved'])]
    public function testFallsBackToStoredClientsWhenTheClientModelHasCreationListeners(string $event): void
    {
        $repository = $this->prepareStatelessRegistration();
        PassportClient::{$event}(fn (): null => null);

        $response = $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
        ])->assertCreated();

        $this->assertTrue(Str::isUuid($response->json('client_id')));
        $this->assertSame([], $repository->calls);
        $this->assertDatabaseCount('oauth_clients', 1);
    }

    public function testFallsBackToStoredClientsWhenTheClientModelMapsCreationEvents(): void
    {
        $repository = $this->prepareStatelessRegistration(clientModel: MappedCreatingPassportClient::class);
        $this->app->make('events')->listen(MappedCreatingPassportClientEvent::class, function (MappedCreatingPassportClientEvent $event): void {
            $event->client->forceFill(['scopes' => ['read']]);
        });

        $response = $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
        ])->assertCreated();

        $this->assertTrue(Str::isUuid($response->json('client_id')));
        $this->assertSame('read mcp:use', $response->json('scope'));
        $this->assertSame([], $repository->calls);
        $this->assertDatabaseCount('oauth_clients', 1);
    }

    public function testUsesStatelessClientsWhenOnlyWildcardModelListenersAreRegistered(): void
    {
        $repository = $this->prepareStatelessRegistration();
        $this->app->make('events')->listen('eloquent.*', fn (): null => null);

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
        ])->assertCreated()->assertJsonPath('client_id', 'sc_1');

        $this->assertCount(1, $repository->calls);
    }

    #[DataProvider('databaseScopeDefaults')]
    public function testDetectsDatabaseScopeDefaultsAcrossDrivers(string $default, bool $expected): void
    {
        $controller = new class extends OAuthRegisterController {
            /**
             * Expose default scope detection for driver literal cases.
             */
            public function hasDefault(string $default): bool
            {
                return $this->hasDefaultClientScopes(new Client, $default);
            }
        };

        $this->assertSame($expected, $controller->hasDefault($default));
    }

    /**
     * Return database default expressions across supported drivers.
     */
    public static function databaseScopeDefaults(): array
    {
        return [
            'empty' => ['', false],
            'null' => ['NULL', false],
            'sql server null' => ['(NULL)', false],
            'postgres null' => ['NULL::json', false],
            'quoted' => ["'[]'", true],
            'sql server' => ["('[]')", true],
            'postgres' => ["'[]'::json", true],
            'mysql expression' => ['(json_array())', true],
            'mysql charset literal' => ["_utf8mb4'[]'", true],
        ];
    }

    public function testReturnsAServerErrorWhenTheStatelessClientCannotBeCreated(): void
    {
        $this->createOauthClientsTable();
        $this->app->instance(ClientRepository::class, new class extends ClientRepository {
            /**
             * Simulate a stateless client encryption failure.
             */
            public function createStatelessAuthorizationCodeGrantClient(string $name, array $redirectUris, array $attributes = []): string
            {
                throw new RuntimeException('Encryption failed.');
            }
        });
        (new Registrar)->oauthRoutes();

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
        ])->assertStatus(500)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'error' => 'server_error',
                'error_description' => 'The client could not be registered.',
            ]);
    }

    #[TestWith(['client_secret_basic'])]
    #[TestWith(['client_secret_post'])]
    public function testRegistersAConfidentialClientWhenASecretAuthMethodIsRequested(string $method): void
    {
        $this->prepareOauthRegistration();

        $this->postJson('/oauth/register', [
            'client_name' => 'Copilot',
            'redirect_uris' => ['http://localhost:3000/callback'],
            'token_endpoint_auth_method' => $method,
        ])->assertCreated()->assertExactJson([
            'client_id' => 'test-client-id',
            'client_name' => 'Copilot',
            'grant_types' => ['authorization_code'],
            'response_types' => ['code'],
            'redirect_uris' => ['http://localhost:3000/callback'],
            'scope' => 'mcp:use',
            'token_endpoint_auth_method' => $method,
            'client_secret' => 'test-secret',
            'client_secret_expires_at' => 0,
        ])->assertHeader('Cache-Control', 'no-store, private');

        $stored = Passport::client()->newQuery()->findOrFail('test-client-id');

        $this->assertSame($method, $stored->token_endpoint_auth_method);
    }

    #[TestWith([['token_endpoint_auth_method' => 'none']], 'none')]
    #[TestWith([[]], 'missing')]
    #[TestWith([['token_endpoint_auth_method' => null]], 'null')]
    #[TestWith([['token_endpoint_auth_method' => 'private_key_jwt']], 'unsupported')]
    public function testRegistersAPublicClientForNoneAMissingOrAnUnsupportedAuthMethod(array $request): void
    {
        $this->prepareOauthRegistration();

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
            ...$request,
        ])->assertCreated()
            ->assertJsonPath('token_endpoint_auth_method', 'none')
            ->assertJsonMissingPath('client_secret')
            ->assertJsonMissingPath('client_secret_expires_at');

        $stored = Passport::client()->newQuery()->findOrFail('test-client-id');

        $this->assertNull($stored->token_endpoint_auth_method);
    }

    public function testStoresConfidentialClientsEvenWhenStatelessClientsAreAvailable(): void
    {
        $repository = $this->prepareStatelessRegistration();

        $response = $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
            'token_endpoint_auth_method' => 'client_secret_post',
        ])->assertCreated();

        $this->assertTrue(Str::isUuid($response->json('client_id')));
        $this->assertNotEmpty($response->json('client_secret'));
        $this->assertSame([], $repository->calls);
        $this->assertDatabaseCount('oauth_clients', 1);
    }

    public function testKeepsUsingStatelessClientsForPublicRegistrations(): void
    {
        $repository = $this->prepareStatelessRegistration();

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
            'token_endpoint_auth_method' => 'none',
        ])->assertCreated()
            ->assertJsonPath('client_id', 'sc_1')
            ->assertJsonMissingPath('client_secret');

        $this->assertCount(1, $repository->calls);
    }

    public function testRemovesTheStoredClientWhenAConfidentialClientComesBackWithoutAPlainSecret(): void
    {
        $this->prepareOauthRegistration();
        $this->app->instance(ClientRepository::class, new class extends ClientRepository {
            /**
             * Store a client without populating its plain secret.
             */
            public function createAuthorizationCodeGrantClient(string $name, array $redirectUris, bool $confidential = true, ?Authenticatable $user = null, bool $enableDeviceFlow = false): Client
            {
                $client = Passport::client()->forceFill([
                    'id' => 'test-client-id',
                    'name' => $name,
                    'grant_types' => ['authorization_code'],
                    'redirect_uris' => $redirectUris,
                ]);
                $client->save();

                return $client;
            }
        });

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
            'token_endpoint_auth_method' => 'client_secret_basic',
        ])->assertStatus(500)->assertExactJson([
            'error' => 'server_error',
            'error_description' => 'The client could not be registered.',
        ]);

        $this->assertSame(0, Passport::client()->newQuery()->count());
    }

    public function testRejectsANonStringTokenEndpointAuthMethod(): void
    {
        $this->prepareOauthRegistration();

        $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://localhost:3000/callback'],
            'token_endpoint_auth_method' => ['client_secret_post'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');
    }
}

class RegistrationContextMiddleware
{
    /**
     * Supply route defaults and expose the selected request context.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $server = $request->route('server', 'calendar');
        URL::defaults(['server' => $server]);
        $response = $next($request);
        $response->headers->set('X-Registration-Context', $server);

        return $response;
    }
}

class MappedCreatingPassportClientEvent
{
    /**
     * Create a new mapped client creation event.
     */
    public function __construct(public PassportClient $client)
    {
    }
}

class MappedCreatingPassportClient extends PassportClient
{
    /** @var array<string, class-string> */
    protected array $dispatchesEvents = [
        'creating' => MappedCreatingPassportClientEvent::class,
    ];
}
