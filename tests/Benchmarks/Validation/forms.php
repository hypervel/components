#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\CoordinatorManager;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\HttpServer\Server;
use Hypervel\Testbench\Bootstrapper;
use Hypervel\Testbench\Foundation\Application;
use Hypervel\Tests\Benchmarks\Http\Fixtures\NullResponse;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use Hypervel\Tests\Benchmarks\Validation\Fixtures\BenchmarkFormRequest;
use Hypervel\Validation\ValidationData;
use Hypervel\Validation\ValidationRuleParser;
use Hypervel\Validation\Validator;
use Swoole\Coroutine;
use Swoole\Http\Request;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

Bootstrapper::bootstrap();
$application = Application::create(options: ['load_environment_variables' => false]);

try {
    $application->make('router')->post('/form', static fn (BenchmarkFormRequest $request): array => $request->validated());
    $server = new Server($application);
    $server->bootstrapForServer('http');
    CoordinatorManager::until(Constants::WORKER_START)->resume();

    $factory = $application->make('validator');
    $row = ['name' => 'Al', 'count' => 2, 'active' => true];
    $inputs = [
        'flat' => $row,
        'list' => $row,
        'conditional' => $row,
        'wildcard' => ['rows' => array_fill(0, 50, $row)],
        'missing' => ['name' => null],
        'escaped' => ['name.here' => 'Al', 'count*' => 2, 'active' => true],
    ];

    $scenarios = [];

    foreach ($inputs as $shape => $data) {
        $request = Request::create();
        $body = json_encode($data + ['ignored' => 'x'], JSON_THROW_ON_ERROR);
        $raw = "POST /form HTTP/1.1\r\nHost: example.test\r\nShape: {$shape}\r\nContent-Type: application/json\r\n"
            . "Accept: application/json\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}";

        if ($request->parse($raw) !== strlen($raw) || ! $request->isCompleted()) {
            throw new RuntimeException("Unable to parse the {$shape} request.");
        }

        $response = new NullResponse;
        $serve = static fn () => $server->onRequest($request, $response);
        $scenarios["request-{$shape}"] = static function (int $operations) use ($serve): void {
            for ($index = 0; $index < $operations; ++$index) {
                $coroutine = Coroutine::create($serve);

                if (Coroutine::exists($coroutine)) {
                    Coroutine::join([$coroutine]);
                }
            }
        };

        MicroBenchmark::runInCoroutine(static fn () => $scenarios["request-{$shape}"](1));
        if ($response->status !== 200 || json_decode($response->content, true, flags: JSON_THROW_ON_ERROR) !== $data) {
            throw new RuntimeException("Unexpected response for the {$shape} form.");
        }

        $rules = BenchmarkFormRequest::declarations($shape);
        $validator = $factory->make($data, $rules);
        if ($validator->validated() !== $data) {
            throw new RuntimeException("Unexpected validated data for the {$shape} form.");
        }

        $input = ValidationData::encodeKeys($data);
        // A Validator subclass would switch to delegated checks. Bind to the real instance instead.
        $compile = Closure::bind(function () {
            return $this->compileRules();
        }, $validator, Validator::class);
        $execute = Closure::bind(function (): void {
            $this->executeCompiledPlans($this->compiledPlans, []);
        }, $validator, Validator::class);

        foreach ([
            'setup' => static fn () => $factory->make($data, $rules),
            'expand' => static fn () => (new ValidationRuleParser($input))->explode(ValidationRuleParser::filterConditionalRules($rules, $input)),
            'compile' => $compile,
            'execute' => $execute,
            'validated' => static fn () => $validator->validated(),
            'complete' => static fn () => $factory->make($data, $rules)->validated(),
        ] as $phase => $callback) {
            $scenarios["{$phase}-{$shape}"] = static function (int $operations) use ($callback): void {
                for ($index = 0; $index < $operations; ++$index) {
                    $callback();
                }
            };
        }
    }

    MicroBenchmark::run($scenarios);
} finally {
    try {
        $application->terminate();
    } finally {
        HandleExceptions::release($application);
    }
}
