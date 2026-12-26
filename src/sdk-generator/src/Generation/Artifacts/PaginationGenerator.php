<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation\Artifacts;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Pagination\Contracts\HasRequestPagination;
use Hypervel\Saloon\Pagination\Contracts\Paginatable;
use Hypervel\Saloon\Pagination\CursorPaginator;
use Hypervel\Saloon\Pagination\Exceptions\PaginationException;
use Hypervel\Saloon\Pagination\LinkHeaderPaginator;
use Hypervel\Saloon\Pagination\LinkPaginator;
use Hypervel\Saloon\Pagination\OffsetPaginator;
use Hypervel\Saloon\Pagination\PagedPaginator;
use Hypervel\SdkGenerator\Definition\PaginationStrategy;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\Generation\PhpType;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledOperation;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledPagination;
use Hypervel\SdkGenerator\OpenApi\Model\PaginationResponse;
use Hypervel\SdkGenerator\Rendering\Imports;
use Hypervel\SdkGenerator\Rendering\ResponseRenderer;
use Hypervel\SdkGenerator\Rendering\ValueRenderer;
use LogicException;
use Nette\PhpGenerator\ClassType;
use Nette\PhpGenerator\Helpers;
use Nette\PhpGenerator\Literal;
use Nette\PhpGenerator\PhpNamespace;
use Psr\Http\Message\UriInterface;
use ReflectionClass;

use function array_diff;
use function array_fill_keys;
use function array_filter;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function implode;
use function in_array;
use function rtrim;
use function str_replace;
use function strtr;
use function ucfirst;

class PaginationGenerator
{
    private readonly PhpType $itemType;

    /** @var array<string, true> */
    private array $helpers = [];

    /**
     * Bind one provider protocol to its generated request and item conversion.
     */
    public function __construct(
        private readonly GenerationContext $context,
        private readonly CompiledOperation $operation,
        private readonly CompiledPagination $pagination,
    ) {
        $this->itemType = PhpType::union(...array_map(
            // @phpstan-ignore argument.type (a path compiled from a root without a mapped type has a schema)
            fn (PaginationResponse $response): PhpType => $context->types->items($response->items->schema),
            $this->pagination->responses,
        ));
    }

    /**
     * Add request-owned wire overrides and its paginator factory.
     *
     * @return array<string, array{condition: string, value: string}>
     */
    public function decorate(ClassType $class, PhpNamespace $scope, string $paginatorClass): array
    {
        $item = $this->itemType->document($scope);

        foreach ([Paginatable::class, HasRequestPagination::class] as $contract) {
            $class->addImplement($contract);
            $name = Imports::add($scope, $contract);

            if ($contract !== Paginatable::class) {
                $class->addComment('@implements ' . $name . '<' . $item . '>');
            }
        }

        $paginator = Imports::add($scope, $paginatorClass);
        $connector = Imports::add($scope, Connector::class);
        $class->addMethod('paginate')->setReturnType($paginatorClass)->addComment('Create the paginator for this request.')
            ->addComment('@param ' . $connector . '<mixed> $connector')
            ->setBody('return new ' . $paginator . '($connector, $this);')
            ->addParameter('connector')->setType(Connector::class);
        $overrides = [];

        if ($this->pagination->parameters !== []) {
            $method = $class->addMethod('withPagination')->setReturnType('static')->addComment('Set pagination values before parameter encoding.');
            $body = '';

            foreach ($this->pagination->parameters as $role => $parameter) {
                $cursor = $role === 'cursor';
                $type = $cursor ? 'bool|float|int|string|' . Optional::class . '|null' : '?int';
                $default = $cursor ? new Literal('new ' . Imports::add($scope, Optional::class)) : null;
                $property = 'pagination' . ucfirst($role);
                $member = $class->addProperty($property)->setPrivate()->setType($type);

                if ($cursor) {
                    $constructor = $class->hasMethod('__construct') ? $class->getMethod('__construct')
                        : $class->addMethod('__construct')->addComment('Create the request with its pagination state.');
                    $constructor->addBody('$this->' . $property . ' = ' . $default . ';');
                } else {
                    $member->setValue(null);
                }
                $method->addParameter($role, $default)->setType($type);
                $body .= '$this->' . $property . ' = $' . $role . ";\n";
                $condition = $cursor ? '! ($this->' . $property . ' instanceof ' . Imports::add($scope, Optional::class) . ')'
                    : '$this->' . $property . ' !== null';
                $overrides[$parameter->source->name] = ['condition' => $condition, 'value' => '$this->' . $property];
            }

            $method->setBody($body . "\nreturn \$this;");
        }

        return $overrides;
    }

    /**
     * Emit provider extraction while leaving iteration, counting and pooling to Saloon.
     */
    public function generate(string $requestClass, string $className, string $path): GeneratedType
    {
        $configuration = $this->pagination->configuration;
        $strategy = $configuration->strategy;
        $parent = match ($strategy) {
            PaginationStrategy::Page => PagedPaginator::class,
            PaginationStrategy::Offset => OffsetPaginator::class,
            PaginationStrategy::Cursor => CursorPaginator::class,
            PaginationStrategy::Links => LinkPaginator::class,
            PaginationStrategy::LinkHeader => LinkHeaderPaginator::class,
        };
        $scope = new PhpNamespace(Helpers::extractNamespace($className));
        $class = $scope->addClass(Helpers::extractShortName($className))->setExtends($parent);
        $class->addComment('@extends ' . Imports::add($scope, $parent) . '<' . $this->itemType->document($scope) . '>');
        if ($this->operation->source->deprecated) {
            $class->addComment('@deprecated');
        }

        $request = Imports::add($scope, Request::class);
        $concrete = Imports::add($scope, $requestClass);
        $response = Imports::add($scope, Response::class);
        $connector = Imports::add($scope, Connector::class);
        $constructor = $class->addMethod('__construct')->addComment('Create a paginator for the matching request.')
            ->addComment('@param ' . $connector . '<mixed> $connector')->setBody('parent::__construct($connector, $request);');
        $constructor->addParameter('connector')->setType(Connector::class);
        $constructor->addParameter('request')->setType($requestClass);
        $properties = [];
        $defaults = (new ReflectionClass($parent))->getDefaultProperties();

        foreach ($configuration->parameters as $role => $name) {
            $property = $role . 'Name';

            if ($defaults[$property] !== $name) {
                $class->addProperty($property, $name)->setProtected()->setType('string');
                $properties[] = $property;
            }
        }

        if ($configuration->firstPage !== 1) {
            foreach (['startPage', 'pageNumber'] as $property) {
                $class->addProperty($property, $configuration->firstPage)->setProtected()->setType('int');
                $properties[] = $property;
            }
        }

        if ($configuration->perPageLimit !== null) {
            $class->addProperty('perPageLimit', $configuration->perPageLimit)->setProtected()->setType('?int');
            $properties[] = 'perPageLimit';
        }

        $methods = ['applyPagination', 'getPageItems'];
        $values = new ValueRenderer($this->context, $scope, $class);
        $responses = new ResponseRenderer($this->context, $scope, $class, $values, $this->operation);
        $exception = Imports::add($scope, $this->context->model->definition->package->namespace . '\Exceptions\HydrationException');
        $roles = array_diff(array_keys($configuration->fields), ['hasMore']);

        if ($roles === [] && in_array($strategy, [PaginationStrategy::Page, PaginationStrategy::Offset], true)) {
            $roles = ['emptyItems'];
        }

        $mapping = $this->emptyPageGuard('[]') . "\$page = \$this->decodePage(\$response);\n\n";

        if ($roles !== []) {
            $mapping .= "if (! \$this->pooling || \$this->currentResponse === null) {\n    \$this->readControls(\$response, \$page);\n}\n\n";
        }

        $decode = "\$status = \$response->status();\n\n";
        $handled = [];

        foreach ($this->pagination->responses as $index => $branch) {
            // @phpstan-ignore property.nonObject (a paginated response has a status, so it was declared)
            $value = $values->hydratePath($branch->items, "\$page['value']", "''", $branch->response->source->rawSource->node->location, $configuration->emptyItemsWhenMissing ? 'return [];' : null);
            $mapping .= $this->selectedBranch($index, 'return ' . $value . ';');
            $options = $this->operation->responsePolicy?->bigIntegersAsStrings ? ', bigIntegersAsStrings: true' : '';
            $decode .= $this->branch($branch, $responses, "return ['branch' => {$index}, 'value' => " . $this->wire($scope, 'decode') . "(\$response->body(), ''{$options})];", $handled);

            // Matching branches return or throw, but bodyless statuses still fall through.
            $status = $branch->response->status;
            if ($status !== null && $branch->response->bodylessStatuses === [] && array_diff($status->excluded, $handled) === []) {
                $handled[] = $status->value;
            }
        }

        $pageType = 'array{branch: int, value: mixed}';
        $class->addMethod('decodePage')->setPrivate()->setReturnType('array')->addComment('Select and decode one response for item and control readers.')
            ->addComment('@param ' . $response . '<mixed> $response')->addComment('@return ' . $pageType)
            ->setBody($decode . "throw new {$exception}('Unexpected pagination response status [' . \$status . '].');")
            ->addParameter('response')->setType(Response::class);

        if ($roles !== []) {
            $entries = ["'response' => \$response"];
            $types = ['response: ' . $response . '<mixed>'];

            foreach ($roles as $role) {
                $type = $this->control($role, $class, $scope, $values);
                $types[] = $role . ': ' . $type->document($scope);
                $reader = $class->getMethod('read' . ucfirst($role));
                $arguments = array_map(static fn (string $name): string => '$' . $name, array_keys($reader->getParameters()));
                $entries[] = ValueRenderer::literal($role) . ' => self::' . $reader->getName() . '(' . implode(', ', $arguments) . ')';
            }

            $controlsType = 'array{' . implode(', ', $types) . '}';
            $class->addProperty('pageControls', null)->setPrivate()->setType('?array')->addComment('@var null|' . $controlsType);
            $reader = $class->addMethod('readControls')->setPrivate()->setReturnType('array')->addComment('Snapshot control values before item conversion can change the decoded objects.')
                ->addComment('@param ' . $response . '<mixed> $response')->addComment('@param ' . $pageType . ' $page')
                ->addComment('@return ' . $controlsType)
                ->setBody("return \$this->pageControls = [\n    " . implode(",\n    ", $entries) . ",\n];");
            $reader->addParameter('response')->setType(Response::class);
            $reader->addParameter('page')->setType('array');
            $class->addMethod('controls')->setPrivate()->setReturnType('array')->addComment('Reuse the response controls without retaining its decoded body.')
                ->addComment('@param ' . $response . '<mixed> $response')->addComment('@return ' . $controlsType)
                ->setBody("if (\$this->pageControls !== null && \$this->pageControls['response'] === \$response) {\n    return \$this->pageControls;\n}\n\n"
                    . "\$this->pageControls = null;\n\nreturn \$this->readControls(\$response, \$this->decodePage(\$response));")
                ->addParameter('response')->setType(Response::class);
            $class->addMethod('onRewind')->setProtected()->setReturnType('void')->addComment('Release the pagination controls when iteration restarts.')
                ->setBody("parent::onRewind();\n\$this->pageControls = null;");
            $methods[] = 'onRewind';
        }

        $collectionType = PhpType::union(...array_map(
            fn (PaginationResponse $branch): PhpType => $this->context->types->path($branch->items),
            $this->pagination->responses,
        ));
        $items = $class->addMethod('getPageItems')->setProtected()->setReturnType('array')->addComment('Hydrate the provider items.')
            ->addComment('@param ' . $response . '<mixed> $response')->addComment('@param ' . $request . '<mixed> $request')
            ->addComment('@return ' . $collectionType->document($scope))->setBody(rtrim($mapping));
        $items->addParameter('response')->setType(Response::class);
        $items->addParameter('request')->setType(Request::class);

        $apply = $class->addMethod('applyPagination')->setProtected()->setReturnType(Request::class)->addComment('Apply pagination values through the request wire encoders.')
            ->addComment('@param ' . $request . '<mixed> $request')->addComment('@return ' . $concrete);
        $apply->addParameter('request')->setType(Request::class);
        $body = '/** @var ' . $concrete . " \$request */\n";
        $links = in_array($strategy, [PaginationStrategy::Links, PaginationStrategy::LinkHeader], true);

        if ($links) {
            $body .= "if (\$this->currentResponse !== null && ! \$this->pooling) {\n"
                . "    return \$this->applyNextLink(\$request);\n}\n\n";
        }

        if ($strategy === PaginationStrategy::Offset) {
            $logic = Imports::add($scope, LogicException::class);
            $body .= "if (\$this->perPageLimit === null) {\n    throw new {$logic}('Define a per-page limit before using offset pagination.');\n}\n\n";
        }

        $arguments = [];

        foreach ($configuration->parameters as $role => $name) {
            $arguments[] = $role . ': ' . match ($role) {
                'page' => '$this->pageNumber',
                'offset' => '$this->getOffset()',
                'limit', 'perPage' => '$this->perPageLimit',
                'cursor' => '$this->currentResponse === null ? new ' . Imports::add($scope, Optional::class) . ' : $this->getNextCursor($this->currentResponse)',
            };
        }

        $apply->setBody($body . ($arguments === [] ? 'return $request;' : 'return $request->withPagination(' . implode(', ', $arguments) . ');'));

        if ($links && ! isset($configuration->parameters['page'])) {
            $class->addMethod('pageFromUri')->setProtected()->setReturnType('?int')->addComment('Keep an unnumbered continuation protocol sequential.')
                ->setBody('return null;')->addParameter('uri')->setType(UriInterface::class);
            $scope->addUse(UriInterface::class);
            $methods[] = 'pageFromUri';
        }

        if ($strategy === PaginationStrategy::LinkHeader) {
            foreach (['nextRelation', 'lastRelation'] as $property) {
                if ($defaults[$property] !== $configuration->{$property}) {
                    $class->addProperty($property, $configuration->{$property})->setProtected()->setType('string');
                    $properties[] = $property;
                }
            }

            if ($configuration->emptyStatuses !== []) {
                $method = $class->addMethod('getLinks')->setProtected()->setReturnType('array')->addComment('Resolve continuation links unless the response ends pagination.')
                    ->addComment('@param ' . $response . '<mixed> $response')
                    ->addComment('@return array{next?: ' . Imports::add($scope, UriInterface::class) . ', last?: ' . Imports::add($scope, UriInterface::class) . '}')
                    ->setBody($this->emptyPageGuard('[]') . 'return parent::getLinks($response, $currentUri);');
                $method->addParameter('response')->setType(Response::class);
                $method->addParameter('currentUri')->setType(UriInterface::class);
                $methods[] = 'getLinks';
            }
        } elseif ($strategy === PaginationStrategy::Links) {
            $scope->addUse(UriInterface::class);
            if (isset($configuration->fields['links'])) {
                $body = "\$links = [];\n\nforeach (\$this->controls(\$response)['links'] as \$relation => \$target) {\n    \$links[\$relation] = \$this->resolveLink(\$target, \$currentUri);\n}\n";
            } else {
                $body = "\$links = [];\n\$controls = \$this->controls(\$response);\n\$next = \$controls['nextLink'];\n\nif (\$next !== null) {\n    \$links['next'] = \$this->resolveLink(\$next, \$currentUri);\n}\n";

                if (isset($configuration->fields['lastLink'])) {
                    $body .= "\n\$last = \$controls['lastLink'];\n\nif (\$last !== null) {\n    \$links['last'] = \$this->resolveLink(\$last, \$currentUri);\n}\n";
                }
            }

            $method = $class->addMethod('getLinks')->setProtected()->setReturnType('array')->addComment('Resolve the provider continuation URLs against the current request.')
                ->addComment('@param ' . $response . '<mixed> $response')->addComment('@return array{next?: ' . Imports::add($scope, UriInterface::class) . ', last?: ' . Imports::add($scope, UriInterface::class) . '}')
                ->setBody($this->emptyPageGuard('[]') . $body . "\nreturn \$links;");
            $method->addParameter('response')->setType(Response::class);
            $method->addParameter('currentUri')->setType(UriInterface::class);
            $methods[] = 'getLinks';
        } else {
            $last = $class->addMethod('isLastPage')->setProtected()->setReturnType('bool')->addComment('Determine whether the provider has another page.')
                ->addComment('@param ' . $response . '<mixed> $response');
            $last->addParameter('response')->setType(Response::class);
            $methods[] = 'isLastPage';

            if ($strategy === PaginationStrategy::Cursor) {
                $paginationException = Imports::add($scope, PaginationException::class);
                $optional = Imports::add($scope, Optional::class);
                $last->setBody($this->emptyPageGuard('true') . "return \$this->controls(\$response)['nextCursor'] instanceof " . $optional . ';');
                $class->addMethod('getNextCursor')->setProtected()->setReturnType('bool|float|int|string|null')->addComment('Read the next nonterminal cursor.')
                    ->addComment('@param ' . $response . '<mixed> $response')
                    ->setBody("\$cursor = \$this->controls(\$response)['nextCursor'];\n\nreturn \$cursor instanceof {$optional}\n    ? throw new {$paginationException}('The response has no next cursor.')\n    : \$cursor;")
                    ->addParameter('response')->setType(Response::class);
                $methods[] = 'getNextCursor';
            } elseif (isset($configuration->fields['hasNextLink'])) {
                $last->setBody($this->emptyPageGuard('true') . "return ! \$this->controls(\$response)['hasNextLink'];");
            } elseif ($configuration->fields === []) {
                $last->setBody($this->emptyPageGuard('true') . "return \$this->controls(\$response)['emptyItems'];");
            } else {
                $total = $class->addMethod('getTotalPages')->setProtected()->setReturnType('int')->addComment('Resolve the last independently addressable page.')
                    ->addComment('@param ' . $response . '<mixed> $response');
                $total->addParameter('response')->setType(Response::class);
                $methods[] = 'getTotalPages';

                if ($strategy === PaginationStrategy::Offset) {
                    $total->setBody($this->emptyPageGuard('$this->startPage') . "return (int) ceil(\$this->controls(\$response)['totalResults'] / \$this->perPageLimit);");
                    $last->setBody($this->emptyPageGuard('true') . "return \$this->getOffset() + (\$this->currentPageLoaded ? \$this->perPageLimit : 0) >= \$this->controls(\$response)['totalResults'];");
                } else {
                    $offset = $configuration->firstPage - 1;
                    $total->setBody($this->emptyPageGuard('$this->startPage') . "return \$this->controls(\$response)['totalPages']" . ($offset === 0 ? '' : ($offset < 0 ? ' - ' . -$offset : ' + ' . $offset)) . ';');
                    $current = '$this->pageNumber - ($this->currentPageLoaded ? 0 : 1)';

                    if (isset($configuration->fields['currentPage'])) {
                        $current = "\$this->controls(\$response)['currentPage']";
                    }

                    $last->setBody($this->emptyPageGuard('true') . 'return ' . $current . ' >= $this->getTotalPages($response);');
                }
            }
        }

        $this->helpers += array_fill_keys($values->helpers(), true);

        return new GeneratedType(
            ArtifactKind::Pagination,
            $className,
            $path,
            $scope,
            $class,
            $this->operation->source->rawSource->node,
            operationId: $this->operation->source->id(),
            variant: $this->operation->variant,
            methodOverrides: $methods,
            propertyOverrides: $properties
        );
    }

    /**
     * Compile a control-field reader without applying application type adapters.
     */
    private function control(string $role, ClassType $class, PhpNamespace $scope, ValueRenderer $values): PhpType
    {
        if (in_array($role, ['links', 'hasNextLink'], true)) {
            return $this->linkControl($role, $class, $scope, $values);
        }

        $configuration = $this->pagination->configuration;
        $next = in_array($role, ['nextCursor', 'nextLink'], true);
        $last = $role === 'lastLink';
        $empty = $role === 'emptyItems';
        $missing = $last || ($next && $configuration->stopWhenMissing);
        $terminal = $role === 'nextCursor' ? 'return new ' . Imports::add($scope, Optional::class) . ';' : 'return null;';
        $exception = Imports::add($scope, $this->context->model->definition->package->namespace . '\Exceptions\HydrationException');
        $body = '';
        $usesResponse = false;
        $usesPage = count($this->pagination->responses) > 1;

        foreach ($this->pagination->responses as $index => $branch) {
            $field = $empty ? $branch->items : $branch->fields[$role];
            $failure = "throw new {$exception}('Missing pagination value at [' . \$pointer . '].');";
            $read = '';

            if ($role === 'nextCursor' && isset($branch->fields['hasMore'])) {
                $usesPage = true;
                $read = "\$value = \$page['value'];\n\$pointer = '';\n\n"
                    // @phpstan-ignore argument.type (only page counters can come from headers)
                    . $values->extractPath($branch->fields['hasMore'], $failure)
                    . 'if (! ' . $this->wire($scope, 'boolean') . "(\$value, \$pointer)) {\n    {$terminal}\n}\n\n";
            }

            if (\is_string($field)) {
                $usesResponse = true;
                $header = ValueRenderer::literal($field);
                $read .= '$pointer = ' . ValueRenderer::literal('/headers/' . strtr($field, ['~' => '~0', '/' => '~1'])) . ";\n\n";
                $read .= "if (! \$response->toPsrResponse()->hasHeader({$header})) {\n    " . ($missing ? $terminal : $failure) . "\n}\n\n";
                $read .= "\$value = \$response->header({$header});\n\n";
            } else {
                $usesPage = true;
                $whenMissing = $empty && $configuration->emptyItemsWhenMissing ? 'return true;' : ($missing ? $terminal : $failure);
                $read .= "\$value = \$page['value'];\n\$pointer = '';\n\n" . $values->extractPath($field, $whenMissing);
            }

            if ($next || $last) {
                $terminals = $last ? [null] : $configuration->terminalValues;

                if (\is_string($field)) {
                    $terminals = array_values(array_filter($terminals, is_string(...)));
                }

                if ($terminals !== []) {
                    $read .= 'if (in_array($value, ' . ValueRenderer::literal($terminals) . ", true)) {\n    {$terminal}\n}\n\n";
                }

                if ($role === 'nextCursor') {
                    $read .= 'return ' . $this->wire($scope, 'scalar') . '($value, $pointer);';
                } else {
                    $read .= 'return ' . $this->wire($scope, 'string') . '($value, $pointer);';
                }
            } elseif ($empty) {
                // @phpstan-ignore argument.type (a path compiled from a root without a mapped type has a schema)
                $map = $this->context->schema($branch->items->schema)->types === ['object'];
                $collection = $this->wire($scope, $map ? 'object' : 'list') . '($value, $pointer)';
                $read .= 'return ' . ($map ? 'get_object_vars(' . $collection . ')' : $collection) . ' === [];';
            } else {
                $read .= \is_string($field)
                    ? "\$value = filter_var(\$value, FILTER_VALIDATE_INT);\n\nif (\$value === false) {\n    throw new {$exception}('Expected integer at [' . \$pointer . '].');\n}\n\nreturn \$value;"
                    : 'return ' . $this->wire($scope, 'integer') . '($value, $pointer);';
            }

            $body .= $this->selectedBranch($index, $read);
        }

        $type = new PhpType($role === 'nextCursor' ? 'bool|float|int|string|' . Optional::class . '|null' : ($next || $last ? 'string|null' : ($empty ? 'bool' : 'int')));
        $method = $class->addMethod('read' . ucfirst($role))->setPrivate()->setStatic()->setReturnType($type->signature($scope))
            ->addComment('Read the pagination ' . ($empty ? 'empty-page condition' : $role) . '.')->setBody($body);

        if ($usesResponse) {
            $method->addComment('@param ' . Imports::add($scope, Response::class) . '<mixed> $response');
            $method->addParameter('response')->setType(Response::class);
        }

        if ($usesPage) {
            $method->addComment('@param array{branch: int, value: mixed} $page');
            $method->addParameter('page')->setType('array');
        }

        return $type;
    }

    /**
     * Select continuation relations once, before item adapters can mutate the decoded body.
     */
    private function linkControl(string $role, ClassType $class, PhpNamespace $scope, ValueRenderer $values): PhpType
    {
        $configuration = $this->pagination->configuration;
        $presenceOnly = $role === 'hasNextLink';
        $next = ValueRenderer::literal($configuration->nextRelation);
        $last = ValueRenderer::literal($configuration->lastRelation);
        $list = $this->wire($scope, 'list');
        $object = $this->wire($scope, 'object');
        $selection = "if ((\$link->rel ?? null) === {$next}) {\n    return true;\n}";

        if (! $presenceOnly) {
            $string = $this->wire($scope, 'string');
            $exception = Imports::add($scope, $this->context->model->definition->package->namespace . '\Exceptions\HydrationException');
            $selection = <<<PHP
                \$relation = match (\$link->rel ?? null) {
                    {$next} => 'next',
                    {$last} => 'last',
                    default => null,
                };

                if (\$relation === null) {
                    continue;
                }

                \$target = {$string}(\$link->href ?? null, \$location . '/href');

                if (isset(\$links[\$relation]) && \$links[\$relation] !== \$target) {
                    throw new {$exception}('Conflicting pagination links at [' . \$pointer . '].');
                }

                \$links[\$relation] = \$target;
                PHP;
        }

        $selection = str_replace("\n", "\n    ", $selection);
        $body = '';

        foreach ($this->pagination->responses as $index => $branch) {
            $read = "\$value = \$page['value'];\n\$pointer = '';\n\n"
                // @phpstan-ignore argument.type (only page counters can come from headers)
                . $values->extractPath($branch->fields[$role], $presenceOnly ? 'return false;' : 'return [];')
                . ($presenceOnly ? '' : "\$links = [];\n\n")
                . <<<PHP
                foreach ({$list}(\$value, \$pointer) as \$index => \$item) {
                    \$location = \$pointer . '/' . \$index;
                    \$link = {$object}(\$item, \$location);

                    {$selection}
                }

                PHP;
            $read .= "\n" . ($presenceOnly ? 'return false;' : 'return $links;');
            $body .= $this->selectedBranch($index, $read);
        }

        $type = $presenceOnly ? new PhpType('bool') : new PhpType('array', 'array{next?: string, last?: string}');
        $method = $class->addMethod('read' . ucfirst($role))->setPrivate()->setStatic()->setReturnType($type->native)
            ->addComment($presenceOnly ? 'Determine whether the provider returned a next relation.' : 'Read the next and last continuation relations.')
            ->addComment('@param array{branch: int, value: mixed} $page')
            ->setBody($body);
        $method->addParameter('page')->setType('array');

        if (! $presenceOnly) {
            $method->addComment('@return ' . $type->doc);
        }

        return $type;
    }

    /**
     * Stop reading an explicitly empty page before decoding items or controls.
     */
    private function emptyPageGuard(string $result): string
    {
        $statuses = $this->pagination->configuration->emptyStatuses;

        return $statuses === [] ? ''
            : 'if (in_array($response->status(), ' . ValueRenderer::literal($statuses) . ", true)) {\n    return {$result};\n}\n\n";
    }

    /**
     * Restrict extraction to the matching nonempty response representation.
     *
     * @param list<string> $handled
     */
    private function branch(PaginationResponse $branch, ResponseRenderer $responses, string $body, array $handled): string
    {
        $condition = ResponseRenderer::statusCondition($branch->response->status, $handled);

        if ($branch->response->bodylessStatuses !== []) {
            $condition .= ' && ! in_array($status, ' . ValueRenderer::literal($branch->response->bodylessStatuses) . ', true)';
        }

        // @phpstan-ignore argument.type (a paginated response decodes one JSON media type)
        $body = $responses->mediaCheck($branch->response->media) . "\n\n" . $body;

        return "if ({$condition}) {\n    " . str_replace("\n", "\n    ", $body) . "\n}\n\n";
    }

    /**
     * Dispatch a reader over an already selected response branch.
     */
    private function selectedBranch(int $index, string $body): string
    {
        if ($index === array_key_last($this->pagination->responses)) {
            return $body . "\n";
        }

        return "if (\$page['branch'] === {$index}) {\n    " . str_replace("\n", "\n    ", $body) . "\n}\n\n";
    }

    /**
     * Record a shared wire helper used by pagination control extraction.
     */
    private function wire(PhpNamespace $scope, string $method): string
    {
        $this->helpers[$method] = true;

        return Imports::add($scope, $this->context->model->definition->package->namespace . '\Support\Wire') . '::' . $method;
    }

    /**
     * Return the SDK wire methods referenced by this paginator.
     *
     * @return list<string>
     */
    public function helpers(): array
    {
        return array_keys($this->helpers);
    }
}
