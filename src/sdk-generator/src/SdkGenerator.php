<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator;

use Hypervel\Filesystem\Filesystem;
use Hypervel\SdkGenerator\Definition\DefinitionConfiguration;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\ArtifactGenerator;
use Hypervel\SdkGenerator\Generation\ExtensionMerger;
use Hypervel\SdkGenerator\Generation\GeneratedSdk;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\Generation\ModelCompiler;
use Hypervel\SdkGenerator\Generation\NameResolver;
use Hypervel\SdkGenerator\Generation\PhpTypeResolver;
use Hypervel\SdkGenerator\Generation\ScalarConversionResolver;
use Hypervel\SdkGenerator\Generation\SchemaClassRegistry;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\Output\Manifest;
use Hypervel\SdkGenerator\Output\OutputManager;
use Hypervel\SdkGenerator\Rendering\PackageValidator;
use Hypervel\SdkGenerator\Rendering\PhpRenderer;
use Throwable;

use function count;
use function hash;
use function is_dir;
use function is_file;
use function realpath;

class SdkGenerator
{
    /**
     * Keep shared services stateless and allocate compilation state per invocation.
     */
    public function __construct(
        private readonly Filesystem $files,
        private readonly ModelCompiler $compiler,
        private readonly ArtifactGenerator $artifacts,
        private readonly PhpRenderer $renderer,
        private readonly PackageValidator $packages,
        private readonly OutputManager $output,
    ) {
    }

    /**
     * Load trusted PHP configuration without booting a framework application.
     */
    public function definition(string $path): DefinitionConfiguration
    {
        $path = realpath(is_dir($path) ? $path . '/sdk.php' : $path);

        if ($path === false || ! is_file($path)) {
            throw new InvalidDefinitionException('SDK definition must be an existing file or directory containing sdk.php.');
        }

        $definition = (static fn (string $file): mixed => require $file)($path);

        if (! $definition instanceof SdkDefinition) {
            throw new InvalidDefinitionException("SDK definition [{$path}] must return an SdkDefinition.");
        }

        return $definition->freeze($path, $this->files);
    }

    /**
     * Compile and stage a complete SDK without changing its installed output.
     */
    public function generate(DefinitionConfiguration $definition, ?string $only = null): GeneratedSdk
    {
        $stage = $this->output->stage($definition->package, $previousManifest);

        try {
            $definitionHash = hash('xxh128', $this->files->get($definition->package->definition));
            $policies = new TypeSelector($definition->types);
            $model = $this->compiler->compile($definition, $policies, $only);

            if ($only === null) {
                $policies->validate();
            }

            $names = new NameResolver($definition->naming);
            $scalars = new ScalarConversionResolver;
            $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);
            $context = new GenerationContext($model, $names, $classes, new PhpTypeResolver($model, $classes, $scalars));
            $artifacts = $this->artifacts->generate($context);

            if ($only === null) {
                $names->validate();
            }

            $handwritten = $this->packages->handwrittenClasses($definition->package);
            $hashes = [];

            foreach ($artifacts as $index => $artifact) {
                $code = $this->renderer->render($artifact, $definition->customizers);
                $this->packages->validate($artifact, $definition->package, $handwritten);
                $this->output->write($stage, $artifact->path(), $code);
                $hashes[$artifact->path()] = hash('xxh128', $code);
                unset($artifacts[$index]);
            }

            $manifest = Manifest::fromModel($model, $definitionHash, $hashes);
            $this->output->write($stage, Manifest::FILE, $manifest->json());

            return new GeneratedSdk($definition->package, $stage, $manifest, count($model->groups), $model->skippedOperations, $model->warnings, $only, $previousManifest);
        } catch (Throwable $exception) {
            try {
                $this->output->discard($stage);
            } catch (Throwable $cleanup) {
                throw new GenerationException($exception->getMessage() . ' Stage cleanup failed: ' . $cleanup->getMessage(), previous: $exception);
            }

            throw $exception;
        }
    }
}
