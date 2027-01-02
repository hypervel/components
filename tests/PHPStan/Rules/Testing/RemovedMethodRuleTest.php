<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing;

use Hypervel\PHPStan\Rules\RemovedMethodRule;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

use function dirname;

/** @extends RuleTestCase<RemovedMethodRule> */
class RemovedMethodRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new RemovedMethodRule(self::getContainer()->getByType(ReflectionProvider::class));
    }

    public function testPointsQueueListenersToTheirEventClasses(): void
    {
        $this->analyse([__DIR__ . '/data/queue-monitor.php'], [
            ['before() was removed. Listen for JobProcessing on the event dispatcher.', 12],
            ['exceptionOccurred() was removed. Listen for JobExceptionOccurred on the event dispatcher.', 13],
            ['stopping() was removed. Listen for WorkerStopping on the event dispatcher.', 14],
            ['starting() was removed. Listen for WorkerStarting on the event dispatcher.', 15],
        ]);
    }

    public function testSuggestsReplacementsOnlyForRemovedConsoleCalls(): void
    {
        $replacement = 'Use $this->artisan() on the test case. It runs immediately and returns a CommandResult.';
        $client = 'Register a client resolver with DatabaseCliManager::extend() during boot.';

        $this->analyse([__DIR__ . '/data/console-results.php'], [
            ['Hypervel\Testbench\artisan() was removed. ' . $replacement, 22],
            ['withoutMockingConsoleOutput() was removed. ' . $replacement, 23],
            ['mockArtisan() was removed. ' . $replacement, 24],
            ['expectsOutput() was removed. Use assertLine(), assertLinesInOrder() or assertHasOutput().', 25],
            ['assertOk() was removed. Use assertSuccessful().', 26],
            ['expectspromptsinfo() was removed. Use assertPromptsInfo().', 30],
            ['getCommand() was removed. ' . $client, 40],
            ['commandArguments() was removed. ' . $client, 41],
            ['commandEnvironment() was removed. ' . $client, 42],
            ['resolveMigrationConnectionName() was removed. Inject MigrationTarget and call resolve() to get the migration connection name.', 43],
            ['starting() was removed. Declare commands with $this->commands() in a service provider or listen for ArtisanStarting.', 48],
            ['discoveredCommands() was removed. Read the registered commands with all().', 49],
            ['beforeLoadingRoutes() was removed. Inject Routing and call beforeLoadingRoutes().', 50],
            ['flushState() was removed. Create a fresh application. Bootstrap settings belong to the application.', 52],
            ['setRootControllerNamespace() was removed. Use a fully qualified controller class in action().', 53],
            ['explicitApplicationBasePath() was removed. Testbench reads APP_BASE_PATH at startup. Use $app->basePath() for the active directory.', 54],
            ['alreadyExists() was removed. Use queueFile() to check for collisions before writing.', 59],
            ['resolveStubPath() was removed. Pass the shipped file to $paths->stub().', 60],
            ['pathsToPublish() was removed. Inject ProviderRegistrations and call pathsToPublish().', 65],
            ['dontUpdateMigrationDates() was removed. Set database.migrations.update_date_on_publish to false before providers boot.', 67],
            ['resolveEventsUsing() was removed. Bind the events dispatcher on the test application.', 68],
            ['publishableMigrationPaths() was removed. Use ProviderRegistrations::updatesMigrationDates($source).', 69],
        ]);
    }

    public function testSuggestsReplacementsForRemovedHttpMailAndPrivacyMethods(): void
    {
        $this->analyse([__DIR__ . '/data/response-assertions.php'], [
            ['assertSessionHasAll() was removed. Pass the array to assertSessionHas().', 19],
            ['assertViewHasAll() was removed. Pass the array to assertViewHas().', 20],
            ['assertViewHasAll() was removed. Pass the array to assertViewHas().', 21],
            ['collect() was removed. Read the value with json().', 22],
            ['decodeResponseJson() was removed. Use json() or the JSON assertions on the response.', 24],
            ['assertHasTo() was removed. Use assertTo() for one recipient.', 29],
            ['disableCookieEncryption() was removed. Set plain values with withUnencryptedCookie() or withUnencryptedCookies().', 34],
            ['followingRedirects() was removed. Check the destination with assertRedirect() or redirectTarget(), then make the next request explicitly.', 35],
            ['hasAll() was removed. Call has() for each property.', 40],
            ['missingAll() was removed. Call missing() for each property.', 41],
            ['whereAll() was removed. Call where() for each property.', 42],
            ['whereAllType() was removed. Call whereType() for each property.', 43],
            ['dontFlash() was removed. Configure app.sensitive_fields in config/app.php.', 48],
            ['hideRequestHeaders() was removed. Configure app.sensitive_fields in config/app.php.', 49],
            ['hideRequestParameters() was removed. Configure app.sensitive_fields in config/app.php.', 50],
            ['hideResponseParameters() was removed. Configure app.sensitive_fields in config/app.php.', 51],
            ['dontTruncateRequestExceptions() was removed. Inspect the response on the request exception. HTTP error messages omit response bodies.', 52],
            ['truncateExceptionsAt() was removed. Inspect the response on the request exception. HTTP error messages omit response bodies.', 57],
            ['dontTruncateExceptions() was removed. Inspect the response on the request exception. HTTP error messages omit response bodies.', 58],
            ['truncate() was removed. Inspect the response on the request exception. HTTP error messages omit response bodies.', 59],
            ['assertSessionHasErrorsIn() was removed. Use assertSessionHasErrors($errors, errorBag: $errorBag).', 64],
            ['assertJsonValidationErrorFor() was removed. Use assertJsonValidationErrors($key).', 65],
            ['assertValid() was removed. Use assertJsonMissingValidationErrors() or assertSessionDoesntHaveErrors().', 66],
            ['assertInvalid() was removed. Use assertJsonValidationErrors() or assertSessionHasErrors().', 67],
            ['assertOnlyInvalid() was removed. Use assertOnlyJsonValidationErrors() or assertSessionHasOnlyErrors().', 68],
            ['handleExceptions() was removed. Use withoutExceptionHandling($exceptions).', 77],
            ['handleValidationExceptions() was removed. Use withoutExceptionHandling([ValidationException::class]).', 78],
            ['assertDoesntThrow() was removed. Run the code directly. PHPUnit reports any uncaught exception.', 79],
            ['assertFileDoesNotContains() was removed. Use assertFileNotContains().', 80],
            ['assertFilenameDoesNotExists() was removed. Use assertFilenameNotExists().', 81],
            ['assertMigrationFileDoesNotContains() was removed. Use assertMigrationFileNotContains().', 82],
            ['assertMigrationFileDoesNotExists() was removed. Use assertMigrationFileNotExists().', 83],
            ['swap() was removed. Use instance() on the test case.', 84],
            ['assertRedirectBackWithErrors() was removed. Use assertRedirectBack()->assertSessionHasErrors().', 85],
            ['assertRedirectBackWithoutErrors() was removed. Use assertRedirectBack()->assertSessionHasNoErrors().', 86],
            ['factory() was removed. Inject Hypervel\Contracts\View\Factory into the component.', 94],
            ['resolveView() was removed. Use render() for the view or Blade::renderComponent() for the HTML.', 95],
            ['ignoredParameterNames() was removed. Component tags separate constructor arguments from HTML attributes.', 96],
            ['setPath() was removed. Pass the source path to compile().', 101],
            ['sanitizeComponentAttribute() was removed. Pass raw values. The attribute bag escapes them on output.', 102],
            ['compileEndOnce() was removed. Compile the complete @once block with compileString().', 103],
            ['forgetCompiledPath() was removed. Use Blade::renderUncached() for one-off templates.', 104],
            ['hasRenderedOnce() was removed. Use markAsRenderedOnce() to check and mark in one call.', 105],
            ['getFragment() was removed. Read getFragments()[$name] ?? $default for captured content.', 106],
            ['compileTags() was removed. Use BladeCompiler::compileString() to compile the complete template.', 107],
            ['compileSlots() was removed. Use BladeCompiler::compileString() to compile the complete template.', 108],
        ]);
    }

    public function testNamesTheReplacementForRemovedStaticAccess(): void
    {
        // RemovedClassRule reports the classes imported by name, once at their imports.
        $this->analyse([__DIR__ . '/data/removed-static-access.php'], [
            ['current() was removed. Inject Hypervel\Doctor\EnvironmentMode.', 19],
            ['fromHypervelEnvironment() was removed. Use EnvironmentMode::forEnvironment() with the doctor.environments settings.', 20],
            ['redisConnections() was removed. Inject Hypervel\Doctor\Support\RedisConnections and call names().', 26],
            ['Hypervel\Doctor\Facades\Doctor was removed. Inject Hypervel\Doctor\Doctor.', 34],
            ['Hypervel\JmesPath\Factory was removed. Inject Hypervel\JmesPath\JmesPath.', 35],
            ['Hypervel\Doctor\Facades\Doctor was removed. Inject Hypervel\Doctor\Doctor.', 36],
        ]);
    }

    public function testCacheReplacementsDoNotAffectStoreMethods(): void
    {
        $this->analyse([__DIR__ . '/data/cache-calls.php'], [
            ['cache() was removed. Inject the cache repository or use store() on the cache factory.', 14],
            ['driver() was removed. Use store().', 15],
            ['driver() was removed. Use store().', 16],
            ['forever() was removed. Use put() with ttl: null.', 17],
            ['setDefaultCacheTime() was removed. Use an explicit lifetime on each write.', 18],
            ['tags() was removed. Pass tags: [...] when writing, read by key and use invalidateTags([...]) to invalidate.', 21],
            ['decrement() was removed. Pass a negative amount to increment().', 22],
            ['setStore() was removed. Create a repository for the new store with CacheManager::repository().', 23],
            ['resolve() was removed. Use store() for a named cache store.', 26],
        ]);
    }

    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__, 4) . '/src/phpstan/tests.neon'];
    }
}
