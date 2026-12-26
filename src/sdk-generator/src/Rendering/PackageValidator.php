<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Rendering;

use FilesystemIterator;
use Hypervel\Filesystem\Filesystem;
use Hypervel\SdkGenerator\Definition\PackageLayout;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use PhpParser\Error;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use function is_dir;
use function sort;
use function str_starts_with;
use function strtolower;

class PackageValidator
{
    /**
     * Inspect handwritten declarations without loading SDK classes into the process.
     */
    public function __construct(private readonly Filesystem $files, private readonly Parser $parser)
    {
    }

    /**
     * Index handwritten PHP declarations for case-insensitive generated-name checks.
     *
     * @return array<string, string>
     */
    public function handwrittenClasses(PackageLayout $package): array
    {
        if (! is_dir($package->handwritten)) {
            return [];
        }

        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($package->handwritten, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        $paths = [];

        foreach ($entries as $entry) {
            if ($entry->isLink()) {
                throw new GenerationException("Handwritten SDK source must not contain symlinks [{$entry->getPathname()}].");
            }

            if ($entry->isFile() && strtolower($entry->getExtension()) === 'php') {
                $paths[] = $entry->getPathname();
            }
        }

        sort($paths, SORT_STRING);
        $classes = [];

        foreach ($paths as $path) {
            try {
                $nodes = $this->parser->parse($this->files->get($path));
                $nodes = (new NodeTraverser(new NameResolver))->traverse($nodes ?? []);
            } catch (Error $exception) {
                throw new GenerationException("Invalid handwritten PHP in [{$path}]: {$exception->getMessage()}", previous: $exception);
            }

            foreach ((new NodeFinder)->findInstanceOf($nodes, ClassLike::class) as $class) {
                if ($class->namespacedName === null) {
                    continue;
                }

                $name = strtolower($class->namespacedName->toString());

                if (isset($classes[$name])) {
                    throw new GenerationException("PHP class [{$name}] is declared in both [{$classes[$name]}] and [{$path}].");
                }

                $classes[$name] = $path;
            }
        }

        return $classes;
    }

    /**
     * Require direct packages for conditional imports and reject handwritten name collisions.
     *
     * @param array<string, string> $handwritten
     */
    public function validate(GeneratedType $artifact, PackageLayout $package, array $handwritten): void
    {
        $previous = $handwritten[strtolower($artifact->className())] ?? null;

        if ($previous !== null) {
            throw new GenerationException("Generated class [{$artifact->className()}] collides with handwritten declaration [{$previous}]. Use a distinct name.");
        }

        foreach ($artifact->namespace()->getUses() as $class) {
            $dependency = match (true) {
                str_starts_with($class, 'GuzzleHttp\Psr7\\') => 'guzzlehttp/psr7',
                str_starts_with($class, 'GuzzleHttp\Promise\\') => 'hypervel/guzzle-promises',
                str_starts_with($class, 'GuzzleHttp\\') => 'hypervel/guzzle',
                str_starts_with($class, 'Psr\Http\Message\\') => 'psr/http-message',
                str_starts_with($class, 'Symfony\Component\HttpFoundation\\') => 'symfony/http-foundation',
                default => null,
            };

            if ($dependency !== null) {
                $package->ensureRequirements($dependency);
            }
        }
    }
}
