<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation;

use Exception;
use Hypervel\Auth\Access\AuthorizationException;
use Hypervel\Auth\Access\Response;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Debug\ShouldntReport;
use Hypervel\Contracts\Http\Kernel as HttpKernel;
use Hypervel\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Hypervel\Contracts\Support\Responsable;
use Hypervel\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Hypervel\Foundation\Http\Middleware\TrimStrings;
use Hypervel\Http\Client\RequestException;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\Middleware\PrefersJsonResponses;
use Hypervel\Http\Request;
use Hypervel\Routing\ResponseFactory;
use Hypervel\Support\Facades\Config;
use Hypervel\Support\Facades\Http;
use Hypervel\Support\Facades\Log;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Lottery;
use Hypervel\Testbench\TestCase;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\Process\PhpProcess;
use Throwable;

use function json_encode;

class ExceptionHandlerTest extends TestCase
{
    public function testValidationRedirectStaysOnTheRequestOrigin(): void
    {
        Route::post('submit', static fn (Request $request) => $request->validate(['name' => ['required']]))
            ->middleware('web');

        $this->post('submit', [], ['Accept' => 'text/html', 'Referer' => 'https://other.test/form'])
            ->assertRedirect('/')
            ->assertSessionHasErrors('name');
    }

    public function testItRendersAuthorizationExceptions(): void
    {
        Route::get('test-route', fn () => Response::deny('expected message', 321)->authorize());

        // HTTP request...
        $this->get('test-route')
            ->assertStatus(403)
            ->assertSeeText('expected message');

        // JSON request...
        $this->getJson('test-route')
            ->assertStatus(403)
            ->assertExactJson([
                'message' => 'expected message',
            ]);
    }

    #[TestWith([false, true], 'accepted')]
    #[TestWith([true, true], 'accepted and mapped')]
    #[TestWith([true, false], 'rejected and mapped')]
    public function testCancellationCleanupIsReportedOnceAcrossMiddlewareAndKernel(bool $mapped, bool $accepted): void
    {
        $failure = new RuntimeException('cleanup failed', 0, new CanceledException('canceled'));
        $handler = $this->app->make(ExceptionHandler::class);
        $reported = [];
        $policyEvaluations = 0;

        Lottery::forceResultWithSequence([$accepted, ! $accepted], static fn (): bool => ! $accepted);
        $handler->throttleUsing(function (Throwable $exception) use (&$policyEvaluations): Lottery {
            ++$policyEvaluations;

            return Lottery::odds(1, 1000);
        });

        if ($mapped) {
            $handler->map(RuntimeException::class, static fn (RuntimeException $exception): Exception => new Exception('mapped cleanup', 0, $exception));
        }

        $handler->reportable(static function (Throwable $exception) use (&$reported): void {
            $reported[] = $exception;
        }, skipDefaultLog: true);

        Route::get('canceled', static fn (): never => throw $failure)
            ->middleware([TrimStrings::class, ConvertEmptyStringsToNull::class]);

        try {
            $this->app->make(HttpKernel::class)->handle(Request::create('/canceled'));
            $this->fail('The cancellation was not preserved.');
        } catch (Throwable $exception) {
            $this->assertSame($failure, $exception);
        }

        // The native server also reports the escaping exception before containing it.
        $handler->report($failure);

        $this->assertSame($accepted, $handler->shouldReport($failure));
        $this->assertSame(1, $policyEvaluations);
        $this->assertCount((int) $accepted, $reported);

        if ($accepted) {
            $this->assertSame($failure, $mapped ? $reported[0]->getPrevious() : $reported[0]);
        }
    }

    public function testItDoesntReportExceptionsWithShouldntReportInterface(): void
    {
        Config::set('app.debug', true);
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $e) use (&$reported) {
            $reported[] = $e;
        });

        $exception = new class extends Exception implements ShouldntReport, Responsable {
            public function toResponse(Request $request): SymfonyResponse
            {
                return response('shouldnt report', 500);
            }
        };

        Route::get('test-route', fn () => throw $exception);

        $this->getJson('test-route')
            ->assertStatus(500)
            ->assertSee('shouldnt report');

        $this->assertSame([], $reported);
    }

    public function testItRendersAuthorizationExceptionsWithCustomStatusCode(): void
    {
        Route::get('test-route', fn () => Response::deny('expected message', 321)->withStatus(404)->authorize());

        // HTTP request...
        $this->get('test-route')
            ->assertStatus(404)
            ->assertSeeText('Not Found');

        // JSON request...
        $this->getJson('test-route')
            ->assertStatus(404)
            ->assertExactJson([
                'message' => 'expected message',
            ]);
    }

    public function testItRendersAuthorizationExceptionsWithStatusCodeTextWhenNoMessageIsSet(): void
    {
        Route::get('test-route', fn () => Response::denyWithStatus(404)->authorize());

        // HTTP request...
        $this->get('test-route')
            ->assertStatus(404)
            ->assertSeeText('Not Found');

        // JSON request...
        $this->getJson('test-route')
            ->assertStatus(404)
            ->assertExactJson([
                'message' => 'Not Found',
            ]);

        Route::get('test-route', fn () => Response::denyWithStatus(418)->authorize());

        // HTTP request...
        $this->get('test-route')
            ->assertStatus(418)
            ->assertSeeText("I'm a teapot", escape: false);

        // JSON request...
        $this->getJson('test-route')
            ->assertStatus(418)
            ->assertExactJson([
                'message' => "I'm a teapot",
            ]);
    }

    public function testItRendersAuthorizationExceptionsWithStatusButWithoutResponse(): void
    {
        Route::get('test-route', fn () => throw (new AuthorizationException)->withStatus(418));

        // HTTP request...
        $this->get('test-route')
            ->assertStatus(418)
            ->assertSeeText("I'm a teapot", escape: false);

        // JSON request...
        $this->getJson('test-route')
            ->assertStatus(418)
            ->assertExactJson([
                'message' => "I'm a teapot",
            ]);
    }

    public function testItHasFallbackErrorMessageForUnknownStatusCodes(): void
    {
        Route::get('test-route', fn () => throw (new AuthorizationException)->withStatus(399));

        // HTTP request...
        $this->get('test-route')
            ->assertStatus(399)
            ->assertSeeText('Whoops, looks like something went wrong.');

        // JSON request...
        $this->getJson('test-route')
            ->assertStatus(399)
            ->assertExactJson([
                'message' => 'Whoops, looks like something went wrong.',
            ]);
    }

    public function testItReturns400CodeOnMalformedRequests(): void
    {
        // HTTP request...
        $this->post('test-route', ['_method' => '__construct'])
            ->assertStatus(400)
            ->assertSeeText('Bad Request'); // see https://github.com/symfony/symfony/blob/1d439995eb6d780531b97094ff5fa43e345fc42e/src/Symfony/Component/ErrorHandler/Resources/views/error.html.php#L12

        // JSON request...
        $this->postJson('test-route', ['_method' => '__construct'])
            ->assertStatus(400)
            ->assertExactJson([
                'message' => 'Bad request.',
            ]);
    }

    public function testItHandlesMalformedErrorViewsInProduction(): void
    {
        Config::set('view.paths', [__DIR__ . '/Fixtures/MalformedErrorViews']);
        Config::set('app.debug', false);
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $e) use (&$reported) {
            $reported[] = $e;
        });

        try {
            $response = $this->get('foo');
        } catch (Throwable) {
            $response ??= null;
        }

        $this->assertCount(1, $reported);
        $this->assertSame('Undefined variable $foo (View: ' . __DIR__ . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR . 'MalformedErrorViews' . DIRECTORY_SEPARATOR . 'errors' . DIRECTORY_SEPARATOR . '404.blade.php)', $reported[0]->getMessage());
        $this->assertNotNull($response);
        $response->assertStatus(404);
    }

    public function testItHandlesMalformedErrorViewsInDevelopment(): void
    {
        Config::set('view.paths', [__DIR__ . '/Fixtures/MalformedErrorViews']);
        Config::set('app.debug', true);
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $e) use (&$reported) {
            $reported[] = $e;
        });

        try {
            $response = $this->get('foo');
        } catch (Throwable) {
            $response ??= null;
        }

        $this->assertCount(1, $reported);
        $this->assertSame('Undefined variable $foo (View: ' . __DIR__ . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR . 'MalformedErrorViews' . DIRECTORY_SEPARATOR . 'errors' . DIRECTORY_SEPARATOR . '404.blade.php)', $reported[0]->getMessage());
        $this->assertNotNull($response);
        $response->assertStatus(500);
    }

    public function testItUseCustomJsonResponseFactoryInExceptionHandler(): void
    {
        $this->app->singleton(ResponseFactoryContract::class, function ($app) {
            return new class($app->make('view'), $app->make('redirect')) extends ResponseFactory {
                public function json(mixed $data = [], int $status = 200, array $headers = [], int $options = 0): JsonResponse
                {
                    $msg = $data['message'] ?? $data['msg'] ?? null;
                    if ($msg) {
                        unset($data['message']);
                        $wrapData = [
                            'msg' => $msg,
                            'success' => $status >= 200 && $status < 300,
                        ] + $data;
                    } else {
                        $wrapData = [
                            'msg' => 'success',
                            'success' => true,
                            'data' => $data,
                        ];
                    }

                    return new JsonResponse($wrapData, 200, $headers, $options);
                }
            };
        });

        Route::get('test-exception', function () {
            throw new Exception('Test exception');
        });

        $response = $this->getJson('test-exception');

        $response->assertStatus(200);
        $response->assertJson([
            'msg' => 'Server Error',
            'success' => false,
        ]);
    }

    public function testItRendersAuthorizationExceptionsAsJsonUnderPrefersJsonForBroadAccept(): void
    {
        $this->app->make(HttpKernel::class)->prependMiddleware(PrefersJsonResponses::class);

        Route::get('test-route', fn () => Response::deny('expected message', 321)->authorize());

        $this->get('test-route', ['Accept' => '*/*'])
            ->assertForbidden()
            ->assertExactJson([
                'message' => 'expected message',
            ]);
    }

    public function testItStillRendersAuthorizationExceptionsAsHtmlForExplicitHtmlAcceptUnderPrefersJson(): void
    {
        $this->app->make(HttpKernel::class)->prependMiddleware(PrefersJsonResponses::class);

        Route::get('test-route', fn () => Response::deny('expected message', 321)->authorize());

        $this->get('test-route', ['Accept' => 'text/html'])
            ->assertForbidden()
            ->assertSeeText('expected message')
            ->assertHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function testItDoesNotLeakSensitiveInfoInHtmlWhenDebugIsFalse(): void
    {
        Config::set('app.debug', false);

        Route::get('test-route', fn () => throw new Exception('Super secret database password'));

        $response = $this->get('test-route');

        $response->assertStatus(500);
        $content = $response->getContent();
        $this->assertStringNotContainsString('Super secret database password', $content);
        $this->assertStringNotContainsString('Exception', $content);
        $this->assertStringNotContainsString('ExceptionHandlerTest.php', $content);
        $this->assertStringNotContainsString('Stack Trace', $content);
    }

    public function testItReportsRequestExceptions(): void
    {
        config(['logging.default' => 'test_log']);
        config(['logging.channels.test_log' => [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
        ]]);
        Log::setDefaultDriver('test_log');
        Http::fake([
            '*' => Http::response('a really long message is being returned', status: 500),
        ]);

        try {
            Http::throw()->get('http://laravel.test');
        } catch (RequestException $requestException) {
            report($requestException);
        }

        $recordedLogs = Log::getLogger()->getHandlers()[0]->getRecords();
        $this->assertCount(1, $recordedLogs);
        $this->assertSame('HTTP request returned status code 500 (GET laravel.test)', $recordedLogs[0]['message']);
    }

    public function testFatalConsoleErrorStillRunsLaterShutdownCallbacks(): void
    {
        $basePath = static::applicationBasePath();
        $process = new PhpProcess(<<<PHP
            <?php

            require 'vendor/autoload.php';

            \$app = Hypervel\\Testbench\\Foundation\\Application::create(basePath: '{$basePath}');
            \$app->make(Hypervel\\Contracts\\Console\\Kernel::class)->bootstrap();
            register_shutdown_function(static fn () => print 'cleanup ran');
            ini_set('log_errors', '0');
            ini_set('display_errors', '0');

            new class implements Countable {};
            PHP, __DIR__ . '/../../../', ['APP_RUNNING_IN_CONSOLE' => true]);

        $process->run();

        $this->assertFalse($process->isSuccessful());
        $this->assertStringContainsString('Countable::count', $process->getErrorOutput());
        $this->assertStringContainsString('cleanup ran', $process->getOutput());
    }

    #[DataProvider('exitCodesProvider')]
    public function testItReturnsNonZeroExitCodesForUncaughtExceptions(array $providers): void
    {
        $basePath = static::applicationBasePath();
        $providers = json_encode($providers);

        $process = new PhpProcess(<<<EOF
<?php

require 'vendor/autoload.php';

\$app = Hypervel\\Testbench\\Foundation\\Application::create(basePath: '{$basePath}', options: ['extra' => ['providers' => {$providers}]]);
\$app->singleton('Hypervel\\Contracts\\Debug\\ExceptionHandler', 'Hypervel\\Foundation\\Exceptions\\Handler');

\$kernel = \$app->make(Hypervel\\Contracts\\Console\\Kernel::class);

return \$kernel->call('throw-exception-command');
EOF, __DIR__ . '/../../../', ['APP_RUNNING_IN_CONSOLE' => true]);

        $process->run();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Thrown inside ThrowExceptionCommand', $process->getErrorOutput());
    }

    public static function exitCodesProvider(): array
    {
        return [
            'Failing logger' => [[Fixtures\Providers\ThrowUncaughtExceptionServiceProvider::class]],
            'Working logger' => [[Fixtures\Providers\ThrowExceptionServiceProvider::class]],
        ];
    }
}
