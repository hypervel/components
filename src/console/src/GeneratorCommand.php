<?php

declare(strict_types=1);

namespace Hypervel\Console;

use ArrayObject;
use Closure;
use Hypervel\Console\Concerns\CreatesMatchingTest;
use Hypervel\Console\Concerns\FindsAvailableModels;
use Hypervel\Console\Concerns\InteractsWithModules;
use Hypervel\Contracts\Console\PromptsForMissingInput;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Collection;
use Hypervel\Support\Modules\ModuleRegistry;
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
use function class_exists;
use function dirname;
use function explode;
use function Hypervel\Support\php_binary;
use function implode;
use function interface_exists;
use function intval;
use function is_dir;
use function ltrim;
use function preg_match;
use function rtrim;
use function sort;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strcasecmp;
use function strtolower;
use function trim;

abstract class GeneratorCommand extends Command implements PromptsForMissingInput
{
    use FindsAvailableModels {
        findAvailableModels as protected findAvailableModelsIn;
    }
    use InteractsWithModules;

    /** @var ArrayObject<array-key, Closure(): void> Shared only by the command and its companions. */
    final protected ArrayObject $pending;

    private ?string $sourceNamespace = null;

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

        $this->files = $files;

        $this->getDefinition()->addOption(new InputOption(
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

    final public function handle(): int
    {
        $outer = ! isset($this->pending);
        $this->pending ??= new ArrayObject;

        try {
            if ($this->generatesClass()) {
                $this->selectModule($this->getNameInput());
            }
            if ($this->paths()->package && $this->option('module') === null) {
                $module = $this->hypervel->make(ModuleRegistry::class)->forPath($this->paths()->root);
                $this->input->setOption('module', $module?->name);
            }
            $this->localModule();
            $this->generate();

            if ($outer) {
                foreach ($this->pending as $write) {
                    $write();
                }
            }

            return self::SUCCESS;
        } finally {
            unset($this->pending);
            $this->sourceNamespace = null;
        }
    }

    protected function generatesClass(): bool
    {
        return true;
    }

    protected function generate(): void
    {
        $input = $this->getNameInput();
        $generatesClass = $this->generatesClass();
        if ($generatesClass && $this->isReservedName(class_basename($input))) {
            $this->fail('The name "' . $input . '" is reserved by PHP.');
        }

        $name = $generatesClass ? $this->qualifyClass($input) : $input;
        $path = $this->getPath($name);
        $this->queueFile($path, $this->sortImports($this->buildClass($name)), $this->type);

        if (isset(class_uses_recursive($this)[CreatesMatchingTest::class])) {
            $this->handleTestCreation($name); // @phpstan-ignore method.notFound (provided by CreatesMatchingTest, checked above)
        }
    }

    private function selectModule(string $name): void
    {
        $class = str_replace('/', '\\', ltrim($name, '\/'));
        if (! str_contains($class, '\\') && ! str_starts_with($name, '\\')) {
            return;
        }

        $module = $this->hypervel->make(ModuleRegistry::class)->forClass($class);
        $selected = $this->option('module');
        if ($module !== null) {
            if ($selected !== null && $selected !== $module->name) {
                $this->fail("Class [{$class}] belongs to module [{$module->name}]. Remove the conflicting --module option.");
            }
            $this->input->setOption('module', $module->name);
        } elseif ($this->paths()->owns($class)) {
            if ($selected !== null && $this->localModule()?->path() !== $this->paths()->root) {
                $this->fail("Class [{$class}] does not belong to module [{$selected}].");
            }
        } elseif (str_starts_with($name, '\\')) {
            $this->fail("Class [{$class}] must use a local PSR-4 mapping.");
        }
    }

    protected function queueFile(string $path, string $contents, string $type, bool $reuse = false): void
    {
        $this->paths()->ensureDestination($path);
        if (isset($this->pending[$path])) {
            $this->fail("Two outputs target [{$path}].");
        }

        if ($this->files->exists($path) && ! ($this->hasOption('force') && $this->option('force'))) {
            if ($reuse) {
                $this->pending[$path] = function () use ($path, $type): void {
                    $this->components->info("Using existing {$type} [{$path}].");
                };

                return;
            }

            $this->fail("{$type} [{$path}] already exists.");
        }

        $this->ensureGeneratedCodeCompiles($path, $contents);
        $this->pending[$path] = function () use ($path, $contents, $type): void {
            $this->makeDirectory($path);
            $this->replaceFile($path, $contents);
            $this->components->info(sprintf('%s [%s] created successfully.', $type, $path));
        };
    }

    protected function paths(): GeneratorPaths
    {
        return $this->hypervel->make(GeneratorPaths::class);
    }

    protected function qualifyClass(string $name): string
    {
        $name = str_replace('/', '\\', ltrim($name, '\/'));
        $root = $this->rootNamespace();

        if (str_starts_with($name, $root) || $this->paths()->owns($name)) {
            return $name;
        }

        return $this->getDefaultNamespace(rtrim($root, '\\')) . '\\' . $name;
    }

    protected function relativeClassName(?string $class = null): string
    {
        $class ??= $this->qualifyClass($this->getNameInput());
        $root = rtrim($this->rootNamespace(), '\\');
        $prefix = $this->getDefaultNamespace($root) . '\\';

        return Str::after($class, str_starts_with($class, $prefix) ? $prefix : $root . '\\');
    }

    protected function modelNamespace(): string
    {
        return $this->rootNamespace() . (is_dir($this->sourcePath('Models')) ? 'Models\\' : '');
    }

    protected function qualifyModel(string $model): string
    {
        return $this->qualifyReference($model, $this->modelNamespace(), 'make:model');
    }

    protected function qualifyReference(string $name, string $namespace, string $generator): string
    {
        $class = str_replace('/', '\\', ltrim($name, '\/'));
        if ($class === '' || preg_match('/[^A-Za-z0-9_\\\]/', $class)) {
            $this->fail("Invalid class name [{$name}].");
        }

        $module = $this->hypervel->make(ModuleRegistry::class)->forClass($class);
        $mapped = $module !== null || $this->paths()->owns($class);
        if ($mapped || ! str_starts_with($name, '\\')) {
            $local = $mapped ? $class : $namespace . $class;
            $path = $this->paths()->classPath($local, $mapped ? $module : $this->localModule());
            if (isset($this->pending[$path]) || $this->files->isFile($path)) {
                return $local;
            }
        }

        if ((str_contains($name, '\\') || str_contains($name, '/')) && (class_exists($class) || interface_exists($class))) {
            return $class;
        }

        $this->fail(isset($local)
            ? "Type [{$local}] does not exist. Run {$generator} first."
            : "Type [{$class}] does not exist.");
    }

    protected function qualifyView(string $view): string
    {
        [$namespace] = $this->viewDirectory($view);
        $name = Str::after($view, '::');

        return $namespace === null ? $name : "{$namespace}::{$name}";
    }

    /** @return array{?string, string} */
    private function viewDirectory(string $name): array
    {
        $namespace = str_contains($name, '::') ? Str::before($name, '::') : null;
        if ($module = $this->localModule()) {
            if ($namespace !== null && $namespace !== $module->name) {
                $this->fail("The view must be in module [{$module->name}].");
            }

            return [$module->name, $module->path('resources/views')];
        }
        if ($this->paths()->package) {
            return $this->paths()->viewDirectory($namespace);
        }
        if ($namespace !== null) {
            $this->fail('Use --module to select a module for this view.');
        }

        return [null, $this->hypervel->make('config')->array('view.paths')[0] ?? $this->hypervel->resourcePath('views')];
    }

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

    protected function getPath(string $name): string
    {
        return $this->paths()->classPath($name, $this->localModule());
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

            $mode = intval($permissions, 8);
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

        return $this->generatesClass() ? $this->replaceNamespace($stub, $name)->replaceClass($stub, $name) : $stub;
    }

    /**
     * Replace the namespace for the given stub.
     *
     * @return $this
     */
    protected function replaceNamespace(string &$stub, string $name): static
    {
        $searches = [
            ['DummyNamespace', 'DummyRootNamespace'],
            ['{{ namespace }}', '{{ rootNamespace }}'],
            ['{{namespace}}', '{{rootNamespace}}'],
        ];

        $values = [$this->getNamespace($name), $this->rootNamespace()];
        foreach ($searches as $search) {
            $stub = str_replace($search, $values, $stub);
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
        $class = class_basename($name);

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
        return $this->localModule()?->namespace() ?? $this->sourceNamespace ??= $this->paths()->sourceNamespace(
            str_replace('/', '\\', ltrim($this->getNameInput(), '\/'))
        );
    }

    /**
     * Get the path to the target source directory.
     */
    protected function sourcePath(string $path = ''): string
    {
        if ($module = $this->localModule()) {
            return $module->sourcePath($path);
        }

        return $this->paths()->sourcePath($this->rootNamespace(), $path);
    }

    protected function databaseNamespace(): string
    {
        return ($this->localModule() || $this->paths()->package ? $this->rootNamespace() : '') . 'Database\\';
    }

    /**
     * Get the path to the target configuration directory.
     */
    protected function configPath(string $path = ''): string
    {
        if ($module = $this->localModule()) {
            return $module->path($path === '' ? 'config' : 'config/' . ltrim($path, '/'));
        }

        return $this->paths()->package ? $this->hypervel->projectPath('config/' . $path) : $this->hypervel->configPath($path);
    }

    protected function testNamespacePrefix(): string
    {
        $module = $this->localModule();
        if ($module !== null && $module->path() !== $this->paths()->root) {
            return $module->namespace() . 'Tests\\';
        }

        return $this->paths()->testNamespace(str_replace('/', '\\', ltrim($this->getNameInput(), '\/')));
    }

    protected function testCase(string $prefix): string
    {
        if (! $this->paths()->package) {
            return 'Tests\TestCase';
        }

        return class_exists($prefix . 'TestCase') ? $prefix . 'TestCase' : 'Hypervel\Testbench\TestCase';
    }

    protected function replaceTypeImport(string &$stub, string $placeholder, string $type, string $name, string $imported = ''): string
    {
        $short = class_basename($type);
        $token = '{{ ' . $placeholder . ' }}';
        if (strcasecmp($short, class_basename($name)) === 0 || strcasecmp($short, $imported) === 0) {
            $stub = str_replace("use {$token};\n", '', $stub);

            return '\\' . $type;
        }

        $stub = str_replace($token, $type, $stub);

        return $short;
    }

    protected function userProviderModel(?string $guard = null): string
    {
        $config = $this->hypervel->make('config');

        if ($guard === null || $guard === '') {
            $guard = $config->nullableString('auth.defaults.guard', null);
        }

        $model = null;
        if ($guard !== null) {
            $provider = $config->nullableString("auth.guards.{$guard}.provider", null);
            if ($provider === null && $config->nullableArray("auth.guards.{$guard}", null) === null) {
                $this->fail("Auth guard [{$guard}] is not defined.");
            }

            if ($provider !== null) {
                $model = $config->nullableString("auth.providers.{$provider}.model", null);
            }
        }

        return $model ?? $this->modelNamespace() . 'User';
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

    protected function viewPath(string $path = ''): string
    {
        [, $directory] = $this->viewDirectory($path);
        $relative = str_replace(['.', '\\'], '/', Str::after($path, '::'));

        return $relative === '' ? $directory : $directory . '/' . ltrim($relative, '/');
    }

    /** @param array<array-key, mixed> $arguments */
    protected function runResolvedCommand(SymfonyCommand $command, array $arguments, OutputInterface $output): int
    {
        if ($command instanceof self && isset($this->pending)) {
            $command->pending = $this->pending;
            $command->sourceNamespace = $this->sourceNamespace;
        }

        if (($module = $this->option('module')) !== null
            && ! array_key_exists('--module', $arguments)
            && ! array_key_exists('-M', $arguments)
            && $command->getDefinition()->hasOption('module')) {
            $arguments['--module'] = $module;
        }

        $status = parent::runResolvedCommand($command, $arguments, $output);
        if ($status !== self::SUCCESS) {
            $this->fail("Command [{$command->getName()}] failed.");
        }

        return $status;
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
                    'Controller' => 'E.g. ShowPostController',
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
