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
        ]);
    }

    public function testSuggestsReplacementsOnlyForRemovedConsoleCalls(): void
    {
        $replacement = 'Use $this->artisan() on the test case. It runs immediately and returns a CommandResult.';
        $client = 'Register a client resolver with DatabaseCliManager::extend() during boot.';

        $this->analyse([__DIR__ . '/data/console-results.php'], [
            ['Hypervel\Testbench\artisan() was removed. ' . $replacement, 16],
            ['withoutMockingConsoleOutput() was removed. ' . $replacement, 17],
            ['mockArtisan() was removed. ' . $replacement, 18],
            ['expectsOutput() was removed. Use assertLine(), assertLinesInOrder() or assertHasOutput().', 19],
            ['assertOk() was removed. Use assertSuccessful().', 20],
            ['expectspromptsinfo() was removed. Use assertPromptsInfo().', 24],
            ['getCommand() was removed. ' . $client, 34],
            ['commandArguments() was removed. ' . $client, 35],
            ['commandEnvironment() was removed. ' . $client, 36],
            ['resolveMigrationConnectionName() was removed. Inject MigrationTarget and call resolve() to get the migration connection name.', 37],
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
            ['assertSessionHasErrorsIn() was removed. Use assertSessionHasErrors($keys, errorBag: $errorBag).', 64],
            ['assertJsonValidationErrorFor() was removed. Use assertJsonValidationErrors($key).', 65],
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
