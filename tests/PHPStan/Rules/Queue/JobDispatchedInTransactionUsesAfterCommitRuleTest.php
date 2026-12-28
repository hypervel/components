<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Queue;

use Hypervel\Container\Container;
use Hypervel\PHPStan\Rules\Queue\JobDispatchedInTransactionUsesAfterCommitRule;
use Hypervel\PHPStan\Support\ConfigParser;
use Hypervel\PHPStan\Support\ConstructorParser;
use Hypervel\PHPStan\Support\RuntimeInputs;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

use function dirname;
use function str_replace;

/** @extends RuleTestCase<JobDispatchedInTransactionUsesAfterCommitRule> */
class JobDispatchedInTransactionUsesAfterCommitRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        // A new rule reads the queue routes a test binds; the container's rule keeps the first routes it reads.
        $container = self::getContainer();

        return new JobDispatchedInTransactionUsesAfterCommitRule(
            $container->getByType(ReflectionProvider::class),
            $container->getByType(ConfigParser::class),
            $container->getByType(InitializerExprTypeResolver::class),
            $container->getByType(ConstructorParser::class),
            $container->getByType(RuntimeInputs::class),
        );
    }

    public function testRule(): void
    {
        $message = "Job Hypervel\\Tests\\PHPStan\\Rules\\Queue\\Data\\NotifyOwner is dispatched inside a transaction without deferring until commit.\n    💡 Call afterCommit() on the dispatch, implement ShouldQueueAfterCommit, or enable after_commit on the queue connection.";

        $this->analyse([__DIR__ . '/data/transaction-dispatch.php'], [
            [$message, 43],
            [$message, 47],
            [$message, 51],
            [$message, 54],
            [$message, 77],
            [$message, 119],
            [str_replace('NotifyOwner', 'DatabaseQueuedJob', $message), 131],
            [str_replace('NotifyOwner', 'DatabaseQueuedJob', $message), 135],
            [str_replace('NotifyOwner', 'QueueableNotifyOwner', $message), 167],
            [str_replace('Hypervel\Tests\PHPStan\Rules\Queue\Data\NotifyOwner', 'Hypervel\Queue\CallQueuedClosure', $message), 179],
            [$message, 187],
            [str_replace('NotifyOwner', 'DatabaseQueuedJob', $message), 193],
            [str_replace('NotifyOwner', 'SyncAttributeJob', $message), 213],
            [str_replace('NotifyOwner', 'RedisPropertyJob', $message), 214],
            [str_replace('NotifyOwner', 'ConstructorQueueJob', $message), 302],
            [$message, 341],
            [$message, 342],
            [$message, 343],
        ]);
    }

    public function testAfterCommitContract(): void
    {
        // Hypervel: a deliberate beforeCommit() or $afterCommit = false is respected, unlike upstream,
        // which reports both.
        $this->analyse([__DIR__ . '/data/transaction-aftercommit-contract.php'], []);
    }

    public function testQueueForwardsMayChooseTheConnection(): void
    {
        $container = Container::getInstance();
        $routes = $container->make('queue.routes');
        $forwardingRoutes = clone $routes;
        $forwardingRoutes->forward('default', connection: 'sync');
        $container->instance('queue.routes', $forwardingRoutes);

        try {
            $this->analyse([__DIR__ . '/data/transaction-forwards.php'], [
                [
                    "Job Hypervel\\Tests\\PHPStan\\Rules\\Queue\\Data\\QueueableNotifyOwner is dispatched inside a transaction without deferring until commit.\n    💡 Call afterCommit() on the dispatch, implement ShouldQueueAfterCommit, or enable after_commit on the queue connection.",
                    12,
                ],
            ]);
        } finally {
            $container->instance('queue.routes', $routes);
        }
    }

    /** @return string[] */
    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__, 2) . '/phpstan-tests.neon'];
    }
}
