<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules;

use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Console\ClearCommand;
use Hypervel\Console\CommandMutex;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\Repository;
use Hypervel\Horizon\Supervisor;
use Hypervel\Queue\Middleware\WithoutOverlapping;
use Hypervel\Support\Facades\Cache;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

use function array_any;

/** @implements Rule<CallLike> */
#[RegisteredRule(level: 0)]
class RemovedMethodRule implements Rule
{
    private const array FUNCTIONS = [
        'object_get' => 'Read the property directly and use ?? for a default.',
        'optional' => 'Use ?-> for nullable objects, ?? for array keys or an explicit null check for callbacks.',
        'throw_if' => 'Use an if statement and throw the exception directly.',
        'throw_unless' => 'Negate the condition in an if statement and throw the exception directly.',
    ];

    /** @var array<string, array{list<class-string>, string}> */
    private const array METHODS = [
        'create' => [[CommandMutex::class, EventMutex::class], 'Use acquire() and release the returned lock.'],
        'expireafter' => [[WithoutOverlapping::class], 'Pass lockSeconds to the WithoutOverlapping constructor.'],
        'flexible' => [[Repository::class, CacheManager::class, Cache::class], 'Use staleWhileRevalidate() with freshFor, expireAfter and lockFor in seconds.'],
        'flexiblenullable' => [[Repository::class, CacheManager::class, Cache::class], 'Use staleWhileRevalidateNullable() with freshFor, expireAfter and lockFor in seconds.'],
        'flushproxies' => [[ClearCommand::class], 'Keep AOP proxies with the release. Bootstrap regenerates changed proxies.'],
        'forget' => [[CommandMutex::class, EventMutex::class], 'Call release() on the acquired lock. Reserve forceRelease() for administrative cleanup.'],
        'hasseparatelockstore' => [[CanFlushLocks::class], 'Use supportsFlushingLocks().'],
        'shouldskipduetooverlapping' => [[Event::class], 'Call run() and check wasSkippedDueToOverlapping().'],
        'totalsystemprocesscount' => [[Supervisor::class], 'Use totalProcessCount() to count only workers owned by this supervisor.'],
    ];

    public function __construct(private readonly ReflectionProvider $reflectionProvider)
    {
    }

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node instanceof FuncCall && $node->name instanceof Name) {
            $name = $node->name->toLowerString();
            $replacement = self::FUNCTIONS[$name] ?? null;

            if ($replacement === null || $this->reflectionProvider->hasFunction($node->name, $scope)) {
                return [];
            }

            return [RuleErrorBuilder::message("{$name}() was removed. {$replacement}")
                ->identifier('hypervel.removedMethod')->build()];
        }

        if (! ($node instanceof MethodCall || $node instanceof StaticCall) || ! $node->name instanceof Identifier) {
            return [];
        }

        $entry = self::METHODS[$node->name->toLowerString()] ?? null;
        if ($entry === null) {
            return [];
        }

        [$receivers, $replacement] = $entry;
        $receiver = match (true) {
            $node instanceof MethodCall => $scope->getType($node->var),
            $node->class instanceof Name => $scope->resolveTypeByName($node->class),
            default => $scope->getType($node->class)->getObjectTypeOrClassStringObjectType(),
        };
        $method = $node->name->toString();
        $classes = $receiver->getObjectClassReflections();
        if ($classes === [] || $receiver->hasMethod($method)->yes()) {
            return [];
        }

        foreach ($classes as $class) {
            if (! array_any($receivers, static fn (string $receiver): bool => $class->is($receiver)) || $class->hasMethod($method)) {
                return [];
            }
        }

        return [RuleErrorBuilder::message("{$method}() was removed. {$replacement}")
            ->identifier('hypervel.removedMethod')->build()];
    }
}
