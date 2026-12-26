<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Definition\NamingConfiguration;
use Hypervel\SdkGenerator\Definition\ResourcePath;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Support\Str;
use Nette\PhpGenerator\Helpers as PhpHelpers;
use RuntimeException;

use function array_change_key_case;
use function array_diff;
use function array_filter;
use function array_key_first;
use function array_key_last;
use function array_keys;
use function array_map;
use function count;
use function ctype_digit;
use function implode;
use function in_array;
use function preg_last_error_msg;
use function preg_match;
use function preg_replace;
use function str_starts_with;
use function strtolower;
use function substr;

class NameResolver
{
    /** @var array<string, array<int, true>> */
    private array $matched = [];

    /** @var array<string, array<array-key, true>> */
    private array $available = [];

    /** @var array<string, int> */
    private readonly array $keywords;

    /**
     * Resolve PHP names and track exact policies for one generation.
     */
    public function __construct(private readonly NamingConfiguration $configuration)
    {
        $this->keywords = array_change_key_case(PhpHelpers::Keywords);
    }

    /**
     * Name a schema's PHP base independently of its input, output or enum role.
     *
     * @param list<SourceTarget> $constraints
     */
    public function schema(string $name, SourceNode $source, array $constraints = []): string
    {
        return $this->resolve(
            $name,
            NameKind::Schema,
            $source,
            $this->override('schema', $this->configuration->schemas, ['schema' => $name, 'source' => $source->location->source], $source),
            $constraints,
        );
    }

    /**
     * Name an exposed operation independently of its referenced source location.
     */
    public function operation(OperationMetadata $operation): string
    {
        return $this->resolve(
            $operation->id(),
            NameKind::Operation,
            $operation->rawSource->node,
            $this->override('operation', $this->configuration->operations, [
                'operation' => $operation->id(), 'source' => $operation->source,
                'path' => $operation->path, 'method' => $operation->method,
            ], $operation->occurrence->node)
        );
    }

    /**
     * Name a resource at its full hierarchy without splitting literal labels.
     */
    public function resource(ResourcePath $path, SourceNode $source): string
    {
        $label = $path->segments[array_key_last($path->segments)];

        return $this->resolve(
            $label . ' Resource',
            NameKind::Resource,
            $source,
            $this->override('resource', $this->configuration->resources, ['resource' => $path, 'source' => $source->location->source], $source)
        );
    }

    /**
     * Name a property without changing its literal wire key.
     */
    public function property(string $schema, string $name, SourceNode $source): string
    {
        return $this->resolve(
            $name,
            NameKind::Property,
            $source,
            $this->override('property', $this->configuration->properties, [
                'schema' => $schema, 'property' => $name, 'source' => $source->location->source,
            ], $source)
        );
    }

    /**
     * Normalize a PHP identifier and apply a callback only without an exact override.
     *
     * @param list<SourceTarget> $constraints
     */
    public function resolve(string $name, NameKind $kind, SourceNode $source, ?string $override = null, array $constraints = []): string
    {
        if ($override === null) {
            $name = $this->normalize($name, $kind);
            $name = $this->configuration->resolver === null
                ? $name
                : (($this->configuration->resolver)($name, $kind, $source, $constraints) ?? $name);
        } else {
            $name = $override;
        }

        if (! PhpHelpers::isIdentifier($name) || $this->reserved($name, $kind)) {
            $origin = $override === null ? 'naming callback' : 'naming override';

            throw new InvalidDefinitionException("Invalid {$kind->name} PHP name [{$name}] from the {$origin} in [{$this->configuration->definition}] at [{$source->location}].");
        }

        return $name;
    }

    /**
     * Normalize initialisms, separators and leading digits without worker-global caches.
     */
    public function normalize(string $name, NameKind $kind): string
    {
        if ($kind === NameKind::EnumCase && preg_match('/\A-[0-9]+\z/', $name)) {
            $name = 'Negative ' . substr($name, 1);
        }

        $name = preg_replace('/(?<=\p{L})[\'\x{2019}](?=\p{L})/u', '', $name) ?? throw new RuntimeException(preg_last_error_msg());

        // A trailing plural s belongs to the acronym, not a new word (GPUs, VLANs).
        $name = preg_replace(['/([A-Z]+)((?![A-Z]s(?:[^a-z]|$))[A-Z][a-z])/', '/([a-z0-9])([A-Z])/'], '$1 $2', $name) ?? throw new RuntimeException(preg_last_error_msg());
        $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name) ?? throw new RuntimeException(preg_last_error_msg());
        $name = Str::studly(Str::lower($name));
        $name = $name === '' ? 'Value' : $name;

        if (ctype_digit($name[0])) {
            $name = 'Value' . $name;
        }

        if (in_array($kind, [NameKind::Property, NameKind::Parameter, NameKind::Method], true)) {
            $name = Str::lcfirst($name);
        } elseif ($kind === NameKind::Constant) {
            $name = Str::upper(Str::snake($name));
        }

        return $this->reserved($name, $kind) ? $name . ($kind === NameKind::Constant ? '_VALUE' : 'Value') : $name;
    }

    /**
     * Reserve keywords only where PHP prohibits them for the selected identifier.
     */
    private function reserved(string $name, NameKind $kind): bool
    {
        return match ($kind) {
            NameKind::Property, NameKind::Parameter => $name === 'this',
            NameKind::EnumCase, NameKind::Constant => strtolower($name) === 'class',
            NameKind::Method => str_starts_with($name, '__'),
            default => isset($this->keywords[strtolower($name)]),
        };
    }

    /**
     * Prefer narrower matching scopes and reject conflicting incomparable overrides.
     *
     * @param list<array<string, mixed>> $rules
     * @param array<string, mixed> $target
     */
    private function override(string $kind, array $rules, array $target, SourceNode $source): ?string
    {
        $label = $kind === 'property' ? $target['schema'] . '.' . $target['property']
            : ($kind === 'resource' ? implode('/', $target['resource']->segments) : $target[$kind]);
        $this->available[$kind][$label] = true;
        $matches = [];

        foreach ($rules as $index => $rule) {
            foreach ($target as $key => $value) {
                $expected = $rule[$key];

                if ($expected instanceof ResourcePath) {
                    if ($expected->segments !== $value->segments) {
                        continue 2;
                    }
                } elseif ($expected !== null && $expected !== $value) {
                    continue 2;
                }
            }

            $this->matched[$kind][$index] = true;
            $matches[] = $rule;
        }

        $names = [];

        foreach ($matches as $rule) {
            $broader = array_keys(array_filter($rule, static fn (mixed $value): bool => $value === null));

            foreach ($matches as $other) {
                // Matching rules differ in scope only where a qualifier is absent.
                $narrower = array_keys(array_filter($other, static fn (mixed $value): bool => $value === null));

                if (count($broader) > count($narrower) && array_diff($narrower, $broader) === []) {
                    continue 2;
                }
            }

            $names[$rule['name']] = true;
        }

        if (count($names) > 1) {
            throw new InvalidDefinitionException("Conflicting {$kind} naming rules for [{$label}] in [{$this->configuration->definition}] at [{$source->location}]; supply one override qualified for this target.");
        }

        return $names === [] ? null : (string) array_key_first($names);
    }

    /**
     * Reject exact names that never reached a generated target.
     */
    public function validate(): void
    {
        foreach (['schema' => $this->configuration->schemas, 'operation' => $this->configuration->operations,
            'resource' => $this->configuration->resources, 'property' => $this->configuration->properties] as $kind => $rules) {
            foreach ($rules as $index => $rule) {
                if (isset($this->matched[$kind][$index])) {
                    continue;
                }

                $name = $kind === 'property' ? $rule['schema'] . '.' . $rule['property']
                    // @phpstan-ignore offsetAccess.notFound (each rule list holds the key named by its kind)
                    : ($kind === 'resource' ? implode('/', $rule['resource']->segments) : $rule[$kind]);

                throw InvalidDefinitionException::withSuggestions(
                    "{$kind} naming rule [{$name}] in [{$this->configuration->definition}] matches no generated target.",
                    $name,
                    array_map(strval(...), array_keys($this->available[$kind] ?? [])),
                );
            }
        }
    }
}
