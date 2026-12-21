<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Closure;
use Hypervel\Support\Attributes\BootOnly;
use InvalidArgumentException;
use LogicException;

use function array_unique;
use function array_values;
use function get_debug_type;
use function is_array;
use function is_string;
use function unserialize;

final class SerializableClassPolicy
{
    /**
     * The class resolvers registered during provider boot.
     *
     * @var list<Closure(): array<array-key, class-string>>
     */
    private array $resolvers = [];

    /**
     * The options to pass to unserialize once the policy is finalized.
     *
     * @var null|array{allowed_classes?: false|list<class-string>}
     */
    private ?array $resolvedOptions = null;

    /**
     * Create a serializable class policy.
     *
     * @param null|(Closure(): (null|array<array-key, class-string>|bool)) $configuredClassesResolver
     */
    public function __construct(
        private ?Closure $configuredClassesResolver = null,
    ) {
    }

    /**
     * Register classes that PHP may unserialize.
     *
     * Contributions are held for the process-wide policy and cannot change
     * after finalization.
     *
     * @param Closure(): array<array-key, class-string> $resolver
     *
     * @throws LogicException
     */
    #[BootOnly(whenShared: true)]
    public function allowUsing(Closure $resolver): void
    {
        if ($this->resolvedOptions !== null) {
            throw new LogicException(
                'Serializable cache classes must be declared from a service provider boot() method before the cache policy is finalized during process startup.'
            );
        }

        $this->resolvers[] = $resolver;
    }

    /**
     * Finalize the serializable class policy.
     *
     * The result is frozen for every subsequent cache read in the process.
     *
     * @internal
     */
    #[BootOnly(whenShared: true)]
    public function finalize(): void
    {
        if ($this->resolvedOptions !== null) {
            return;
        }

        $this->resolvedOptions = $this->resolveOptions();
        $this->configuredClassesResolver = null;
        $this->resolvers = [];
    }

    /**
     * Unserialize a cached value through the effective policy.
     */
    public function unserialize(string $value): mixed
    {
        $options = $this->resolvedOptions ?? $this->resolveOptions();

        return $options === [] ? unserialize($value) : unserialize($value, $options);
    }

    /**
     * Resolve the unserialize options from the current class declarations.
     *
     * @return array{allowed_classes?: false|list<class-string>}
     */
    private function resolveOptions(): array
    {
        if ($this->configuredClassesResolver === null) {
            return [];
        }

        $configured = ($this->configuredClassesResolver)();

        if ($configured === null || $configured === true) {
            return [];
        }

        if ($configured !== false && ! is_array($configured)) {
            throw new InvalidArgumentException(
                'The cache.serializable_classes configuration must be null, true, false, or an array of class-strings.'
            );
        }

        $classes = $configured === false
            ? []
            : $this->normalizeClasses($configured, 'cache.serializable_classes configuration');

        foreach ($this->resolvers as $index => $resolver) {
            $classes = [
                ...$classes,
                ...$this->normalizeClasses(
                    $resolver(),
                    "serializable class resolver [{$index}]",
                ),
            ];
        }

        if ($configured === false && $classes === []) {
            return ['allowed_classes' => false];
        }

        return ['allowed_classes' => array_values(array_unique($classes))];
    }

    /**
     * Validate and normalize a class list.
     *
     * @return list<class-string>
     */
    private function normalizeClasses(mixed $classes, string $source): array
    {
        if (! is_array($classes)) {
            throw new InvalidArgumentException(
                "The {$source} must return an array of class-strings; " . get_debug_type($classes) . ' returned.'
            );
        }

        foreach ($classes as $key => $class) {
            if (! is_string($class)) {
                throw new InvalidArgumentException(
                    "The {$source} entry [{$key}] must be a class-string; " . get_debug_type($class) . ' given.'
                );
            }
        }

        /** @var list<class-string> $normalized */
        $normalized = array_values($classes);

        return $normalized;
    }
}
