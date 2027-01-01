<?php

declare(strict_types=1);

namespace Hypervel\Wayfinder;

use BackedEnum;
use Closure;
use Hypervel\Contracts\Routing\UrlRoutable;
use Hypervel\Routing\Route as BaseRoute;
use Hypervel\Routing\RouteAction;
use Hypervel\Support\Collection;
use Hypervel\Support\Js;
use Hypervel\Support\Str;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Native as NativeSerializer;
use Laravel\SerializableClosure\Serializers\Signed as SignedSerializer;
use Laravel\SerializableClosure\Support\ReflectionClosure;
use Laravel\SerializableClosure\Support\SelfReference;
use Laravel\SerializableClosure\UnsignedSerializableClosure;
use ReflectionClass;
use ReflectionParameter;

use function class_exists;
use function is_scalar;
use function ltrim;
use function parse_url;
use function rtrim;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function trim;
use function unserialize;

/**
 * @phpstan-type ParsedUrl array{scheme?: string, host?: string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string}
 */
class Route
{
    /** @var null|ParsedUrl */
    private ?array $parsedRoot = null;

    /**
     * The normalized URL defaults keyed by route parameter name.
     *
     * @var Collection<string, null|bool|float|int|string>
     */
    private Collection $paramDefaults;

    /**
     * Create a new Wayfinder route wrapper.
     *
     * @param Collection<string, mixed> $paramDefaults
     * @param null|string $applicationUrl the owning application's configured URL
     */
    public function __construct(
        private BaseRoute $base,
        Collection $paramDefaults,
        private ?string $forcedScheme,
        private ControllerPathResolver $pathResolver,
        private BindingResolver $bindings,
        private ?string $applicationUrl,
    ) {
        $this->paramDefaults = $this->resolveParameterDefaults($paramDefaults);
    }

    /**
     * Determine whether the route resolves to a controller class.
     */
    public function hasController(): bool
    {
        return $this->base->getControllerClass() !== null;
    }

    /**
     * Return the controller's fully qualified class name as a dot-delimited namespace.
     */
    public function dotNamespace(): string
    {
        return str_replace('\\', '.', Str::chopStart($this->controller(), '\\'));
    }

    /**
     * Determine whether the controller is invokable (single __invoke method).
     */
    public function hasInvokableController(): bool
    {
        return $this->base->getActionName() === $this->base->getActionMethod();
    }

    /**
     * Return the PHP method name on the controller for this route.
     */
    public function method(): string
    {
        return $this->hasInvokableController()
            ? '__invoke'
            : $this->base->getActionMethod();
    }

    /**
     * Return the TypeScript-safe method name for the generated export.
     */
    public function jsMethod(): string
    {
        return $this->finalJsMethod($this->originalJsMethod());
    }

    /**
     * Return the unmodified method name as it appears on the controller.
     */
    public function originalJsMethod(): string
    {
        return $this->hasInvokableController()
            ? Str::afterLast($this->controller(), '\\')
            : $this->base->getActionMethod();
    }

    /**
     * Return the TypeScript-safe method name derived from the route's name.
     */
    public function namedMethod(): string
    {
        // @phpstan-ignore argument.type (only named routes are written to a named file)
        return $this->finalJsMethod(Str::afterLast($this->name(), '.'));
    }

    /**
     * Return the controller class with a leading namespace separator.
     */
    public function controller(): string
    {
        return $this->hasInvokableController()
            ? Str::start($this->base->getActionName(), '\\')
            // @phpstan-ignore argument.type (a controller route that is not invokable has a controller class)
            : Str::start($this->base->getControllerClass(), '\\');
    }

    /**
     * Return the Wayfinder Parameter objects describing each route parameter.
     *
     * @return Collection<int, Parameter>
     */
    public function parameters(): Collection
    {
        $routeOptionalParameters = collect($this->base->toSymfonyRoute()->getDefaults());

        $signatureParams = collect($this->base->signatureParameters(UrlRoutable::class));

        return collect($this->base->parameterNames())->map(function (string $name) use ($routeOptionalParameters, $signatureParams): Parameter {
            $routeOptional = $routeOptionalParameters->has($name);

            return new Parameter(
                $this->bindings,
                $name,
                $routeOptional || $this->paramDefaults->has($name),
                $routeOptional,
                $this->base->bindingFieldFor($name),
                $this->paramDefaults->get($name),
                $signatureParams->first(fn (ReflectionParameter $parameter) => Str::snake($parameter->getName()) === Str::snake($name)),
            );
        });
    }

    /**
     * Resolve URL defaults against this route's binding fields.
     *
     * @param Collection<string, mixed> $rawDefaults
     * @return Collection<string, null|bool|float|int|string>
     */
    private function resolveParameterDefaults(Collection $rawDefaults): Collection
    {
        /** @var Collection<string, null|bool|float|int|string> $defaults */
        $defaults = collect();

        foreach ($this->base->parameterNames() as $name) {
            $field = $this->base->bindingFieldFor($name);
            $lookup = $field === null ? $name : "{$name}:{$field}";

            if (! $rawDefaults->has($lookup)) {
                continue;
            }

            $value = $rawDefaults->get($lookup);
            $value = match (true) {
                $value instanceof UrlRoutable && $field !== null => $value->{$field},
                $value instanceof UrlRoutable => $value->getRouteKey(),
                $value instanceof BackedEnum => $value->value,
                default => $value,
            };

            // Routing unwraps enum-valued binding fields before final URL formatting.
            if ($field !== null && $value instanceof BackedEnum) {
                $value = $value->value;
            }

            if ($value !== null && ! is_scalar($value)) {
                continue;
            }

            $defaults->put($name, $value);
        }

        return $defaults;
    }

    /**
     * Return the HTTP verbs this route responds to.
     *
     * @return Collection<int, Verb>
     */
    public function verbs(): Collection
    {
        return collect($this->base->methods())->mapInto(Verb::class);
    }

    /**
     * Return the URI template used in the generated TypeScript output.
     */
    public function uri(): string
    {
        return Js::from($this->rawUri(), JSON_UNESCAPED_SLASHES)->toHtml();
    }

    /**
     * Return the URI template prefixed with the route's verbs, for keying routes that share a URI.
     */
    public function verbPrefixedUri(): string
    {
        return Js::from($this->keyVerbs()->implode('|') . ' ' . $this->rawUri(), JSON_UNESCAPED_SLASHES)->toHtml();
    }

    /**
     * Return the URL scheme that should prefix this route's URI (including '://').
     */
    public function scheme(): ?string
    {
        if ($this->base->httpOnly()) {
            return 'http://';
        }

        if ($this->base->httpsOnly()) {
            return 'https://';
        }

        return $this->forcedScheme;
    }

    /**
     * Return the route's domain (including any port).
     */
    public function domain(): ?string
    {
        if ($this->base->getDomain()) {
            return $this->base->getDomain();
        }

        return null;
    }

    /**
     * Return the route's name, normalising namespaced names for the generator.
     */
    public function name(): ?string
    {
        $name = $this->originalName();

        if (! $name || Str::endsWith($name, '.') || Str::startsWith($name, 'generated::')) {
            return null;
        }

        if (str_contains($name, '::')) {
            return 'namespaced.' . str_replace('::', '.', $name);
        }

        return $name;
    }

    /**
     * Return the route's unmodified name.
     */
    public function originalName(): ?string
    {
        return $this->base->getName();
    }

    /**
     * Return a project-relative path to the controller (or closure) file.
     */
    public function controllerPath(): string
    {
        $controller = $this->controller();

        if ($controller === '\Closure') {
            // @phpstan-ignore argument.type (a route's closure or controller method is declared in a source file)
            $path = $this->pathResolver->resolve((new ReflectionClosure($this->closure()))->getFileName());

            if (str_contains($path, 'laravel-serializable-closure')) {
                return '[serialized-closure]';
            }

            return $path;
        }

        if (! class_exists($controller)) {
            return '[unknown]';
        }

        $reflection = new ReflectionClass($controller);
        $method = $this->method();
        $fileName = $reflection->hasMethod($method)
            ? ($reflection->getMethod($method)->getFileName() ?: $reflection->getFileName())
            : $reflection->getFileName();

        return $this->pathResolver->resolve((string) $fileName);
    }

    /**
     * Return the starting line number of the controller method (or closure).
     */
    public function controllerMethodLineNumber(): int
    {
        $controller = $this->controller();

        if ($controller === '\Closure') {
            // @phpstan-ignore return.type (a route's closure or controller method is declared in a source file)
            return (new ReflectionClosure($this->closure()))->getStartLine();
        }

        if (! class_exists($controller)) {
            return 0;
        }

        $reflection = (new ReflectionClass($controller));

        if ($reflection->hasMethod($this->method())) {
            // @phpstan-ignore return.type (a route's closure or controller method is declared in a source file)
            return $reflection->getMethod($this->method())->getStartLine();
        }

        return 0;
    }

    /**
     * Return the verbs that identify this route in a shared-URI key, omitting HEAD alongside GET.
     *
     * @return Collection<int, string>
     */
    private function keyVerbs(): Collection
    {
        $verbs = $this->verbs()->pluck('actual');

        return $verbs->contains('get') ? $verbs->reject(fn (string $verb) => $verb === 'head') : $verbs;
    }

    /**
     * Build the unquoted URI template, including the base path, domain, and URL defaults.
     */
    private function rawUri(): string
    {
        $defaultParams = $this->paramDefaults->mapWithKeys(fn (mixed $value, string $key) => ["{{$key}}" => "{{$key}?}"]);

        $uri = str($this->base->uri)->start('/')->toString();

        if (($basePath = $this->basePath()) !== '') {
            $uri = str($basePath)->finish('/')->append(ltrim($uri, '/'))->toString();
        }

        if (($domain = $this->domain()) !== null) {
            $uri = ($this->scheme() ?? '//') . $domain . $uri;
        }

        $uri = str($uri)
            ->replace($defaultParams->keys()->all(), $defaultParams->values()->all())
            ->toString();

        if ($uri !== '/') {
            $uri = rtrim($uri, '/');
        }

        return $uri;
    }

    /**
     * Apply the TypeScript safe-method transformation with the 'Method' suffix.
     */
    private function finalJsMethod(string $method): string
    {
        return TypeScript::safeMethod($method, 'Method');
    }

    /**
     * Return the path component of the configured app URL, prefixed with '/'.
     */
    private function basePath(): string
    {
        $parts = $this->getParsedRoot();

        if (! isset($parts['path'])) {
            return '';
        }

        $path = '/' . trim($parts['path'], '/');

        return $path === '/' ? '' : $path;
    }

    /**
     * Parse and memoise the components of the configured app URL.
     *
     * @return ParsedUrl
     */
    private function getParsedRoot(): array
    {
        if ($this->parsedRoot !== null) {
            return $this->parsedRoot;
        }

        // Forced root support is intentionally omitted because URL::useOrigin()
        // is request-scoped in Hypervel.
        $url = $this->applicationUrl;

        if ($url === null || $url === '') {
            return $this->parsedRoot = [];
        }

        if (str_starts_with($url, '//')) {
            $url = 'http:' . $url;
        }

        return $this->parsedRoot = parse_url($url) ?: [];
    }

    /**
     * Return the closure backing the route's action.
     */
    private function closure(): Closure
    {
        return RouteAction::containsSerializedClosure($this->base->getAction())
            ? unserialize($this->base->getAction('uses'), ['allowed_classes' => [
                SerializableClosure::class,
                UnsignedSerializableClosure::class,
                NativeSerializer::class,
                SignedSerializer::class,
                SelfReference::class,
            ]])->getClosure()
            : $this->base->getAction('uses');
    }
}
