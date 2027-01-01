<?php

declare(strict_types=1);

namespace Hypervel\Wayfinder;

use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Routing\UrlRoutable;
use Hypervel\Database\Eloquent\Model;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use ReflectionClass;
use Throwable;

use function array_merge;
use function array_unique;
use function array_values;
use function explode;
use function is_array;
use function ltrim;
use function strtolower;

/**
 * Resolves route binding types for one generation.
 *
 * It keeps the models it builds and the columns it reads, so build a new one for each
 * run. A later run then resolves its models from its own container and reads the schema again.
 */
final class BindingResolver
{
    /** @var array<string, UrlRoutable> */
    private array $booted = [];

    /** @var array<class-string<Model>, list<array{name: string, type_name: string, ...}>> */
    private array $columns = [];

    /** @var array<class-string<Model>, array<string, string[]>> */
    private array $docBlocks = [];

    private ?PhpDocParser $docParser = null;

    private ?Lexer $lexer = null;

    /**
     * @param Container $container the application whose routable classes are resolved
     * @param bool $skipDatabase whether binding types skip the database schema
     */
    public function __construct(
        private readonly Container $container,
        private readonly bool $skipDatabase = false,
    ) {
    }

    /**
     * Resolve the primitive types and binding key for a routable class.
     *
     * @return array{0: string[], 1: ?string}
     */
    public function resolveTypesAndKey(string $routable, ?string $key): array
    {
        $booted = $this->booted[$routable] ??= $this->container->make($routable);

        $key ??= $booted->getRouteKeyName();

        if (! $booted instanceof Model) {
            return [[], $key];
        }

        $types = $this->primitiveCastTypes($booted->getCasts()[$key] ?? null)
            ?: $this->schemaTypes($booted, $key)
            ?: $this->phpDocTypes($booted, $key);

        return [$types, $key];
    }

    /**
     * Resolve primitive types from an Eloquent cast.
     *
     * @return string[]
     */
    private function primitiveCastTypes(?string $cast): array
    {
        if ($cast === null) {
            return [];
        }

        return $this->primitiveTypes([strtolower(explode(':', $cast, 2)[0])]);
    }

    /**
     * Resolve primitive types from the model schema.
     *
     * @return string[]
     */
    private function schemaTypes(Model $model, string $key): array
    {
        $this->columns[$model::class] ??= $this->getColumns($model);

        $column = collect($this->columns[$model::class])->first(
            fn (array $column): bool => $column['name'] === $key,
        );

        return is_array($column)
            ? $this->primitiveTypes([$column['type_name']])
            : [];
    }

    /**
     * Return column metadata for the model.
     *
     * @return list<array{name: string, type_name: string, ...}>
     */
    private function getColumns(Model $model): array
    {
        if ($this->skipDatabase) {
            return [];
        }

        try {
            return $model->getConnection()->getSchemaBuilder()->getColumns($model->getTable());
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Resolve primitive types from the model's class-level docblock.
     *
     * @return string[]
     */
    private function phpDocTypes(Model $model, string $key): array
    {
        $this->docBlocks[$model::class] ??= $this->parseDocBlock($model);

        return $this->docBlocks[$model::class][$key] ?? [];
    }

    /**
     * Extract primitive property types from the model's class-level docblock.
     *
     * @return array<string, string[]>
     */
    private function parseDocBlock(Model $model): array
    {
        $doc = (new ReflectionClass($model))->getDocComment();

        if (! $doc) {
            return [];
        }

        $this->docParser ??= $this->initDocParser();
        $this->lexer ??= $this->initLexer();

        $tokens = new TokenIterator($this->lexer->tokenize($doc));
        $phpDocNode = $this->docParser->parse($tokens);

        $tags = array_merge($phpDocNode->getPropertyTagValues(), $phpDocNode->getPropertyReadTagValues(), $phpDocNode->getPropertyWriteTagValues());

        $properties = [];

        foreach ($tags as $tag) {
            $type = $tag->type;

            $typeNames = match (true) {
                $type instanceof IdentifierTypeNode => [$type->name],
                $type instanceof UnionTypeNode => collect($type->types)
                    ->whereInstanceOf(IdentifierTypeNode::class)
                    ->map(fn (IdentifierTypeNode $type): string => $type->name)
                    ->all(),
                default => [],
            };
            $name = ltrim($tag->propertyName, '$');
            $properties[$name] = array_values(array_unique([
                ...($properties[$name] ?? []),
                ...$this->primitiveTypes($typeNames),
            ]));
        }

        return $properties;
    }

    /**
     * Map raw primitive evidence to TypeScript primitives.
     *
     * @param string[] $types
     * @return string[]
     */
    private function primitiveTypes(array $types): array
    {
        return collect($types)
            ->map(fn (string $type): ?string => match (strtolower($type)) {
                'int', 'integer', 'bigint', 'int4', 'int8', 'serial', 'bigserial',
                'number', 'float', 'double', 'real' => 'number',
                'decimal', 'string', 'text', 'varchar', 'char', 'json', 'jsonb' => 'string',
                'bool', 'boolean' => 'boolean',
                default => null,
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Build a configured PhpDoc parser instance.
     */
    private function initDocParser(): PhpDocParser
    {
        $config = $this->getParserConfig();
        $constExprParser = new ConstExprParser($config);
        $typeParser = new TypeParser($config, $constExprParser);

        return new PhpDocParser($config, $typeParser, $constExprParser);
    }

    /**
     * Build a configured PhpDoc lexer instance.
     */
    private function initLexer(): Lexer
    {
        return new Lexer($this->getParserConfig());
    }

    /**
     * Return the shared PhpDoc parser configuration.
     */
    private function getParserConfig(): ParserConfig
    {
        return new ParserConfig(usedAttributes: []);
    }
}
