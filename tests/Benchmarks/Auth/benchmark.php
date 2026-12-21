#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Auth\Access\Events\GateEvaluated;
use Hypervel\Auth\Access\Gate;
use Hypervel\Container\Container;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Events\Dispatcher;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

class DocumentPolicy
{
    /**
     * Allow guests to view a document.
     */
    public function view(?stdClass $user): bool
    {
        return true;
    }

    /**
     * Require a user to edit a document.
     */
    public function edit(stdClass $user): bool
    {
        return true;
    }

    /**
     * Allow guests to view the document history.
     */
    public function viewHistory(?stdClass $user): bool
    {
        return true;
    }
}

$container = new Container;
$container->instance(DispatcherContract::class, new Dispatcher($container));
$user = new stdClass;
$document = new stdClass;
$gate = new Gate($container, static fn () => $user);
$gate->policy(stdClass::class, DocumentPolicy::class);
$gate->define('read', DocumentPolicy::class . '@view');
$gate->define('edit', DocumentPolicy::class . '@edit');
$gate->define('preview', static fn (?stdClass $user): bool => true);
$guest = $gate->forUser(null);

$check = static fn (Gate $gate, string $ability, array $arguments = []): Closure => static function (int $operations) use ($gate, $ability, $arguments): void {
    for ($index = 0; $index < $operations; ++$index) {
        $gate->allows($ability, $arguments);
    }
};

$observed = new Container;
$events = new Dispatcher($observed);
$events->listen(GateEvaluated::class, static function (): void {});
$observed->instance(DispatcherContract::class, $events);
$observedGate = new Gate($observed, static fn () => $user, $gate->abilities());

MicroBenchmark::run([
    'class' => $check($gate, 'read'),
    'closure' => $check($gate, 'preview'),
    'undefined' => $check($gate, 'missing'),
    'guest-class' => $check($guest, 'read'),
    'guest-denied' => $check($guest, 'edit'),
    'guest-closure' => $check($guest, 'preview'),
    'policy' => $check($gate, 'view', [$document]),
    'policy-dashed' => $check($gate, 'view-history', [$document]),
    'guest-policy' => $check($guest, 'view', [$document]),
    'listener' => $check($observedGate, 'preview'),
    'for-user' => static function (int $operations) use ($gate, $user): void {
        for ($index = 0; $index < $operations; ++$index) {
            $gate->forUser($user)->allows('read');
        }
    },
    'rotating' => static function (int $operations) use ($gate, $document): void {
        for ($index = 0; $index < $operations; ++$index) {
            $gate->allows('missing-' . ($index % 2048), [$document]);
        }
    },
]);
