<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules;

use Hypervel\Foundation\Testing\Concerns\InteractsWithConsole;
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

    /** @var array<string, array{list<class-string>, string}> */
    private const array METHODS = [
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
            $name = $node->name->getAttribute('namespacedName') ?? $node->name;
            if ($name instanceof Name && $name->toLowerString() === 'hypervel\testbench\artisan'
                && ! $this->reflectionProvider->hasFunction($node->name, $scope)) {
                return [RuleErrorBuilder::message('Hypervel\Testbench\artisan() was removed. ' . self::ARTISAN)
                    ->identifier('hypervel.removedMethod')->build()];
            }

            return [];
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
