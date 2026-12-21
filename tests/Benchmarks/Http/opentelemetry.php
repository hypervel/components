#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Database\SQLiteConnection;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\OpenTelemetry\Instrumentation\DatabaseInstrumentation;
use Hypervel\OpenTelemetry\Instrumentation\HttpServerInstrumentation;
use Hypervel\OpenTelemetry\OpenTelemetryServiceProvider;
use Hypervel\OpenTelemetry\Support\LogContextScopeFactory;
use Hypervel\OpenTelemetry\Support\ProcessIdentity;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\Context\Context;
use Symfony\Component\HttpFoundation\Cookie;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

Bootstrapper::bootstrap();
$application = Application::create(options: ['load_environment_variables' => false]);

try {
    $application->register(OpenTelemetryServiceProvider::class);
    $application->instance(ProcessIdentity::class, ProcessIdentity::eventWorker(0));
    $config = $application->make('config');
    $options = $config->array('opentelemetry.instrumentation');
    $scenarios = [];

    foreach ([false, true] as $enabled) {
        $mode = $enabled ? 'capture' : 'default';
        $http = clone $application->make(HttpServerInstrumentation::class);
        $http->register(array_replace($options[$http::class], [
            'url_query' => $enabled,
            'request_headers' => $enabled ? ['user-agent'] : [],
            'response_headers' => $enabled ? ['x-test'] : [],
        ]));
        $capture = (new ReflectionMethod($http, 'requestTraceAttributes'))->getClosure($http);
        $responseAttributes = (new ReflectionMethod($http, 'responseTraceAttributes'))->getClosure($http);
        $methods = (new ReflectionMethod($http, 'methodAttributes'))->getClosure($http);

        foreach ([0, 1, 40] as $fields) {
            $request = Request::create('/items', server: ['HTTP_USER_AGENT' => 'test']);
            $method = $methods($request);
            $query = http_build_query(array_fill(0, $fields, 'sample'));
            $scenarios["{$mode}-query-{$fields}"] = static function (int $operations) use ($request, $query, $capture, $method): void {
                for ($index = 0; $index < $operations; ++$index) {
                    if ($query !== '') {
                        $request->server->set('QUERY_STRING', $query . '&id=' . $index);
                    }

                    $capture($request, $method);
                }
            };
        }

        foreach ([0, 8] as $cookies) {
            $response = new Response('OK', 200, ['X-Test' => 'value']);

            for ($index = 0; $index < $cookies; ++$index) {
                $response->headers->setCookie(new Cookie("item{$index}", 'example'));
            }

            $scenarios["{$mode}-cookies-{$cookies}"] = static function (int $operations) use ($responseAttributes, $response): void {
                for ($index = 0; $index < $operations; ++$index) {
                    $responseAttributes($response);
                }
            };
        }

        $config->set('opentelemetry.log_context.enabled', $enabled);
        $factory = new LogContextScopeFactory($config);
        $context = SpanContext::create(str_repeat('3', 32), str_repeat('4', 16), 1);
        $scenarios["{$mode}-logs"] = static function (int $operations) use ($factory, $context): void {
            for ($index = 0; $index < $operations; ++$index) {
                $factory->activate($context)?->close();
            }
        };
    }

    $database = $application->make(DatabaseInstrumentation::class);
    $database->register($options[$database::class]);
    $attributes = (new ReflectionMethod($database, 'attributes'))->getClosure($database);
    $queryText = (new ReflectionMethod($database, 'queryText'))->getClosure($database);

    foreach (['local' => [], 'remote' => ['host' => 'primary', 'port' => 3306]] as $name => $settings) {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'), 'items', '', ['driver' => 'sqlite'] + $settings);
        $scenarios["database-{$name}"] = static function (int $operations) use ($attributes, $connection): void {
            for ($index = 0; $index < $operations; ++$index) {
                $attributes($connection, 'write', 'SELECT', null);
            }
        };
    }

    foreach (['short' => 'select * from products where id = ', 'long' => str_repeat('é', 501), 'invalid' => "a\xffb"] as $name => $text) {
        $scenarios["text-{$name}"] = static function (int $operations) use ($queryText, $text): void {
            for ($index = 0; $index < $operations; ++$index) {
                $queryText($text . $index);
            }
        };
    }

    $storage = Context::storage();
    $context = $storage->current();
    $scenarios['context-current'] = static function (int $operations) use ($storage): void {
        for ($index = 0; $index < $operations; ++$index) {
            $storage->current();
        }
    };
    $scenarios['context-attach'] = static function (int $operations) use ($storage, $context): void {
        for ($index = 0; $index < $operations; ++$index) {
            $storage->attach($context)->detach();
        }
    };

    MicroBenchmark::run($scenarios);
} finally {
    try {
        $application->terminate();
    } finally {
        HandleExceptions::release($application);
    }
}
