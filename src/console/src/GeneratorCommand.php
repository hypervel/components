<?php

declare(strict_types=1);

namespace Hypervel\Console;

use Closure;
use Hypervel\Console\Concerns\CreatesMatchingTest;
use Hypervel\Console\Concerns\FindsAvailableModels;
use Hypervel\Console\Concerns\InteractsWithModules;
use Hypervel\Contracts\Console\PromptsForMissingInput;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use RuntimeException;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

use function array_any;
use function array_key_exists;
use function array_slice;
use function dirname;
use function explode;
use function Hypervel\Support\php_binary;
use function implode;
use function is_dir;
use function ltrim;
use function octdec;
use function preg_match;
use function rtrim;
use function sort;
use function sprintf;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function trim;

abstract class GeneratorCommand extends Command implements PromptsForMissingInput
{
    use FindsAvailableModels {
        findAvailableModels as protected findAvailableModelsIn;
    }
    use InteractsWithModules;

    /**
     * The filesystem instance.
     */
    protected Filesystem $files;

    /**
     * The type of class being generated.
     */
    protected string $type = '';

    /**
     * Whether to execute in a coroutine environment.
     */
    protected bool $coroutine = false;

    /**
     * Reserved names that cannot be used for generation.
     *
     * @var string[]
     */
    protected array $reservedNames = [
        '__halt_compiler',
        'abstract',
        'and',
        'array',
        'as',
        'break',
        'callable',
        'case',
        'catch',
        'class',
        'clone',
        'const',
        'continue',
        'declare',
        'default',
        'die',
        'do',
        'echo',
        'else',
        'elseif',
        'empty',
        'enddeclare',
        'endfor',
        'endforeach',
        'endif',
        'endswitch',
        'endwhile',
        'enum',
        'eval',
        'exit',
        'extends',
        'false',
        'final',
        'finally',
        'fn',
        'for',
        'foreach',
        'function',
        'global',
        'goto',
        'if',
        'implements',
        'include',
        'include_once',
        'instanceof',
        'insteadof',
        'interface',
        'isset',
        'list',
        'match',
        'namespace',
        'new',
        'or',
        'parent',
        'print',
        'private',
        'protected',
        'public',
        'readonly',
        'require',
        'require_once',
        'return',
        'self',
        'static',
        'switch',
        'throw',
        'trait',
        'true',
        'try',
        'unset',
        'use',
        'var',
        'while',
        'xor',
        'yield',
        '__CLASS__',
        '__DIR__',
        '__FILE__',
        '__FUNCTION__',
        '__LINE__',
        '__METHOD__',
        '__NAMESPACE__',
        '__TRAIT__',
    ];

    /**
     * Create a new generator command instance.
     */
    public function __construct(Filesystem $files = new Filesystem)
    {
        parent::__construct();

        if (isset(class_uses_recursive($this)[CreatesMatchingTest::class])) {
            $this->addTestOptions(); // @phpstan-ignore method.notFound (provided by CreatesMatchingTest, checked above)
        }

        $this->addPathAndNamespaceOptions();

        $this->files = $files;
    }

    /**
     * Add the --target-path and --target-namespace options to the command definition.
     *
     * Added via getDefinition() rather than getOptions() so they are always
     * available regardless of whether a subclass overrides getOptions().
     */
    protected function addPathAndNamespaceOptions(): void
    {
        $definition = $this->getDefinition();

        $definition->addOption(new InputOption(
            'target-path',
            null,
            InputOption::VALUE_OPTIONAL,
            'The location where the file should be created'
        ));

        $definition->addOption(new InputOption(
            'target-namespace',
            'N',
            InputOption::VALUE_OPTIONAL,
            'The namespace for the class'
        ));

        $definition->addOption(new InputOption(
            'module',
            'M',
            InputOption::VALUE_REQUIRED,
            'The module to generate the file in'
        ));
    }

    /**
     * Get the stub file for the generator.
     */
    abstract protected function getStub(): string;

    /**
     * Execute the console command.
     *
     * @throws FileNotFoundException
     */
    public function handle(): bool|int
    {
        // First we need to ensure that the given name is not a reserved word within the PHP
        // language and that the class name will actually be valid. If it is not valid we
        // can error now and prevent from polluting the filesystem using invalid files.
        // Unlike Laravel, this fails so the command exits with an error and generates no companion files.
        if ($this->isReservedName($this->getNameInput())) {
            $this->fail('The name "' . $this->getNameInput() . '" is reserved by PHP.');
        }

        $this->localModule();

        $name = $this->qualifyClass($this->getNameInput());

        $path = $this->getPath($name);

        // Next, We will check to see if the class already exists. If it does, we don't want
        // to create the class and overwrite the user's code. So, we will bail out so the
        // code is untouched. Otherwise, we will continue generating this class' files.
        if ((! $this->hasOption('force')
             || ! $this->option('force'))
             && $this->alreadyExists($this->getNameInput())) {
            $this->components->error($this->type . ' already exists.');

            return false;
        }

        // Next, we will generate the path to the location where this class' file should get
        // written. Then, we will build the class and make the proper replacements on the
        // stub files so that it gets the correctly formatted namespace and class name.
        $contents = $this->sortImports($this->buildClass($name));

        $this->ensureGeneratedCodeCompiles($path, $contents);

        $this->makeDirectory($path);

        $this->replaceFile($path, $contents);

        $info = $this->type;

        if (isset(class_uses_recursive($this)[CreatesMatchingTest::class])) {
            $this->handleTestCreation($path); // @phpstan-ignore method.notFound (provided by CreatesMatchingTest, checked above)
        }

        $this->components->info(sprintf('%s [%s] created successfully.', $info, $path));

        return self::SUCCESS;
    }

    /**
     * Parse the class name and format according to the root namespace.
     */
    protected function qualifyClass(string $name): string
    {
        $name = ltrim($name, '\/');

        $name = str_replace('/', '\\', $name);

        $targetNamespace = $this->option('target-namespace');

        if (! empty($targetNamespace)) {
            return $targetNamespace . '\\' . $name;
        }

        $rootNamespace = $this->rootNamespace();

        if (Str::startsWith($name, $rootNamespace)) {
            return $name;
        }

        return $this->qualifyClass(
            $this->getDefaultNamespace(trim($rootNamespace, '\\')) . '\\' . $name
        );
    }

    /**
     * Qualify the given model class base name.
     *
     * @return class-string
     */
    protected function qualifyModel(string $model): string
    {
        $model = ltrim($model, '\/');

        $model = str_replace('/', '\\', $model);

        $rootNamespace = $this->rootNamespace();

        if (Str::startsWith($model, $rootNamespace)) {
            return $model;
        }

        return is_dir($this->sourcePath('Models'))
            ? $rootNamespace . 'Models\\' . $model
            : $rootNamespace . $model;
    }

    /**
     * Qualify the given view name for the target module when one is selected.
     */
    protected function qualifyView(string $view): string
    {
        if ($module = $this->localModule()) {
            return "{$module->name}::{$view}";
        }

        return $view;
    }

    // Laravel's deprecated possibleModels() alias is omitted; use findAvailableModels().

    /**
     * Get a list of possible model names.
     *
     * @return array<int, string>
     */
    protected function findAvailableModels(?string $sourcePath = null): array
    {
        return $this->findAvailableModelsIn($sourcePath ?? $this->sourcePath());
    }

    /**
     * Get a list of possible event names.
     *
     * @return array<int, string>
     */
    protected function possibleEvents(): array
    {
        $eventPath = $this->sourcePath('Events');

        if (! is_dir($eventPath)) {
            return [];
        }

        return (new Collection(Finder::create()->files()->depth(0)->in($eventPath)))
            ->map(fn ($file) => $file->getBasename('.php'))
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace;
    }

    /**
     * Determine if the class already exists.
     */
    protected function alreadyExists(string $rawName): bool
    {
        return $this->files->exists($this->getPath($this->qualifyClass($rawName)));
    }

    /**
     * Get the destination class path.
     */
    protected function getPath(string $name): string
    {
        if ($targetPath = $this->option('target-path')) {
            $className = Str::afterLast($name, '\\');

            if (str_starts_with($targetPath, '/')) {
                return rtrim($targetPath, '/') . '/' . $className . '.php';
            }

            return $this->hypervel->basePath(trim($targetPath, '/') . '/' . $className . '.php');
        }

        $name = Str::replaceFirst($this->rootNamespace(), '', $name);

        return $this->sourcePath(str_replace('\\', '/', $name) . '.php');
    }

    /**
     * Build the directory for the class if necessary.
     */
    protected function makeDirectory(string $path): string
    {
        $this->files->ensureDirectoryExists(dirname($path), 0777);

        return $path;
    }

    /**
     * Replace a generated file while preserving its permissions.
     */
    protected function replaceFile(string $path, string $contents): void
    {
        $mode = null;

        if ($this->files->exists($path)) {
            $permissions = $this->files->chmod($path);

            if ($permissions === false) {
                throw new RuntimeException("Unable to determine the permissions for [{$path}].");
            }

            $mode = octdec($permissions);
        }

        $this->files->replace($path, $contents, $mode);
    }

    /**
     * Build the class with the given name.
     *
     * @throws FileNotFoundException
     */
    protected function buildClass(string $name): string
    {
        $stub = $this->files->get($this->getStub());

        return $this->replaceNamespace($stub, $name)->replaceClass($stub, $name);
    }

    /**
     * Replace the namespace for the given stub.
     *
     * @return $this
     */
    protected function replaceNamespace(string &$stub, string $name): static
    {
        $searches = [
            ['DummyNamespace', 'DummyRootNamespace', 'NamespacedDummyUserModel'],
            ['{{ namespace }}', '{{ rootNamespace }}', '{{ namespacedUserModel }}'],
            ['{{namespace}}', '{{rootNamespace}}', '{{namespacedUserModel}}'],
        ];

        foreach ($searches as $search) {
            $stub = str_replace(
                $search,
                [$this->getNamespace($name), $this->rootNamespace(), $this->userProviderModel()],
                $stub
            );
        }

        return $this;
    }

    /**
     * Get the full namespace for a given class, without the class name.
     */
    protected function getNamespace(string $name): string
    {
        return trim(implode('\\', array_slice(explode('\\', $name), 0, -1)), '\\');
    }

    /**
     * Replace the class name for the given stub.
     */
    protected function replaceClass(string $stub, string $name): string
    {
        $class = str_replace($this->getNamespace($name) . '\\', '', $name);

        return str_replace(['DummyClass', '{{ class }}', '{{class}}'], $class, $stub);
    }

    /**
     * Alphabetically sort the imports for the given stub.
     */
    protected function sortImports(string $stub): string
    {
        if (preg_match('/(?P<imports>(?:^use [^;{]+;$\n?)+)/m', $stub, $match)) {
            $imports = explode("\n", trim($match['imports']));

            sort($imports);

            return str_replace(trim($match['imports']), implode("\n", $imports), $stub);
        }

        return $stub;
    }

    /**
     * Get the desired class name from the input.
     */
    protected function getNameInput(): string
    {
        $name = trim($this->argument('name'));

        if (Str::endsWith($name, '.php')) {
            return Str::substr($name, 0, -4);
        }

        return $name;
    }

    /**
     * Get the root namespace for the class.
     */
    protected function rootNamespace(): string
    {
        return $this->localModule()?->namespace() ?? $this->hypervel->getNamespace();
    }

    /**
     * Get the path to the target source directory.
     */
    protected function sourcePath(string $path = ''): string
    {
        if ($module = $this->localModule()) {
            return $module->sourcePath($path);
        }

        return $this->hypervel->path($path);
    }

    /**
     * Get the path to the target database directory.
     */
    protected function databasePath(string $path = ''): string
    {
        if ($module = $this->localModule()) {
            return $module->path($path === '' ? 'database' : 'database/' . ltrim($path, '/'));
        }

        return $this->hypervel->databasePath($path);
    }

    /**
     * Get the path to the target configuration directory.
     */
    protected function configPath(string $path = ''): string
    {
        if ($module = $this->localModule()) {
            return $module->path($path === '' ? 'config' : 'config/' . ltrim($path, '/'));
        }

        return $this->hypervel->configPath($path);
    }

    /**
     * Get the path to the target tests directory.
     */
    protected function testsPath(string $path = ''): string
    {
        if ($module = $this->localModule()) {
            return $module->path($path === '' ? 'tests' : 'tests/' . ltrim($path, '/'));
        }

        return $this->hypervel->basePath($path === '' ? 'tests' : 'tests/' . ltrim($path, '/'));
    }

    /**
     * Get the model for the default guard's user provider.
     */
    protected function userProviderModel(): ?string
    {
        // Best-effort guess: console may run without the auth package installed.
        if (! $this->hypervel->bound('auth')) {
            return null;
        }

        $config = $this->hypervel->make('config');

        if (! $config->has('auth.defaults.guard')) {
            return null;
        }

        $provider = $config->nullableString('auth.guards.' . $this->hypervel->make('auth')->getDefaultDriver() . '.provider', null);

        return $config->nullableString("auth.providers.{$provider}.model", null);
    }

    /**
     * Check whether the given name is reserved.
     */
    protected function isReservedName(string $name): bool
    {
        $name = strtolower($name);

        return array_any($this->reservedNames, fn ($reservedName) => strtolower($reservedName) === $name);
    }

    /**
     * Ensure the generated PHP compiles before it is written.
     *
     * Unlike Laravel, the command fails before writing the file, even with --force, instead of creating one that PHP
     * refuses to load, such as a class named like a class it imports.
     */
    protected function ensureGeneratedCodeCompiles(string $path, string $contents): void
    {
        // Blade views are compiled by Blade before PHP reads them.
        if (! str_ends_with($path, '.php') || str_ends_with($path, '.blade.php')) {
            return;
        }

        $process = new Process([php_binary(), '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-l'], input: $contents);

        if ($process->run() !== 0) {
            $this->fail(sprintf('The generated file [%s] is not valid PHP. %s', $path, trim($process->getErrorOutput())));
        }
    }

    /**
     * Get the first view directory path from the application configuration or the target module.
     */
    protected function viewPath(string $path = ''): string
    {
        if ($module = $this->localModule()) {
            $views = $module->path('resources/views');

            return $views . ($path !== '' ? DIRECTORY_SEPARATOR . ltrim($path, DIRECTORY_SEPARATOR) : '');
        }

        $views = $this->hypervel->make('config')->array('view.paths')[0]
            ?? $this->hypervel->basePath('resources/views');

        return $views . ($path ? DIRECTORY_SEPARATOR . $path : $path);
    }

    /**
     * Run the given console command.
     *
     * @param array<array-key, mixed> $arguments
     */
    protected function runCommand(SymfonyCommand|string $command, array $arguments, OutputInterface $output): int
    {
        if (($module = $this->option('module')) !== null
            && ! array_key_exists('--module', $arguments)
            && ! array_key_exists('-M', $arguments)
            && $this->resolveCommand($command)->getDefinition()->hasOption('module')) {
            $arguments['--module'] = $module;
        }

        return parent::runCommand($command, $arguments, $output);
    }

    /**
     * Get the console command arguments.
     */
    protected function getArguments(): array
    {
        return [
            ['name', InputArgument::REQUIRED, 'The name of the ' . strtolower($this->type)],
        ];
    }

    /**
     * Prompt for missing input arguments using the returned questions.
     *
     * @return array<string, array{string, string}|Closure(): (array<int, string>|bool|int|string)|string>
     */
    protected function promptForMissingArgumentsUsing(): array
    {
        return [
            'name' => [
                'What should the ' . strtolower($this->type) . ' be named?',
                match ($this->type) {
                    'Cast' => 'E.g. Json',
                    'Channel' => 'E.g. OrderChannel',
                    'Console command' => 'E.g. SendEmails',
                    'Component' => 'E.g. Alert',
                    'Controller' => 'E.g. UserController',
                    'Event' => 'E.g. PodcastProcessed',
                    'Exception' => 'E.g. InvalidOrderException',
                    'Factory' => 'E.g. PostFactory',
                    'Job' => 'E.g. ProcessPodcast',
                    'Listener' => 'E.g. SendPodcastNotification',
                    'Mailable' => 'E.g. OrderShipped',
                    'Middleware' => 'E.g. EnsureTokenIsValid',
                    'Model' => 'E.g. Flight',
                    'Notification' => 'E.g. InvoicePaid',
                    'Observer' => 'E.g. UserObserver',
                    'Policy' => 'E.g. PostPolicy',
                    'Provider' => 'E.g. ElasticServiceProvider',
                    'Request' => 'E.g. StorePodcastRequest',
                    'Resource' => 'E.g. UserResource',
                    'Rule' => 'E.g. Uppercase',
                    'Scope' => 'E.g. TrendingScope',
                    'Seeder' => 'E.g. UserSeeder',
                    'Test' => 'E.g. UserTest',
                    default => '',
                },
            ],
        ];
    }
}
