<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures;

use Hypervel\Filesystem\Filesystem;
use Hypervel\SdkGenerator\Generation\ArtifactGenerator;
use Hypervel\SdkGenerator\Generation\ExtensionMerger;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\Generation\ModelCompiler;
use Hypervel\SdkGenerator\Generation\NameResolver;
use Hypervel\SdkGenerator\Generation\PhpTypeResolver;
use Hypervel\SdkGenerator\Generation\ScalarConversionResolver;
use Hypervel\SdkGenerator\Generation\SchemaClassRegistry;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\Model\SdkModel;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;

use function dirname;

class BuildAnalysedSdk
{
    /**
     * Build the committed fixture from the same configuration and artifact APIs as ordinary SDKs.
     *
     * @return array{model: SdkModel, artifacts: list<GeneratedType>}
     */
    public function build(): array
    {
        $files = new Filesystem;
        $path = dirname(__DIR__, 3) . '/types/SdkGenerator/AnalysedSdk/sdk.php';
        $definition = (require $path)->freeze($path, $files);
        $policies = new TypeSelector($definition->types);
        $model = (new ModelCompiler(new DocumentLoader($files, new YamlLoader)))->compile($definition, $policies);
        $policies->validate();
        $names = new NameResolver($definition->naming);
        $scalars = new ScalarConversionResolver;
        $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);
        $context = new GenerationContext($model, $names, $classes, new PhpTypeResolver($model, $classes, $scalars));

        $artifacts = (new ArtifactGenerator)->generate($context);
        $names->validate();

        return ['model' => $model, 'artifacts' => $artifacts];
    }
}
