<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules;

use Hypervel\PHPStan\Reflection\ForwardedMethodReflection;
use Hypervel\Support\Facades\Event;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\TypeCombinator;
use PhpToken;

use function array_any;
use function array_slice;
use function array_values;
use function count;
use function file;
use function implode;
use function in_array;
use function ltrim;
use function sprintf;
use function strtolower;

/**
 * Check fixed signatures when native argument checking is off. PHPStan also treats
 * func_num_args() as variadic even when it only guards against extra arguments.
 *
 * @implements Rule<CallLike>
 */
#[RegisteredRule(level: 0)]
class ExtraArgumentsRule implements Rule
{
    /** @var array<string, bool> */
    private array $readsExtraArguments = [];

    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        #[AutowiredParameter]
        private readonly bool $checkExtraArguments,
    ) {
    }

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    /**
     * @param CallLike $node
     *
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if ($node instanceof FuncCall) {
            return $this->checkEventHelper($node, $scope);
        }

        if (! $node instanceof New_ && ! $node instanceof MethodCall && ! $node instanceof StaticCall) {
            return [];
        }

        if (! $node instanceof New_ && (! $node->name instanceof Identifier || $node->isFirstClassCallable())) {
            return [];
        }

        $arguments = $node->getArgs();

        // An unpacked or named argument does not say how many positions the call fills.
        if ($arguments === [] || array_any($arguments, static fn (Arg $argument): bool => $argument->unpack || $argument->name !== null)) {
            return [];
        }

        $receiver = match (true) {
            $node instanceof New_ => $scope->getType($node),
            $node instanceof MethodCall => TypeCombinator::removeNull($scope->getType($node->var)),
            $node->class instanceof Name => $scope->resolveTypeByName($node->class),
            default => $scope->getType($node->class)->getObjectTypeOrClassStringObjectType(),
        };

        $name = $node instanceof New_ ? null : $node->name->toString();
        $errors = [];
        $classes = $receiver->getObjectClassReflections();
        foreach ($classes as $class) {
            $method = match (true) {
                $node instanceof New_ => $this->constructor($node, $class, $scope),
                $class->hasMethod($name) => $class->getMethod($name, $scope),
                default => null,
            };
            if ($method === null) {
                continue;
            }

            $variants = $method->getVariants();
            $acceptor = $variants[0];
            if (count($variants) > 1) {
                if (! array_any($variants, static fn (ParametersAcceptor $variant): bool => $variant->isVariadic())) {
                    continue;
                }

                $acceptor = ParametersAcceptorSelector::selectFromArgs($scope, $arguments, $variants);
            }

            if (! $acceptor->isVariadic() && ($this->checkExtraArguments || $method->getDeclaringClass()->isBuiltin())) {
                continue;
            }

            $parameters = $acceptor->getParameters();

            if (count($arguments) <= count($parameters)
                || array_any($parameters, static fn (ParameterReflection $parameter): bool => $parameter->isVariadic())
                || $this->readsExtraArguments($method)) {
                continue;
            }

            // Leave competing signatures on unions and intersections to PHPStan.
            if (! $acceptor->isVariadic()
                && array_any($classes, static fn (ClassReflection $other): bool => $other !== $class && $other->hasMethod($method->getName()))) {
                continue;
            }

            $declaration = $method->getDeclaringClass()->getDisplayName(false) . '::' . $method->getName();

            $errors[$declaration] = RuleErrorBuilder::message(sprintf(
                'Too many positional arguments for %s(). Got %d, maximum %d. Extra arguments may be silently ignored.',
                $declaration,
                count($arguments),
                count($parameters),
            ))->identifier('hypervel.extraArguments')->build();
        }

        return array_values($errors);
    }

    /** @return list<IdentifierRuleError> */
    private function checkEventHelper(FuncCall $node, Scope $scope): array
    {
        if (count($node->args) <= 2 || ! $node->name instanceof Name || $node->name->toLowerString() !== 'event'
            || array_any($node->getArgs(), static fn (Arg $argument): bool => $argument->unpack || $argument->name !== null)
            || strtolower($this->reflectionProvider->resolveFunctionName($node->name, $scope) ?? '') !== 'event') {
            return [];
        }

        return [RuleErrorBuilder::message('event() no longer accepts a halt flag. Use dispatchBefore() to control an operation.')
            ->identifier('hypervel.extraArguments')->build()];
    }

    private function constructor(New_ $node, ClassReflection $class, Scope $scope): ?MethodReflection
    {
        if (! $class->hasConstructor()) {
            return null;
        }

        // A subclass can replace its parent's constructor with a different signature.
        $dynamic = match (true) {
            $node->class instanceof Name => $node->class->toLowerString() === 'static',
            $node->class instanceof Expr => ! $scope->getType($node->class)->isConstantScalarValue()->yes(),
            default => false,
        };

        $constructor = $class->getConstructor();

        return $dynamic && ! $class->isFinal() && ! $constructor->isFinal()->yes() ? null : $constructor;
    }

    private function readsExtraArguments(MethodReflection $method): bool
    {
        // A forwarded method names the class the call was made on, which does not declare it.
        while (($prototype = $method->getPrototype()) instanceof ForwardedMethodReflection) {
            $method = $prototype->getForwardedMethod();
        }

        $key = $method->getDeclaringClass()->getName() . '::' . $method->getName();

        return $this->readsExtraArguments[$key] ??= $this->readsArgumentsFromStack($method);
    }

    private function readsArgumentsFromStack(MethodReflection $method): bool
    {
        $native = $method->getDeclaringClass()->getNativeReflection();

        if (! $native->hasMethod($method->getName())) {
            // A magic method may accept extra arguments that its @method tag omits.
            return $native->getName() !== Event::class || $method->getName() !== 'dispatch';
        }

        $reflection = $native->getMethod($method->getName());
        $file = $reflection->getFileName();
        $start = $reflection->getStartLine();
        $end = $reflection->getEndLine();

        $lines = $file === false ? false : file($file);

        if ($lines === false || $start === false || $end === false) {
            return true;
        }

        // Tokens, not text, so a comment that mentions the functions does not count as a call.
        return array_any(
            PhpToken::tokenize('<?php ' . implode('', array_slice($lines, $start - 1, $end - $start + 1))),
            static fn (PhpToken $token): bool => $token->is([T_STRING, T_NAME_FULLY_QUALIFIED])
                && in_array(strtolower(ltrim($token->text, '\\')), ['func_get_args', 'func_get_arg'], true),
        );
    }
}
