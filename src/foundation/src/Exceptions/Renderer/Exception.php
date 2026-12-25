<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Exceptions\Renderer;

use Closure;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Foundation\Bootstrap\HandleExceptions;
use Hypervel\Http\Request;
use Hypervel\Support\Collection;
use Hypervel\Support\Composer;
use Hypervel\Support\Number;
use Hypervel\Support\Str;
use Symfony\Component\ErrorHandler\Exception\FlattenException;

use function array_filter;
use function array_key_last;
use function array_map;
use function array_reverse;
use function array_shift;
use function array_values;
use function count;
use function gettype;
use function implode;
use function json_encode;
use function realpath;
use function str_replace;

class Exception
{
    /**
     * Create a new exception renderer instance.
     *
     * @param FlattenException $exception The "flattened" exception instance
     * @param Listener $listener The exception listener that collects query data
     */
    public function __construct(
        protected FlattenException $exception,
        protected Request $request,
        protected Listener $listener,
        protected string $basePath,
    ) {
    }

    /**
     * Get the exception title.
     */
    public function title(): string
    {
        return $this->exception->getStatusText();
    }

    /**
     * Get the exception message.
     */
    public function message(): string
    {
        return $this->exception->getMessage();
    }

    /**
     * Get the exception class name.
     */
    public function class(): string
    {
        return $this->exception->getClass();
    }

    /**
     * Get the exception code.
     */
    public function code(): int|string
    {
        return $this->exception->getCode();
    }

    /**
     * Get the HTTP status code.
     */
    public function httpStatusCode(): int
    {
        return $this->exception->getStatusCode();
    }

    /**
     * Get the previous exceptions in the chain.
     *
     * @return Collection<int, static>
     */
    public function previousExceptions(): Collection
    {
        return once(fn () => (new Collection($this->exception->getAllPrevious()))->map(
            fn ($previous) => new static($previous, $this->request, $this->listener, $this->basePath),
        ));
    }

    /**
     * Get the exception's frames.
     *
     * @return Collection<int, Frame>
     */
    public function frames(): Collection
    {
        return once(function () {
            $classMap = array_map(function ($path) {
                return (string) realpath($path);
            }, Composer::getLoader()->getClassMap());

            $trace = $this->exception->getTrace();

            if (count($trace) > 1 && empty($trace[0]['class']) && empty($trace[0]['function'])) {
                $trace[0]['class'] = $trace[1]['class'] ?? '';
                $trace[0]['type'] = $trace[1]['type'] ?? '';
                $trace[0]['function'] = $trace[1]['function'] ?? '';
                $trace[0]['args'] = $trace[1]['args'] ?? [];
            }

            $trace = array_values(array_filter(
                $trace,
                fn ($trace) => isset($trace['file']),
            ));

            if (($trace[1]['class'] ?? '') === HandleExceptions::class) {
                array_shift($trace);
                array_shift($trace);
            }

            $frames = [];
            $previousFrame = null;

            foreach (array_reverse($trace) as $frameData) {
                $frame = new Frame($this->exception, $classMap, $frameData, $this->basePath, $previousFrame);
                $frames[] = $frame;
                $previousFrame = $frame;
            }

            $frames = array_reverse($frames);

            foreach ($frames as $frame) {
                if (! $frame->isFromVendor()) {
                    $frame->markAsMain();
                    break;
                }
            }

            return new Collection($frames);
        });
    }

    /**
     * Get the exception's frames grouped by vendor status.
     *
     * @return array<int, array{is_vendor: bool, frames: array<int, Frame>}>
     */
    public function frameGroups(): array
    {
        $groups = [];

        foreach ($this->frames() as $frame) {
            $isVendor = $frame->isFromVendor();

            // @phpstan-ignore offsetAccess.notFound (appending frames preserves each group's is_vendor flag)
            if (empty($groups) || $groups[array_key_last($groups)]['is_vendor'] !== $isVendor) {
                $groups[] = [
                    'is_vendor' => $isVendor,
                    'frames' => [],
                ];
            }

            $groups[array_key_last($groups)]['frames'][] = $frame;
        }

        // @phpstan-ignore return.type (appending frames preserves each group's is_vendor flag)
        return $groups;
    }

    /**
     * Get the exception's request instance.
     */
    public function request(): Request
    {
        return $this->request;
    }

    /**
     * Get the request's headers.
     *
     * @return array<array-key, string>
     */
    public function requestHeaders(): array
    {
        return array_map(function (array $header) {
            return implode(', ', $header);
        }, $this->request()->headers->all());
    }

    /**
     * Get the request's body parameters.
     */
    public function requestBody(): ?string
    {
        if (empty($payload = $this->request()->all())) {
            return null;
        }

        $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return str_replace('\\', '', $json);
    }

    /**
     * Get the application's route context.
     *
     * @return array<string, string>
     */
    public function applicationRouteContext(): array
    {
        $route = $this->request()->route();

        return $route ? array_filter([
            'controller' => $route->getActionName(),
            'route name' => $route->getName() ?: null,
            'middleware' => implode(', ', array_map(function ($middleware) {
                return $middleware instanceof Closure ? 'Closure' : $middleware;
            }, $route->gatherMiddleware())),
        ]) : [];
    }

    /**
     * Get the application's route parameters context.
     */
    public function applicationRouteParametersContext(): ?string
    {
        $parameters = $this->request()->route()?->parameters();

        if (! $parameters) {
            return null;
        }

        return json_encode(array_map(
            fn ($value) => $value instanceof Model ? $value->withoutRelations() : $value,
            $parameters
        ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: null;
    }

    /**
     * Get the application's SQL queries.
     *
     * @return array<int, array{connectionName: ?string, time: ?float, sql: string}>
     */
    public function applicationQueries(): array
    {
        return array_map(function (array $query): array {
            $bindings = array_map(static fn (mixed $binding): string => match (gettype($binding)) {
                'integer' => (string) $binding,
                'double' => Number::toString($binding),
                'NULL' => 'NULL',
                default => "'{$binding}'",
            }, $query['bindings']);

            // Fill original placeholders so question marks inside values are not replaced again.
            return [
                'connectionName' => $query['connectionName'],
                'time' => $query['time'],
                'sql' => Str::replaceArray('?', $bindings, $query['sql']),
            ];
        }, $this->listener->queries());
    }
}
