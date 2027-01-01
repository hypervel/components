<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules\Doctor;

use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

use function sprintf;

/**
 * Report a diagnostic's name, group or package declared as a public member.
 *
 * Doctor reads these from `#[DiagnosticMetadata]` without building the diagnostic. PHP still accepts
 * the old members on a subclass, so without this rule their values are silently ignored.
 *
 * @implements Rule<InClassNode>
 */
#[RegisteredRule(level: 0)]
final class DiagnosticMetadataDeclarationRule implements Rule
{
    /**
     * Get the node type the rule inspects.
     */
    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    /**
     * Report the public metadata members a diagnostic class declares itself.
     *
     * @param InClassNode $node
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $classReflection = $node->getClassReflection();

        if (! $classReflection->is(Diagnostic::class)) {
            return [];
        }

        $native = $classReflection->getNativeReflection();
        $errors = [];

        // Each property is replaced by the attribute argument of the same name.
        foreach (['name', 'group'] as $property) {
            if (! $native->hasProperty($property)) {
                continue;
            }

            $reflection = $native->getProperty($property);

            if ($reflection->isPublic() && $reflection->getDeclaringClass()->getName() === $classReflection->getName()) {
                $errors[] = $this->error(
                    sprintf('Diagnostic %s declares public $%s, which Doctor does not read.', $classReflection->getDisplayName(), $property),
                    $property,
                    $node,
                );
            }
        }

        if ($native->hasMethod('package')) {
            $reflection = $native->getMethod('package');

            if ($reflection->isPublic() && $reflection->getDeclaringClass()->getName() === $classReflection->getName()) {
                $errors[] = $this->error(
                    sprintf('Diagnostic %s declares public package(), which Doctor does not call.', $classReflection->getDisplayName()),
                    'package',
                    $node,
                );
            }
        }

        return $errors;
    }

    /**
     * Build the error naming the attribute argument that replaces a member.
     */
    private function error(string $message, string $argument, InClassNode $node): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)
            ->tip(sprintf('Declare it on the class with #[\%s(%s: ...)].', DiagnosticMetadata::class, $argument))
            ->identifier('hypervel.diagnosticMetadata')
            ->line($node->getStartLine())
            ->build();
    }
}
