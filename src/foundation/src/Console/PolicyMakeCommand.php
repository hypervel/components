<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\GeneratorCommand;
use Hypervel\Foundation\Console\Concerns\ResolvesUserProviderModel;
use Hypervel\Support\Str;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function Hypervel\Prompts\suggest;
use function str_replace;
use function strtr;

class PolicyMakeCommand extends GeneratorCommand
{
    use ResolvesUserProviderModel;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:policy
                    {name : The name of the policy}
                    {--f|force : Create the class even if the policy already exists}
                    {--m|model= : The model that the policy applies to}
                    {--g|guard= : The guard that the policy relies on}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new policy class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Policy';

    /**
     * Build the class with the given name.
     */
    protected function buildClass(string $name): string
    {
        $stub = parent::buildClass($name);
        $model = $this->optionString('model');
        $guard = $this->optionString('guard');

        if ($model === null) {
            if ($guard !== null) {
                $this->fail('Use --guard with --model to generate a model policy.');
            }

            return $stub;
        }

        $target = $this->qualifyModel($model);
        $actor = $this->userProviderModel($guard);
        $targetName = class_basename($target);
        $variable = Str::camel($targetName);
        $actorName = $this->replaceTypeImport($stub, 'namespacedUserModel', $actor, $name);
        if ($actor === $target) {
            $stub = str_replace("use {{ namespacedModel }};\n", '', $stub);
            $targetName = $actorName;
        } else {
            $targetName = $this->replaceTypeImport($stub, 'namespacedModel', $target, $name, $actorName);
        }

        return strtr($stub, [
            '{{ user }}' => $actorName,
            '{{ model }}' => $targetName,
            '{{ modelVariable }}' => $variable === 'user' ? 'model' : $variable,
        ]);
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->optionString('model') !== null
            ? $this->paths()->stub(__DIR__ . '/stubs/policy.stub')
            : $this->paths()->stub(__DIR__ . '/stubs/policy.plain.stub');
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\Policies';
    }

    /**
     * Interact further with the user if they were prompted for missing arguments.
     */
    protected function afterPromptingForMissingArguments(InputInterface $input, OutputInterface $output): void
    {
        if ($this->didReceiveOptions($input)) {
            return;
        }

        $model = suggest(
            'What model should this policy apply to? (Optional)',
            $this->findAvailableModels(),
        );

        if ($model !== '') {
            $input->setOption('model', $model);
        }
    }
}
