<?php

declare(strict_types=1);

namespace Hypervel\Tests\Saloon\Console;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Composer;
use Hypervel\Testing\ConsoleInput;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;
use Hypervel\Tests\Saloon\TestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

use function dirname;
use function json_decode;
use function json_encode;
use function symlink;

class GeneratorCommandsTest extends TestCase
{
    use CreatesTemporaryModules;

    /**
     * The generated files that the test owns.
     *
     * @var list<string>
     */
    protected array $generatedFiles = [];

    /**
     * The generated directories that the test owns.
     *
     * @var list<string>
     */
    protected array $generatedDirectories = [];

    /**
     * Clean up the test environment.
     */
    protected function tearDown(): void
    {
        $files = new Filesystem;

        foreach ($this->generatedFiles as $generatedFile) {
            $files->delete($generatedFile);
        }

        foreach ($this->generatedDirectories as $generatedDirectory) {
            $files->deleteDirectory($generatedDirectory);
        }

        parent::tearDown();
    }

    public function testConnectorIsGeneratedInTheDefaultIntegrationDirectory(): void
    {
        $this->artisan('saloon:connector', [
            'integration' => 'GitHub',
            'name' => 'GitHubConnector',
            '--no-interaction' => true,
        ])->assertSuccessful();

        $path = app_path('Http/Integrations/GitHub/GitHubConnector.php');
        $contents = $this->generatedFile($path);

        $this->assertStringContainsString('namespace App\Http\Integrations\GitHub;', $contents);
        $this->assertStringContainsString('use Hypervel\Saloon\Http\Connector;', $contents);
        $this->assertStringContainsString('declare(strict_types=1);', $contents);
    }

    public function testDefaultIntegrationPathThroughASymlinkUsesTheAppNamespace(): void
    {
        $alias = base_path('linked-app');
        symlink(app_path(), $alias);
        $this->generatedFiles[] = $alias;
        $this->app->useAppPath($alias);
        config()->set('saloon.integrations_path', app_path('Http/Integrations'));

        $this->artisan('saloon:connector', ['integration' => 'Stripe', 'name' => 'StripeConnector'])
            ->assertSuccessful();

        $contents = $this->generatedFile(base_path('app/Http/Integrations/Stripe/StripeConnector.php'));
        $this->assertStringContainsString('namespace App\Http\Integrations\Stripe;', $contents);
    }

    public function testOAuthConnectorUsesTheImmutableOAuthStub(): void
    {
        $this->artisan('saloon:connector', [
            'integration' => 'GitHub',
            'name' => 'GitHubConnector',
            '--oauth' => true,
            '--no-interaction' => true,
        ])->assertSuccessful();

        $contents = $this->generatedFile(app_path('Http/Integrations/GitHub/GitHubConnector.php'));

        $this->assertStringContainsString('use Hypervel\Saloon\Data\OAuthConfig;', $contents);
        $this->assertStringContainsString('use AuthorizationCodeGrant;', $contents);
        $this->assertStringContainsString('return new OAuthConfig(', $contents);
        $this->assertStringNotContainsString('->setClientId(', $contents);
    }

    public function testNestedRequestUsesTheSelectedMethod(): void
    {
        $this->artisan('saloon:request', [
            'integration' => 'GitHub',
            'name' => 'Users/GetUser',
            '--method' => 'query',
            '--no-interaction' => true,
        ])->assertSuccessful();

        $path = app_path('Http/Integrations/GitHub/Requests/Users/GetUser.php');
        $contents = $this->generatedFile($path);

        $this->assertStringContainsString('namespace App\Http\Integrations\GitHub\Requests\Users;', $contents);
        $this->assertStringContainsString('protected Method $method = Method::QUERY;', $contents);
    }

    public function testUnsupportedRequestMethodIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The method [BREW] is not supported.');

        (void) $this->artisan('saloon:request', [
            'integration' => 'Coffee',
            'name' => 'BrewCoffee',
            '--method' => 'BREW',
            '--no-interaction' => true,
        ]);
    }

    public function testMissingArgumentsArePromptedWithExistingIntegrations(): void
    {
        $integrationsPath = app_path('PromptIntegrations');
        $files = new Filesystem;
        $files->deleteDirectory($integrationsPath);
        $files->ensureDirectoryExists($integrationsPath . '/GitHub');
        $files->ensureDirectoryExists($integrationsPath . '/Stripe');
        $this->generatedDirectories[] = $integrationsPath;
        config()->set('saloon.integrations_path', $integrationsPath);
        config()->set('saloon.integrations_namespace', 'App\PromptIntegrations');

        $input = (new ConsoleInput)
            ->choice('What is the related integration?', 'Stripe', ['GitHub', 'Stripe'])
            ->answer('What should the Saloon request be named?', 'CreatePayment')
            ->choice(
                'What method should the Saloon request send?',
                'POST',
                ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'CONNECT', 'TRACE', 'QUERY'],
            );

        $this->artisan('saloon:request', input: $input)
            ->assertSuccessful();

        $contents = $this->generatedFile($integrationsPath . '/Stripe/Requests/CreatePayment.php');

        $this->assertStringContainsString('namespace App\PromptIntegrations\Stripe\Requests;', $contents);
        $this->assertStringContainsString('protected Method $method = Method::POST;', $contents);
    }

    public function testAllSupportingTypesCanBeGenerated(): void
    {
        $commands = [
            'saloon:auth' => ['Auth', 'ApiKeyAuthenticator', 'Auth/ApiKeyAuthenticator.php'],
            'saloon:plugin' => ['Plugins', 'SignsRequests', 'Plugins/SignsRequests.php'],
            'saloon:response' => ['Responses', 'GitHubResponse', 'Responses/GitHubResponse.php'],
        ];

        foreach ($commands as $command => [$directory, $name, $relativePath]) {
            $this->artisan($command, [
                'integration' => 'GitHub',
                'name' => $name,
                '--no-interaction' => true,
            ])->assertSuccessful();

            $contents = $this->generatedFile(app_path('Http/Integrations/GitHub/' . $relativePath));

            $this->assertStringContainsString("namespace App\\Http\\Integrations\\GitHub\\{$directory};", $contents);
        }
    }

    public function testCustomIntegrationDirectoryUsesItsComposerNamespace(): void
    {
        $files = new Filesystem;
        $manifest = base_path('composer.json');
        $original = $files->get($manifest);
        $loader = Composer::getLoader();
        $this->beforeApplicationDestroyed(static function () use ($files, $manifest, $original, $loader): void {
            Composer::setLoader($loader);
            $files->put($manifest, $original);
        });
        $composer = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
        $composer['autoload']['psr-4']['Domain\Integrations\\'] = 'domains/integrations/';
        $files->put($manifest, json_encode($composer, JSON_THROW_ON_ERROR));
        $custom = clone $loader;
        $custom->addPsr4('Domain\Integrations\\', base_path('domains/integrations'));
        Composer::setLoader($custom);
        $this->generatedDirectories[] = base_path('domains/integrations');

        config()->set('saloon.integrations_path', base_path('domains/integrations'));
        config()->set('saloon.integrations_namespace', 'Domain\Integrations');

        $this->artisan('saloon:connector', [
            'integration' => 'Stripe',
            'name' => 'StripeConnector',
            '--no-interaction' => true,
        ])->assertSuccessful();

        $path = base_path('domains/integrations/Stripe/StripeConnector.php');
        $contents = $this->generatedFile($path);

        $this->assertStringContainsString('namespace Domain\Integrations\Stripe;', $contents);
    }

    #[DataProvider('integrationsPathsInsideTheAppDirectory')]
    public function testAnIntegrationsPathInsideTheAppDirectoryDeterminesTheNamespace(string $relativePath, string $namespace): void
    {
        $integrationsPath = app_path($relativePath);
        config()->set('saloon.integrations_path', $integrationsPath);
        $this->generatedDirectories[] = $integrationsPath . '/Stripe';

        $this->artisan('saloon:connector', [
            'integration' => 'Stripe',
            'name' => 'StripeConnector',
            '--no-interaction' => true,
        ])->assertSuccessful();

        $contents = $this->generatedFile($integrationsPath . '/Stripe/StripeConnector.php');

        $this->assertStringContainsString("namespace {$namespace};", $contents);
    }

    /**
     * Get integrations paths inside the app directory and their generated namespaces.
     *
     * @return array<string, array{string, string}>
     */
    public static function integrationsPathsInsideTheAppDirectory(): array
    {
        return [
            'application directory' => ['', 'App\Stripe'],
            'subdirectory' => ['Integrations', 'App\Integrations\Stripe'],
            'path with dot segments' => ['Http/../Integrations', 'App\Integrations\Stripe'],
        ];
    }

    #[DataProvider('integrationsPathsOutsideTheAppDirectory')]
    public function testAnIntegrationsPathOutsideTheAppDirectoryRequiresANamespace(string $relativePath): void
    {
        config()->set('saloon.integrations_path', base_path($relativePath));
        $this->generatedDirectories[] = base_path('app-other');

        try {
            (void) $this->artisan('saloon:connector', [
                'integration' => 'Stripe',
                'name' => 'StripeConnector',
                '--no-interaction' => true,
            ]);
            $this->fail('The missing integrations namespace was not rejected.');
        } catch (LogicException $exception) {
            $this->assertSame(
                'The [saloon.integrations_namespace] configuration value is required when the integrations path is outside the application directory.',
                $exception->getMessage(),
            );
        }

        $this->assertDirectoryDoesNotExist(base_path('app-other'));
    }

    /**
     * Get integrations paths, relative to the base path, that are outside the app directory.
     *
     * @return array<string, array{string}>
     */
    public static function integrationsPathsOutsideTheAppDirectory(): array
    {
        return [
            'sibling whose name starts with the app directory name' => ['app-other/Integrations'],
            'dot segments leaving the app directory' => ['app/../app-other/Integrations'],
        ];
    }

    public function testFullClassOverridesIntegrationDefaults(): void
    {
        $this->artisan('saloon:response', [
            'integration' => 'Stripe',
            'name' => 'App\Responses\StripeResponse',
            '--no-interaction' => true,
        ])->assertSuccessful();

        $contents = $this->generatedFile(app_path('Responses/StripeResponse.php'));
        $this->assertStringContainsString('namespace App\Responses;', $contents);
    }

    public function testMismatchedNamespaceAndDirectoryAreRejected(): void
    {
        config()->set('saloon.integrations_path', app_path('Integrations'));
        config()->set('saloon.integrations_namespace', 'App\Integrations\Other');

        $this->artisan('saloon:request', [
            'integration' => 'Stripe',
            'name' => 'Payments/CreatePayment',
            '--method' => 'POST',
            '--no-interaction' => true,
        ])->assertFailed()->assertOutputContains('saloon.integrations_namespace');

        $this->assertFileDoesNotExist(app_path('Integrations/Other/Stripe/Requests/Payments/CreatePayment.php'));
        $this->assertFileDoesNotExist(app_path('Integrations/Stripe/Requests/Payments/CreatePayment.php'));
    }

    public function testPublishedStubOverridesThePackageStub(): void
    {
        $stubPath = base_path('stubs/saloon.response.stub');
        $files = new Filesystem;
        $files->ensureDirectoryExists(dirname($stubPath));
        $files->put($stubPath, <<<'PHP'
<?php

declare(strict_types=1);

namespace {{ namespace }};

class {{ class }}
{
    public const string SOURCE = 'published';
}
PHP);
        $this->generatedFiles[] = $stubPath;

        $this->artisan('saloon:response', [
            'integration' => 'Stripe',
            'name' => 'StripeResponse',
            '--no-interaction' => true,
        ])->assertSuccessful();

        $contents = $this->generatedFile(app_path('Http/Integrations/Stripe/Responses/StripeResponse.php'));

        $this->assertStringContainsString("public const string SOURCE = 'published';", $contents);
    }

    public function testConnectorIsGeneratedInModuleWithRelativeOrFallbackIntegrationPath(): void
    {
        $module = $this->createTemporaryModule();

        config()->set('saloon.integrations_path', app_path('Integrations'));
        config()->set('saloon.integrations_namespace', null);

        $this->artisan('saloon:connector', [
            'integration' => 'Stripe',
            'name' => 'StripeConnector',
            '--module' => $module->name,
            '--no-interaction' => true,
        ])->assertSuccessful();

        $contents = $this->generatedFile($module->sourcePath('Integrations/Stripe/StripeConnector.php'));
        $this->assertStringContainsString('namespace Modules\Shop\Integrations\Stripe;', $contents);

        config()->set('saloon.integrations_path', base_path('external-integrations'));
        config()->set('saloon.integrations_namespace', 'ExternalIntegrations');

        $this->artisan('saloon:connector', [
            'integration' => 'GitHub',
            'name' => 'GitHubConnector',
            '--module' => $module->name,
            '--no-interaction' => true,
        ])->assertSuccessful();

        $fallbackContents = $this->generatedFile($module->sourcePath('Http/Integrations/GitHub/GitHubConnector.php'));
        $this->assertStringContainsString('namespace Modules\Shop\Http\Integrations\GitHub;', $fallbackContents);
    }

    /**
     * Read and validate a generated PHP file.
     */
    protected function generatedFile(string $path): string
    {
        $this->generatedFiles[] = $path;

        $process = new Process([PHP_BINARY, '-l', $path]);
        $process->mustRun();

        return (new Filesystem)->get($path);
    }
}
