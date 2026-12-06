<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Rendering;

use Closure;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Nette\PhpGenerator\PhpFile;
use PhpParser\Error;
use PhpParser\Parser;

use function array_values;
use function ltrim;

class PhpRenderer
{
    /**
     * Validate printed PHP with the same parser used before output installation.
     */
    public function __construct(private readonly Parser $parser, private readonly ClassValidator $classes = new ClassValidator)
    {
    }

    /**
     * Apply structured customizers and print one validated artifact.
     *
     * @param list<Closure(GeneratedType): void> $customizers
     */
    public function render(GeneratedType $artifact, array $customizers = []): string
    {
        foreach ($customizers as $customize) {
            $customize($artifact);
        }

        $namespace = $artifact->namespace();
        $type = $artifact->type();
        $name = ltrim($namespace->getName() . '\\' . $type->getName(), '\\');

        if ($name !== $artifact->className() || $type->getNamespace() !== $namespace
            || array_values($namespace->getClasses()) !== [$type] || $namespace->getFunctions() !== []) {
            throw new GenerationException("Customizer changed artifact identity or added a declaration in [{$artifact->path()}] at [{$artifact->source()->location}].");
        }

        $this->classes->validate($artifact);

        $file = (new PhpFile)->setStrictTypes();
        $file->addNamespace($namespace);
        $code = (new PhpPrinter)->printFile($file);

        try {
            $this->parser->parse($code);
        } catch (Error $exception) {
            throw new GenerationException("Invalid generated PHP in [{$artifact->path()}]: {$exception->getMessage()}", previous: $exception);
        }

        return $code;
    }
}
