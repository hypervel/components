<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\Filesystem\Filesystem;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\SourceFiles;
use InvalidArgumentException;
use JsonException;
use Nette\PhpGenerator\Helpers as PhpHelpers;
use ReflectionClass;
use stdClass;

use function array_key_exists;
use function count;
use function dirname;
use function explode;
use function file_exists;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function is_string;
use function json_decode;
use function ksort;
use function realpath;
use function str_replace;
use function str_starts_with;
use function substr;

readonly class PackageLayout
{
    /**
     * Retain component ownership and direct Composer requirements.
     *
     * @param array<string, string> $requirements
     */
    private function __construct(
        public string $definition,
        public string $root,
        public string $namespace,
        public string $output,
        public string $handwritten,
        public array $requirements,
    ) {
    }

    /**
     * Resolve a generated PHP path against the SDK's PSR-4 namespace.
     */
    public function classForPath(string $path): string
    {
        return $this->namespace . '\\' . str_replace('/', '\\', substr($path, 0, -4));
    }

    /**
     * Validate the adjacent component without inspecting or rewriting its aggregate.
     */
    public static function fromDefinition(string $definition, string $namespace, string $output, Filesystem $files): self
    {
        $canonical = realpath($definition);

        if ($canonical === false || ! is_file($canonical)) {
            throw new InvalidDefinitionException("SDK definition [{$definition}] must be an existing file.");
        }

        $root = dirname($canonical);

        if (! PhpHelpers::isNamespaceIdentifier($namespace)) {
            throw new InvalidDefinitionException("Invalid SDK namespace [{$namespace}] in [{$canonical}].");
        }

        $output = self::directory($root, $output);
        $handwritten = self::directory($root, 'src');

        if ($output === $root || $output === $handwritten
            || str_starts_with($output, $handwritten . '/') || str_starts_with($handwritten, $output . '/')) {
            throw new InvalidDefinitionException("Generated output [{$output}] must be separate from the component root and handwritten source directory.");
        }

        $composer = $root . '/composer.json';

        if (! is_file($composer) || is_link($composer)) {
            throw new InvalidDefinitionException("SDK component [{$root}] must contain a regular composer.json file.");
        }

        try {
            $metadata = json_decode($files->get($composer), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidDefinitionException("Invalid Composer metadata in [{$composer}]: {$exception->getMessage()}", previous: $exception);
        }

        $mapping = $metadata instanceof stdClass ? ($metadata->autoload->{'psr-4'}->{$namespace . '\\'} ?? null) : null;

        if (! is_array($mapping) || count($mapping) !== 2 || ! is_string($mapping[0]) || ! is_string($mapping[1])
            || self::directory($root, $mapping[0]) !== $handwritten || self::directory($root, $mapping[1]) !== $output) {
            throw new InvalidDefinitionException("Composer namespace [{$namespace}\\] in [{$composer}] must map to [src/] followed by the generated output directory.");
        }

        $requires = $metadata->require ?? null;

        if (! $requires instanceof stdClass) {
            throw new InvalidDefinitionException("Composer metadata in [{$composer}] must declare a require object.");
        }

        $requirements = [];

        /** @var string $package */
        foreach ($requires as $package => $constraint) { // @phpstan-ignore foreach.nonIterable (stdClass yields string property names.)
            if (! is_string($constraint)) {
                throw new InvalidDefinitionException("Composer requirement [{$package}] in [{$composer}] must have a string constraint.");
            }

            $requirements[$package] = $constraint;
        }

        ksort($requirements, SORT_STRING);
        $layout = new self($canonical, $root, $namespace, $output, $handwritten, $requirements);
        $layout->ensureRequirements('php', 'hypervel/data', 'hypervel/saloon', 'hypervel/support');

        return $layout;
    }

    /**
     * Require packages imported by the selected generated surface.
     */
    public function ensureRequirements(string ...$packages): void
    {
        foreach ($packages as $package) {
            if (! array_key_exists($package, $this->requirements)) {
                throw new InvalidDefinitionException("Generated SDK dependency [{$package}] must be declared directly in [{$this->root}/composer.json] require.");
            }
        }
    }

    /**
     * Require a reflected class to belong to this SDK's handwritten source root.
     *
     * @template T of object
     *
     * @param ReflectionClass<T> $class
     */
    public function ensureHandwrittenClass(ReflectionClass $class): void
    {
        try {
            $file = $class->getFileName();

            if (! str_starts_with($class->getName(), $this->namespace . '\\') || $file === false
                || ! str_starts_with((new SourceFiles($this->root))->file($file), $this->handwritten . '/')) {
                throw new InvalidArgumentException("Class [{$class->getName()}] must be defined under the SDK namespace in its handwritten src directory.");
            }
        } catch (InvalidArgumentException $exception) {
            throw new InvalidDefinitionException("SDK class in [{$this->definition}]: {$exception->getMessage()}", previous: $exception);
        }
    }

    /**
     * Reject a consumed input that would be removed when generated output is replaced.
     */
    public function ensureInputOutsideOutput(string $file): void
    {
        if ($file === $this->output || str_starts_with($file, $this->output . '/')) {
            throw new InvalidDefinitionException("SDK input [{$file}] must be outside generated output [{$this->output}].");
        }
    }

    /**
     * Resolve a component-local directory without following symlinks or traversal.
     */
    private static function directory(string $root, string $path): string
    {
        if (! str_starts_with($path, '/')) {
            $path = $root . '/' . $path;
        }

        $parts = [];

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                throw new InvalidDefinitionException("SDK directory [{$path}] must not contain traversal segments.");
            }

            $parts[] = $part;
            $current = '/' . implode('/', $parts);

            if (is_link($current) || (file_exists($current) && ! is_dir($current))) {
                throw new InvalidDefinitionException("SDK directory [{$path}] must not contain symlinks or non-directory components.");
            }
        }

        $resolved = '/' . implode('/', $parts);

        if ($resolved !== $root && ! str_starts_with($resolved, $root . '/')) {
            throw new InvalidDefinitionException("SDK directory [{$path}] must stay inside component [{$root}].");
        }

        return $resolved;
    }
}
