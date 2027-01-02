<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Use_;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

use function strtolower;

/**
 * Names the replacement where a removed class is imported by name.
 *
 * PHPStan hands rules only some of the places that name a class, while each
 * use of a class imported by name passes through that import. RemovedMethodRule
 * reports calls that write a qualified name and RemovedClassReferenceRule reports
 * constants read from one, including ::class. Group imports are not read. A
 * removed class cannot be reflected, so it is matched by name.
 *
 * @implements Rule<Use_>
 */
#[RegisteredRule(level: 0)]
final class RemovedClassRule implements Rule
{
    private const string REMOVE_CACHE_TRAIT = 'Remove the trait. Each test starts a fresh application.';

    /** @var array<string, string> */
    private const array REPLACEMENTS = [
        'hypervel\console\concerns\createsmatchingtest' => 'Declare --test on your generator command.',
        'hypervel\doctor\facades\doctor' => 'Inject Hypervel\Doctor\Doctor.',
        'hypervel\doctor\support\composer' => 'Inject Hypervel\Support\Composer and call findComposer().',
        'hypervel\domainparser\facades\domainparser' => 'Inject Hypervel\DomainParser\DomainParser.',
        'hypervel\foundation\events\publishingstubs' => 'Call registerStubDirectory() on Hypervel\Support\ProviderRegistrations in your provider.',
        'hypervel\foundation\testing\cachedstate' => 'Use a fresh application for each test.',
        'hypervel\foundation\testing\withcachedcommands' => self::REMOVE_CACHE_TRAIT,
        'hypervel\foundation\testing\withcachedconfig' => self::REMOVE_CACHE_TRAIT,
        'hypervel\foundation\testing\withcachedevents' => self::REMOVE_CACHE_TRAIT,
        'hypervel\foundation\testing\withcachedroutes' => self::REMOVE_CACHE_TRAIT,
        'hypervel\horizon\horizonapplicationserviceprovider' => 'Call Horizon::auth() in AppServiceProvider.',
        'hypervel\jmespath\facades\jmespath' => 'Inject Hypervel\JmesPath\JmesPath.',
        'hypervel\jmespath\factory' => 'Inject Hypervel\JmesPath\JmesPath.',
        'hypervel\telescope\telescopeapplicationserviceprovider' => 'Call Telescope::auth() in your TelescopeServiceProvider.',
    ];

    /**
     * Describe the removal of a class, or return null for a class that was not removed.
     */
    public static function removal(string $class): ?string
    {
        $replacement = self::REPLACEMENTS[strtolower($class)] ?? null;

        return $replacement === null ? null : "{$class} was removed. {$replacement}";
    }

    /**
     * Describe the removal of a class written with a qualified name, or return null.
     *
     * A class imported by name is reported once at its import instead.
     */
    public static function removalOfQualifiedName(Name $name, Scope $scope): ?string
    {
        $written = $name->getAttribute('originalName');

        return $written instanceof Name && ! $written->isUnqualified()
            ? self::removal($scope->resolveName($name))
            : null;
    }

    public function getNodeType(): string
    {
        return Use_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node->type !== Use_::TYPE_NORMAL) {
            return [];
        }

        $errors = [];

        foreach ($node->uses as $use) {
            $removal = self::removal($use->name->toString());

            if ($removal !== null) {
                $errors[] = RuleErrorBuilder::message($removal)
                    ->identifier('hypervel.removedClass')
                    ->line($use->getStartLine())
                    ->build();
            }
        }

        return $errors;
    }
}
