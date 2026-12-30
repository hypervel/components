<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules;

use Hypervel\Cache\CacheManager;
use Hypervel\Console\CommandMutex;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Cookie\Middleware\EncryptCookies;
use Hypervel\Doctor\Support\RedisConnections;
use Hypervel\Foundation\Http\Middleware\PreventRequestForgery;
use Hypervel\Foundation\Testing\Concerns\InteractsWithConsole;
use Hypervel\Foundation\Testing\Concerns\MakesHttpRequests;
use Hypervel\Horizon\Supervisor;
use Hypervel\Passport\Guards\TokenGuard;
use Hypervel\Passport\Passport;
use Hypervel\Queue\Middleware\WithoutOverlapping;
use Hypervel\Redis\RedisRequirements;
use Hypervel\Support\Facades\Cache;
use Hypervel\Testbench\Contracts\TestCase;
use Hypervel\Testing\CommandResult;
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
    private const string ARTISAN = 'Use $this->artisan() on the test case. It runs immediately and returns a CommandResult.';

    private const array TEST_CASES = [TestCase::class, InteractsWithConsole::class];

    private const array CACHE_MANAGERS = [CacheManager::class, Cache::class];

    private const string CACHE_RESET = 'Configure cache stores during boot before first use or call build() for a separate repository.';

    private const array FUNCTIONS = [
        'hypervel\testbench\artisan' => self::ARTISAN,
        'object_get' => 'Read the property directly and use ?? for a default.',
        'optional' => 'Use ?-> for nullable objects, ?? for array keys or an explicit null check for callbacks.',
        'throw_if' => 'Use an if statement and throw the exception directly.',
        'throw_unless' => 'Negate the condition in an if statement and throw the exception directly.',
    ];

    /** @var array<string, array{list<class-string>, string}> */
    private const array METHODS = [
        'create' => [[CommandMutex::class, EventMutex::class], 'Use acquire() and release the returned lock.'],
        'expireafter' => [[WithoutOverlapping::class], 'Pass lockSeconds to the WithoutOverlapping constructor.'],
        'forget' => [[CommandMutex::class, EventMutex::class], 'Call release() on the acquired lock. Reserve forceRelease() for administrative cleanup.'],
        'hashfieldexpirationclienterror' => [[RedisRequirements::class], 'Use RedisRequirements::clientError($version) for every Redis feature.'],
        'hashfieldexpirationservererror' => [[RedisRequirements::class], 'Use RedisRequirements::serverError($info, hashFieldExpiration: true).'],
        'forgetdriver' => [self::CACHE_MANAGERS, self::CACHE_RESET],
        'purge' => [self::CACHE_MANAGERS, self::CACHE_RESET],
        'setdefaultdriver' => [self::CACHE_MANAGERS, 'Set cache.default during boot before first use. Use store($name) to select a store for one operation.'],
        'selectors' => [[RedisConnections::class], 'Use RedisConnections::usage() to collect Redis dependencies from registered providers and active drivers.'],
        'shouldskipduetooverlapping' => [[Event::class], 'Call run() and check wasSkippedDueToOverlapping().'],
        'totalsystemprocesscount' => [[Supervisor::class], 'Use totalProcessCount() to count only workers owned by this supervisor.'],
        'serialized' => [[EncryptCookies::class, PreventRequestForgery::class, TokenGuard::class], 'Cookies always contain strings.'],
        'withcookieserialization' => [[Passport::class], 'Remove this call. Cookies always contain strings.'],
        'withoutcookieserialization' => [[Passport::class], 'Remove this call. Cookies always contain strings.'],
        'withcredentials' => [[TestCase::class, MakesHttpRequests::class], 'Remove this call. JSON requests send configured cookies.'],
        'mockartisan' => [self::TEST_CASES, self::ARTISAN],
        'realartisan' => [self::TEST_CASES, self::ARTISAN],
        'withoutmockingconsoleoutput' => [self::TEST_CASES, self::ARTISAN],
        'expectsquestion' => [[CommandResult::class], 'Pass a ConsoleInput with answer() to artisan().'],
        'expectsconfirmation' => [[CommandResult::class], 'Pass a ConsoleInput with confirm() and a boolean answer to artisan().'],
        'expectschoice' => [[CommandResult::class], 'Pass a ConsoleInput with choice() to artisan().'],
        'expectssearch' => [[CommandResult::class], 'Script answer() then choice() on the same ConsoleInput.'],
        'expectsoutput' => [[CommandResult::class], 'Use assertLine(), assertLinesInOrder() or assertHasOutput().'],
        'doesntexpectoutput' => [[CommandResult::class], 'Use assertMissingLine() or assertNoOutput().'],
        'expectsoutputtocontain' => [[CommandResult::class], 'Use assertOutputContains().'],
        'doesntexpectoutputtocontain' => [[CommandResult::class], 'Use assertOutputMissing().'],
        'expectstable' => [[CommandResult::class], 'Use assertTable().'],
        'expectspromptsinfo' => [[CommandResult::class], 'Use assertPromptsInfo().'],
        'expectspromptswarning' => [[CommandResult::class], 'Use assertPromptsWarning().'],
        'expectspromptserror' => [[CommandResult::class], 'Use assertPromptsError().'],
        'expectspromptsalert' => [[CommandResult::class], 'Use assertPromptsAlert().'],
        'expectspromptsintro' => [[CommandResult::class], 'Use assertPromptsIntro().'],
        'expectspromptsoutro' => [[CommandResult::class], 'Use assertPromptsOutro().'],
        'expectspromptstable' => [[CommandResult::class], 'Use assertPromptsTable().'],
        'assertok' => [[CommandResult::class], 'Use assertSuccessful().'],
        'run' => [[CommandResult::class], 'The command has already run. Read exitCode().'],
        'execute' => [[CommandResult::class], 'The command has already run. Read exitCode().'],
        'dd' => [[CommandResult::class], 'Keep the result and inspect exitCode() and output().'],
        'tap' => [[CommandResult::class], 'Keep the result and inspect exitCode() and output().'],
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
            $name = $node->name;
            $replacement = self::FUNCTIONS[$name->toLowerString()] ?? null;
            if ($replacement === null && ($qualified = $name->getAttribute('namespacedName')) instanceof Name) {
                $name = $qualified;
                $replacement = self::FUNCTIONS[$name->toLowerString()] ?? null;
            }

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
            $matches = array_any($receivers, static fn (string $receiver): bool => $class->is($receiver) || isset($class->getTraits(true)[$receiver]));

            if (! $matches || $class->hasMethod($method)) {
                return [];
            }
        }

        return [RuleErrorBuilder::message("{$method}() was removed. {$replacement}")
            ->identifier('hypervel.removedMethod')->build()];
    }
}
