<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Rendering;

use Generator;
use Hypervel\Saloon\Http\Response;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\Generation\PhpType;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledOperation;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledResponse;
use Hypervel\SdkGenerator\OpenApi\Model\MediaSelection;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseDecoder;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseStatus;
use Nette\PhpGenerator\ClassType;
use Nette\PhpGenerator\PhpNamespace;
use Symfony\Component\HttpFoundation\HeaderUtils;

use function array_any;
use function array_diff;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function in_array;
use function intdiv;
use function str_ends_with;
use function str_replace;

class ResponseRenderer
{
    /** @var array<string, true> */
    private array $helpers = [];

    /**
     * Render response dispatch and reuse the artifact's value converters.
     */
    public function __construct(
        private readonly GenerationContext $context,
        private readonly PhpNamespace $namespace,
        private readonly ClassType $class,
        private readonly ValueRenderer $values,
        private readonly CompiledOperation $operation,
    ) {
    }

    /**
     * Add the DTO factory with the exact union of selected response results.
     */
    public function render(): PhpType
    {
        $body = "\$status = \$response->status();\n\n";
        $handled = [];
        $conditions = [];
        $previous = null;

        foreach ($this->operation->responses->branches as $index => $branch) {
            $conversion = '';

            if ($branch->bodylessStatuses !== []) {
                $conversion .= 'if (in_array($status, ' . ValueRenderer::literal($branch->bodylessStatuses) . ", true)) {\n    return null;\n}\n\n";
            }

            if ($branch->media !== []) {
                $conversion .= $this->mediaCheck($branch->media, $branch->value->decoder === ResponseDecoder::Stream) . "\n\n";
            }

            $conversion .= $this->decode($branch, $index);
            if ($previous !== null && $conversion !== $previous) {
                $body .= self::renderBranch($conditions, $previous);
                $conditions = [];
            }

            $conditions[] = self::statusCondition($branch->status, $handled);
            $previous = $conversion;

            // Every branch returns or throws; a range is covered only when its holes were handled too.
            if ($branch->status !== null && array_diff($branch->status->excluded, $handled) === []) {
                $handled[] = $branch->status->value;
            }
        }

        if ($previous !== null) {
            $body .= self::renderBranch($conditions, $previous);
        }

        $exception = Imports::add($this->namespace, $this->context->model->definition->package->namespace . '\Exceptions\HydrationException');
        $body .= "throw new {$exception}('Unexpected response status [' . \$status . '].');";
        $type = $this->context->types->response($this->operation->responses);
        $this->namespace->addUse(Response::class);
        $method = $this->class->addMethod('createDtoFromResponse')->setReturnType($type->signature($this->namespace));
        $method->addParameter('response')->setType(Response::class);
        $method->addComment('Convert the selected response representation.')
            ->addComment('@param ' . Imports::add($this->namespace, Response::class) . '<mixed> $response');

        if ($type->doc !== (new PhpType($type->native))->doc) {
            $method->addComment('@return ' . $type->document($this->namespace));
        }

        $method->setBody($body);

        return $type;
    }

    /**
     * Share adjacent identical conversions without changing status precedence or exclusions.
     *
     * @param non-empty-list<string> $conditions
     */
    private static function renderBranch(array $conditions, string $conversion): string
    {
        $condition = count($conditions) === 1 ? $conditions[0]
            : implode(' || ', array_map(static fn (string $condition): string => '(' . $condition . ')', $conditions));

        return 'if (' . $condition . ") {\n"
            . '    ' . str_replace("\n", "\n    ", $conversion) . "\n}\n\n";
    }

    /**
     * Return shared wire helpers used by the response decoders.
     *
     * @return list<string>
     */
    public function helpers(): array
    {
        return array_keys($this->helpers);
    }

    /**
     * Advertise selected representations without duplicating media across statuses.
     */
    public function accept(): ?string
    {
        $types = [];

        foreach ($this->operation->responses->branches as $branch) {
            foreach ($branch->media as $media) {
                $types[$media->type->key()] = $media->type->value;
            }
        }

        return $types === [] ? null : implode(', ', $types);
    }

    /**
     * Retain exact and range exclusions even when their response bodies were not selected.
     *
     * @param list<string> $handled
     */
    public static function statusCondition(?ResponseStatus $status, array $handled = []): string
    {
        if ($status === null) {
            return '$status >= 200 && $status < 300';
        }

        $condition = self::statusMatch($status->value);
        $excluded = array_values(array_diff($status->excluded, $handled));

        if ($status->value === 'default') {
            $minimum = 200;

            while (in_array(intdiv($minimum, 100) . 'XX', $excluded, true)) {
                $excluded = array_values(array_diff($excluded, [intdiv($minimum, 100) . 'XX']));
                $minimum += 100;
            }

            $condition = '$status >= ' . $minimum;
        }

        foreach ($excluded as $declaration) {
            $condition .= ' && ! (' . self::statusMatch($declaration) . ')';
        }

        return $condition;
    }

    /**
     * Compile one declaration without a runtime status table.
     */
    private static function statusMatch(string $status): string
    {
        if ($status === 'default') {
            return '$status >= 200';
        }

        return str_ends_with($status, 'XX')
            ? '($status >= ' . ((int) $status[0] * 100) . ' && $status < ' . (((int) $status[0] + 1) * 100) . ')'
            : '$status === ' . $status;
    }

    /**
     * Check only selected and competing media facts, parsing parameters when they matter.
     *
     * @param non-empty-list<MediaSelection> $selections
     */
    public function mediaCheck(array $selections, bool $stream = false): string
    {
        $body = '';
        // RFC 9110 permits octet-stream for an absent type; decoded representations still require their media.
        $header = $stream
            ? "\$response->toPsrResponse()->hasHeader('Content-Type') ? \$response->header('Content-Type') : 'application/octet-stream'"
            : "\$response->header('Content-Type')";

        if (array_any($selections, static fn (MediaSelection $selection): bool => $selection->hasParameters())) {
            $parser = Imports::add($this->namespace, HeaderUtils::class);
            // These two separators fix the nesting depth of HeaderUtils::split().
            $body = "/** @var list<array{0: string, 1?: string}> \$parts */\n"
                . "\$parts = {$parser}::split({$header}, ';=');\n"
                . "\$media = strtolower(trim(array_shift(\$parts)[0] ?? ''));\n\$parameters = [];\n\n"
                . "foreach (\$parts as \$part) {\n    if (count(\$part) >= 2) {\n"
                . "        \$name = strtolower(\$part[0]);\n        \$parameters[\$name] = \$name === 'charset' ? strtolower(\$part[1]) : \$part[1];\n    }\n}\n";
        } else {
            $body = "\$media = strtolower(trim(explode(';', {$header}, 2)[0]));\n";
        }

        $alternatives = [];

        foreach ($selections as $selection) {
            $accepted = $selection->servedAs ?: [$selection->type];
            $known = count($accepted) === 1 ? $accepted[0] : null;
            $matches = array_map($this->mediaMatch(...), $accepted);
            $conditions = [count($matches) === 1 ? $matches[0]
                : implode(' || ', array_map(static fn (string $match): string => '(' . $match . ')', $matches))];

            if ($selection->servedAs === [] && $selection->content !== null) {
                $conditions[] = $this->mediaMatch($selection->content->type);
            }

            foreach ($selection->excluded as $excluded) {
                if ($known !== null && $excluded->matches($known)) {
                    continue 2;
                }

                $conditions[] = '! (' . $this->mediaMatch($excluded, $known) . ')';
            }

            $conditions = array_values(array_unique($conditions));
            $alternatives[] = count($conditions) === 1 ? $conditions[0]
                : implode(' && ', array_map(static fn (string $condition): string => '(' . $condition . ')', $conditions));
        }

        if ($alternatives === []) {
            throw new GenerationException("Response media for [{$this->operation->source->id()}] exclude every configured Content-Type at [{$this->operation->source->rawSource->node->location}].");
        }

        $exception = Imports::add($this->namespace, $this->context->model->definition->package->namespace . '\Exceptions\HydrationException');
        $condition = count($alternatives) === 1 ? $alternatives[0]
            : implode(' || ', array_map(static fn (string $condition): string => '(' . $condition . ')', $alternatives));

        return $body . "\nif (! (" . $condition
            . ")) {\n    throw new {$exception}('Unexpected response media [' . \$response->header('Content-Type') . '].');\n}";
    }

    /**
     * Match a concrete base type or range and its declared parameters.
     */
    private function mediaMatch(MediaType $type, ?MediaType $known = null): string
    {
        $conditions = [];

        if (! $type->isRange()) {
            if ($known === null || $type->type !== $known->type || $type->subtype !== $known->subtype) {
                $conditions[] = '$media === ' . ValueRenderer::literal($type->type . '/' . $type->subtype);
            }
        } else {
            $condition = $type->type === '*'
                ? "str_contains(\$media, '/') && ! str_starts_with(\$media, '/')"
                : 'str_starts_with($media, ' . ValueRenderer::literal($type->type . '/') . ')';
            $condition .= " && ! str_ends_with(\$media, '/') && ! str_contains(\$media, '*')";
            $conditions[] = $condition;
        }

        foreach ($type->parameters as $name => $value) {
            $conditions[] = '($parameters[' . ValueRenderer::literal($name) . '] ?? null) === ' . ValueRenderer::literal($value);
        }

        return implode(' && ', $conditions);
    }

    /**
     * Decode only after status and media checks, keeping record streams lazy.
     */
    private function decode(CompiledResponse $response, int $index): string
    {
        $decoder = $response->value->decoder;

        if ($decoder === ResponseDecoder::None) {
            return 'return null;';
        }

        if ($decoder === ResponseDecoder::Stream) {
            return 'return $response->stream();';
        }

        if ($decoder === ResponseDecoder::Xml) {
            $exception = Imports::add($this->namespace, $this->context->model->definition->package->namespace . '\Exceptions\HydrationException');

            return "\$xml = \$response->xml();\n\nreturn \$xml === false ? throw new {$exception}('Invalid XML at [].') : \$xml;";
        }

        $path = $response->value->path;
        $location = $response->source?->rawSource->node->location ?? $this->operation->source->rawSource->node->location;

        if ($decoder === ResponseDecoder::Text) {
            return 'return ' . ($path?->schema === null && $path?->opaqueType === null ? '$response->body()'
                : $this->values->hydratePath($path, '$response->body()', "''", $location)) . ';';
        }

        $this->helpers['decode'] = true;
        $wire = Imports::add($this->namespace, $this->context->model->definition->package->namespace . '\Support\Wire');
        $options = $this->operation->responsePolicy?->bigIntegersAsStrings ? ', bigIntegersAsStrings: true' : '';
        $decoded = $wire . '::decode(' . ($decoder === ResponseDecoder::JsonLines ? '$line' : '$response->body()') . ", ''{$options})";
        $conversion = $path === null ? $this->values->hydrate(null, $decoded, "''")
            : $this->values->hydratePath($path, $decoded, "''", $location);

        if ($decoder === ResponseDecoder::Json) {
            return 'return ' . $conversion . ';';
        }

        $name = 'hydrateLines' . ($index + 1);
        $method = $this->class->addMethod($name)->setPrivate()->setStatic()->setReturnType(Generator::class);
        $method->addParameter('response')->setType(Response::class);
        $method->addComment('Hydrate each nonempty record without buffering the response.')
            ->addComment('@param ' . Imports::add($this->namespace, Response::class) . '<mixed> $response')
            ->addComment('@return ' . $this->context->types->responseValue($response)->document($this->namespace));
        $method->setBody("foreach (\$response->lines() as \$line) {\n    if (trim(\$line, \" \\t\\r\\n\") !== '') {\n        yield {$conversion};\n    }\n}");

        return 'return self::' . $name . '($response);';
    }
}
